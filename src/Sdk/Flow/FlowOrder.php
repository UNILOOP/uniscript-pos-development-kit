<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Flow;

use RuntimeException;
use UniScript\PosSdk\Events\ActionEvent;
use UniScript\PosSdk\Events\Event;
use UniScript\PosSdk\Events\OrderEvent;
use UniScript\PosSdk\Events\UiRenderEvent;
use UniScript\PosSdk\Host;

/** One consistent order shape for flows, whatever event it came from. */
final class FlowOrder
{
    /** @param array<string, mixed> $definition @return array<string, mixed> */
    public static function from(Event $event, Host $host, array $definition): array
    {
        if ($event instanceof ActionEvent || $event instanceof UiRenderEvent) {
            return self::fromContext($event, $host, $definition);
        }
        $order = is_array($event->get('order')) ? $event->get('order') : [];
        $reshipment = $event instanceof OrderEvent ? $event->reshipment() : null;
        $cancellation = $event instanceof OrderEvent ? $event->cancellation() ?? [] : [];
        $order['cancel_reason'] = $cancellation['reason'] ?? $cancellation['cancel_reason'] ?? 'Cancelled by pharmacy';
        $order['prescription_references'] = $cancellation['prescription_references'] ?? $cancellation['prescription_ids'] ?? $order['prescription_references'] ?? $event->get('prescription_references');
        $order['document_handle'] = $event->get('doc_handle') ?? $order['documents'][0]['doc_handle'] ?? $event->get('documents.0.doc_handle');
        $order['change'] = $event instanceof OrderEvent ? $event->amendment() : null;
        $order['order_id'] ??= $event instanceof OrderEvent ? $event->orderId() : null;
        $order['external_reference'] = $event instanceof OrderEvent ? $event->externalReference() : ($order['external_reference'] ?? null);
        $order['is_reshipment'] = $event->name() === 'order.reship' || $reshipment !== null;
        $order['reference_id'] = $order['is_reshipment'] ? ($reshipment['request_uuid'] ?? $reshipment['reshipment_id'] ?? null) : $order['order_id'];
        if ($order['is_reshipment'] && $order['reference_id'] === $order['order_id']) {
            $order['reference_id'] = null;
        }

        return self::shape($order, $reshipment);
    }

    /** @param array<string, mixed> $order @param array<string, mixed>|null $reshipment @return array<string, mixed> */
    private static function shape(array $order, ?array $reshipment): array
    {
        $patient = is_array($order['patient'] ?? null) ? $order['patient'] : [];
        $prescriber = is_array($order['prescriber'] ?? null) ? $order['prescriber'] : [];
        $shipping = is_array($order['shipping'] ?? null) ? $order['shipping'] : [];
        foreach ([$reshipment['shipping_address'] ?? null, $shipping['address'] ?? null, $patient['address'] ?? null] as $address) {
            if (is_array($address) && array_filter($address) !== []) {
                $order['delivery_address'] = $address;
                break;
            }
        }
        if (Formats::text($prescriber['first_name'] ?? null) === '') {
            $prescriber['first_name'] = Formats::apply(['name' => 'first_word'], $prescriber['name'] ?? null);
            $prescriber['last_name'] = Formats::apply(['name' => 'remaining_words'], $prescriber['name'] ?? null);
        }
        $allergies = array_map(static fn (mixed $allergy): array => is_array($allergy)
            ? ['name' => $allergy['name'] ?? $allergy['description'] ?? $allergy['substance'] ?? $allergy['label'] ?? null, 'code' => $allergy['code'] ?? null]
            : ['name' => $allergy, 'code' => null], array_values((array) ($patient['allergies'] ?? [])));
        // Named apart from a medication's name, so a list of allergies reads clearly in the builder.
        $allergies = array_map(static fn (array $allergy): array => [...$allergy, 'allergy' => $allergy['name'], 'allergy_code' => $allergy['code']], $allergies);
        $patient['allergy_list'] = array_values(array_filter($allergies, static fn (array $allergy): bool => Formats::text($allergy['name']) !== ''));
        $noAllergies = ($patient['no_known_allergies'] ?? false) === true || ($patient['allergy_declaration'] ?? null) === 'no_known_allergies';
        $patient['allergy_text'] = $noAllergies ? 'none' : (implode(', ', array_map(static fn (array $allergy): string => Formats::text($allergy['name']), $patient['allergy_list'])) ?: null);
        $order['prescriber'] = $prescriber;
        $order['patient'] = $patient;
        $order['medications'] = array_map(static function (array $line) use ($reshipment, $order): array {
            $line['written_date'] ??= $line['date_written'] ?? null;
            $line['directions'] ??= $line['sig'] ?? null;
            // A replacement never creates new refills at the pharmacy system.
            $line['refills'] = $reshipment !== null || $order['is_reshipment'] ? 0 : ($line['refills'] ?? null);
            $line['brand_required'] = isset($line['dispense_as_written'], $line['substitution_allowed'])
                ? ($line['dispense_as_written'] === true || $line['substitution_allowed'] !== true || ($line['daw_code'] ?? null) === '1')
                : null;
            $line['dose_text'] = is_array($line['dose'] ?? null) ? trim(Formats::text($line['dose']['amount'] ?? null).' '.Formats::text($line['dose']['unit'] ?? null)) : ($line['dose'] ?? null);

            return $line;
        }, array_values(array_filter(is_array($order['medications'] ?? null) ? $order['medications'] : [], is_array(...))));
        $documents = array_values(array_filter(is_array($order['documents'] ?? null) ? $order['documents'] : [], static fn (mixed $document): bool => is_array($document)
            && ($document['kind'] ?? null) === 'prescription_pdf' && ($document['host_bound'] ?? false) === true && ($document['mime_type'] ?? null) === 'application/pdf'));
        $order['prescription_ids'] ??= self::prescriptionIds($order);
        $order['prescription_pdf'] = count($documents) === 1 ? ($documents[0]['doc_handle'] ?? null) : null;

        return $order;
    }

    /** The ids the pharmacy system gave each prescription line. @param array<string, mixed> $order @return list<string> */
    private static function prescriptionIds(array $order): array
    {
        $references = is_array($order['prescription_references'] ?? null) ? $order['prescription_references'] : [];
        foreach ($references === [] ? $order['medications'] : [] as $line) {
            $references[] = $line['external_refs'][0] ?? null;
        }

        return array_values(array_unique(array_filter(array_map(static fn (mixed $reference): string => Formats::text(is_array($reference) ? ($reference['external_reference'] ?? null) : $reference), $references))));
    }

    /** @param array<string, mixed> $definition @return array<string, mixed> */
    private static function fromContext(ActionEvent|UiRenderEvent $event, Host $host, array $definition): array
    {
        $context = is_array($event->get('context')) ? $event->get('context') : [];
        $order = is_array($context['order'] ?? null) ? $context['order'] : [];
        $orderId = $event->subjectType() === 'order' ? $event->subjectId() : null;
        // Patient details are only read when a card or button actually shows them.
        if ($orderId !== null && preg_match('/order\.(?:patient|prescriber|medications|shipping|delivery_address)/', (string) json_encode([$definition['cards'] ?? [], array_filter($definition['flows'] ?? [], static fn (string $key): bool => str_starts_with($key, 'action:'), ARRAY_FILTER_USE_KEY)]))) {
            try {
                $order = [...($host->resources()->order($orderId) ?? []), ...$order];
            } catch (RuntimeException) {
                // The card still renders without details the host will not share here.
            }
        }

        return self::shape([
            ...$order,
            'order_id' => $orderId ?? ($order['order_id'] ?? null),
            'reference_id' => $orderId ?? ($order['order_id'] ?? null),
            'external_reference' => $context['external_reference'] ?? $order['external_reference'] ?? null,
            'status' => $context['normalized_status'] ?? $order['status'] ?? null,
            'is_reshipment' => false,
        ], null);
    }
}
