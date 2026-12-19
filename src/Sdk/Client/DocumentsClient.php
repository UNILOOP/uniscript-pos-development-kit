<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Client;

use InvalidArgumentException;
use RuntimeException;
use UniScript\Integration\Manifest;
use UniScript\Integration\Services;
use UniScript\PosSdk\Support\PdfDocumentBuilder;

/**
 * Host-owned Protocol v2 document resolution and PDF rendering client.
 *
 * Raw PDF bytes never enter the package container: methods return opaque
 * `order-attachment:<uuid>` handles that can be referenced in outbound HTTP
 * requests via `{{doc_base64:<doc_handle>}}` or multipart `doc_handle`.
 */
final readonly class DocumentsClient
{
    public const string HANDLE_PREFIX = 'order-attachment:';

    /** @var list<string> */
    public const array ALLOWED_DOCUMENT_ROLES = Manifest::V3_DOCUMENT_ROLES;

    /** @var list<string> */
    public const array PAPERS = PdfDocumentBuilder::PAPERS;

    /** @var list<string> */
    public const array ORIENTATIONS = PdfDocumentBuilder::ORIENTATIONS;

    private const string DOCUMENT_KEY_PATTERN = '/\A[a-z][a-z0-9._:-]{0,63}\z/D';

    public function __construct(private Services $services) {}

    /**
     * Resolve the active prescription PDF for the scoped order (optionally asking the host to generate one when permitted).
     *
     * @return array{
     *     doc_handle: string,
     *     attachment_uuid: string,
     *     sha256: string,
     *     bytes: int,
     *     source: string,
     *     system_generated: bool
     * }|null
     */
    public function resolvePrescriptionPdf(bool $generateIfMissing = false): ?array
    {
        try {
            $response = $this->services->request('documents', 'resolve_prescription_pdf', [
                'generate_if_missing' => $generateIfMissing,
            ]);
        } catch (RuntimeException $exception) {
            if ($exception->getMessage() === 'package_prescription_pdf_unavailable') {
                return null;
            }

            throw $exception;
        }

        $docHandle = $response['doc_handle'] ?? null;
        if (! is_string($docHandle) || $docHandle === '') {
            return null;
        }

        return [
            'doc_handle' => $docHandle,
            'attachment_uuid' => (string) ($response['attachment_uuid'] ?? ''),
            'sha256' => (string) ($response['sha256'] ?? ''),
            'bytes' => (int) ($response['bytes'] ?? 0),
            'source' => (string) ($response['source'] ?? 'sender_supplied'),
            'system_generated' => (bool) ($response['system_generated'] ?? false),
        ];
    }

    /**
     * Invoke the host `documents.render_pdf` service with a full render specification (`mode`: `structured` or `html`).
     *
     * @param  array<string, mixed>  $spec
     * @return array{
     *     doc_handle: string,
     *     attachment_uuid: string,
     *     sha256: string,
     *     bytes: int,
     *     document_role: string,
     *     document_key: string,
     *     reused: bool
     * }
     */
    public function renderPdf(array $spec): array
    {
        $payload = $spec;

        $documentRole = $payload['document_role'] ?? null;
        if (! is_string($documentRole) || ! in_array($documentRole, self::ALLOWED_DOCUMENT_ROLES, true)) {
            throw new InvalidArgumentException('package_pdf_role_not_allowed');
        }

        if (array_key_exists('document_key', $payload)) {
            if ($payload['document_key'] === null) {
                unset($payload['document_key']);
            } elseif (! is_string($payload['document_key']) || preg_match(self::DOCUMENT_KEY_PATTERN, $payload['document_key']) !== 1) {
                throw new InvalidArgumentException('package_pdf_document_key_invalid');
            }
        }

        $mode = $payload['mode'] ?? null;
        if (! in_array($mode, ['structured', 'html'], true)) {
            throw new InvalidArgumentException('package_pdf_mode_invalid');
        }

        if (array_key_exists('paper', $payload)) {
            if ($payload['paper'] === null) {
                unset($payload['paper']);
            } elseif (! is_string($payload['paper']) || ! in_array($payload['paper'], self::PAPERS, true)) {
                throw new InvalidArgumentException('package_pdf_layout_invalid');
            }
        }

        if (array_key_exists('orientation', $payload)) {
            if ($payload['orientation'] === null) {
                unset($payload['orientation']);
            } elseif (! is_string($payload['orientation']) || ! in_array($payload['orientation'], self::ORIENTATIONS, true)) {
                throw new InvalidArgumentException('package_pdf_layout_invalid');
            }
        }

        if ($mode === 'structured') {
            if (isset($payload['spec']) && $payload['spec'] instanceof PdfDocumentBuilder) {
                $payload['spec'] = $payload['spec']->toArray();
            }
            PdfDocumentBuilder::validateRenderArguments($payload);
        } else {
            if (array_diff(array_keys($payload), ['mode', 'document_role', 'document_key', 'paper', 'orientation', 'html']) !== []) {
                throw new InvalidArgumentException('package_pdf_arguments_invalid');
            }
            $html = $payload['html'] ?? null;
            if (! is_string($html) || trim($html) === '') {
                throw new InvalidArgumentException('package_pdf_html_required');
            }
            if (strlen($html) > PdfDocumentBuilder::MAX_INPUT_BYTES) {
                throw new InvalidArgumentException('package_pdf_input_too_large');
            }
        }

        $response = $this->services->request('documents', 'render_pdf', $payload);
        $docHandle = $response['doc_handle'] ?? null;
        if (! is_string($docHandle) || $docHandle === '') {
            throw new InvalidArgumentException('document_handle_missing');
        }

        return [
            'doc_handle' => $docHandle,
            'attachment_uuid' => (string) ($response['attachment_uuid'] ?? ''),
            'sha256' => (string) ($response['sha256'] ?? ''),
            'bytes' => (int) ($response['bytes'] ?? 0),
            'document_role' => (string) ($response['document_role'] ?? $documentRole),
            'document_key' => (string) ($response['document_key'] ?? ($payload['document_key'] ?? $documentRole)),
            'reused' => (bool) ($response['reused'] ?? false),
        ];
    }

    /**
     * Render a structured PDF using a PdfDocumentBuilder or structured spec array.
     *
     * @param  PdfDocumentBuilder|array<string, mixed>  $document
     * @return array{
     *     doc_handle: string,
     *     attachment_uuid: string,
     *     sha256: string,
     *     bytes: int,
     *     document_role: string,
     *     document_key: string,
     *     reused: bool
     * }
     */
    public function renderStructuredPdf(
        string $documentRole,
        PdfDocumentBuilder|array $document,
        ?string $documentKey = null,
    ): array {
        $spec = $document instanceof PdfDocumentBuilder ? $document->toArray() : $document;
        $arguments = [
            'mode' => 'structured',
            'document_role' => $documentRole,
            'spec' => $spec,
        ];
        if ($documentKey !== null) {
            $arguments['document_key'] = $documentKey;
        }
        if (array_key_exists('paper', $spec) && $spec['paper'] !== null) {
            $arguments['paper'] = $spec['paper'];
        }
        if (array_key_exists('orientation', $spec) && $spec['orientation'] !== null) {
            $arguments['orientation'] = $spec['orientation'];
        }

        return $this->renderPdf($arguments);
    }

    /**
     * Render a host-sanitized HTML PDF with optional `paper` and `orientation` options.
     *
     * @param  array<string, mixed>  $options
     * @return array{
     *     doc_handle: string,
     *     attachment_uuid: string,
     *     sha256: string,
     *     bytes: int,
     *     document_role: string,
     *     document_key: string,
     *     reused: bool
     * }
     */
    public function renderHtmlPdf(
        string $documentRole,
        string $html,
        ?string $documentKey = null,
        array $options = [],
    ): array {
        if (array_diff(array_keys($options), ['paper', 'orientation']) !== []) {
            throw new InvalidArgumentException('package_pdf_arguments_invalid');
        }

        $arguments = [
            'mode' => 'html',
            'document_role' => $documentRole,
            'html' => $html,
        ];
        if ($documentKey !== null) {
            $arguments['document_key'] = $documentKey;
        }
        if (array_key_exists('paper', $options) && $options['paper'] !== null) {
            $arguments['paper'] = $options['paper'];
        }
        if (array_key_exists('orientation', $options) && $options['orientation'] !== null) {
            $arguments['orientation'] = $options['orientation'];
        }

        return $this->renderPdf($arguments);
    }
}
