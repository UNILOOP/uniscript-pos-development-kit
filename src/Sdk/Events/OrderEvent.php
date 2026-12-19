<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Events;

final readonly class OrderEvent extends Event
{
    /** @return array<string, mixed> */
    public function order(): array
    {
        $order = $this->get('order');

        return is_array($order) ? $order : [];
    }

    public function orderId(): string
    {
        $id = $this->get('order.order_id') ?? $this->get('order.uuid') ?? $this->get('order_id') ?? '';

        return is_string($id) ? $id : '';
    }

    /** @return array<string, mixed> */
    public function patient(): array
    {
        $patient = $this->get('order.patient');

        return is_array($patient) ? $patient : [];
    }

    public function patientHandle(): ?string
    {
        $handle = $this->get('order.patient.patient_handle') ?? $this->get('order.patient.handle');

        return is_string($handle) && $handle !== '' ? $handle : null;
    }

    public function patientPosReference(): ?string
    {
        $ref = $this->get('order.patient.pos_reference_handle') ?? $this->get('order.patient.external_reference');

        return is_string($ref) && $ref !== '' ? $ref : null;
    }

    /** @return array<string, mixed> */
    public function prescriber(): array
    {
        $prescriber = $this->get('order.prescriber');

        return is_array($prescriber) ? $prescriber : [];
    }

    public function prescriberPosReference(): ?string
    {
        $ref = $this->get('order.prescriber.pos_reference_handle') ?? $this->get('order.prescriber.external_reference');

        return is_string($ref) && $ref !== '' ? $ref : null;
    }

    /** @return list<array<string, mixed>> */
    public function medications(): array
    {
        $medications = $this->get('order.medications');

        return is_array($medications) ? array_values($medications) : [];
    }

    /** @return array<string, mixed> */
    public function shipping(): array
    {
        $shipping = $this->get('order.shipping');

        return is_array($shipping) ? $shipping : [];
    }

    /** @return array<string, mixed> */
    public function billing(): array
    {
        $billing = $this->get('order.billing');

        return is_array($billing) ? $billing : [];
    }

    /** @return list<array<string, mixed>> */
    public function notes(): array
    {
        $notes = $this->get('order.notes');

        return is_array($notes) ? array_values($notes) : [];
    }

    /** @return list<array<string, mixed>> */
    public function documents(): array
    {
        $docs = $this->get('order.documents');

        return is_array($docs) && array_is_list($docs) ? $docs : [];
    }

    /** @return array<string, mixed>|null */
    public function reshipment(): ?array
    {
        $reship = $this->get('reshipment');

        return is_array($reship) ? $reship : null;
    }

    /** @return array<string, mixed>|null */
    public function cancellation(): ?array
    {
        $cancel = $this->get('cancellation');

        return is_array($cancel) ? $cancel : null;
    }

    /** @return array<string, mixed>|null */
    public function amendment(): ?array
    {
        $amend = $this->get('amendment');

        return is_array($amend) ? $amend : null;
    }

    public function externalReference(): ?string
    {
        $ref = $this->get('external_reference_handle') ?? $this->get('external_order_reference') ?? $this->get('order.external_reference');

        return is_string($ref) && $ref !== '' ? $ref : null;
    }
}
