<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Events;

final readonly class WebhookEvent extends Event
{
    public function receiptHandle(): string
    {
        $handle = $this->get('receipt_handle');

        return is_string($handle) ? $handle : '';
    }

    public function endpointKey(): ?string
    {
        $key = $this->get('endpoint_key');

        return is_string($key) && $key !== '' ? $key : null;
    }

    public function authenticatedReceipt(): bool
    {
        return $this->get('authenticated_receipt') === true;
    }

    public function method(): string
    {
        $method = $this->get('method');

        return is_string($method) && $method !== '' ? strtoupper($method) : 'POST';
    }

    /** @return array<string, string|list<string>> */
    public function headers(): array
    {
        $headers = $this->get('headers');

        return is_array($headers) ? $headers : [];
    }

    public function header(string $name, ?string $default = null): ?string
    {
        $target = strtolower($name);
        foreach ($this->headers() as $key => $value) {
            if (strtolower((string) $key) === $target) {
                if (is_array($value)) {
                    return isset($value[0]) ? (string) $value[0] : $default;
                }

                return (string) $value;
            }
        }

        return $default;
    }

    /** @return array<string, mixed> */
    public function query(): array
    {
        $query = $this->get('query');

        return is_array($query) ? $query : [];
    }

    public function contentType(): ?string
    {
        $ct = $this->get('content_type') ?? $this->header('content-type');

        return is_string($ct) && $ct !== '' ? $ct : null;
    }

    public function rawBody(): string
    {
        $raw = $this->get('raw_body');

        return is_string($raw) ? $raw : '';
    }

    public function decryptedBody(): ?string
    {
        $dec = $this->get('decrypted_body');

        return is_string($dec) ? $dec : null;
    }

    public function isDecrypted(): bool
    {
        return $this->decryptedBody() !== null;
    }

    public function json(?string $path = null, mixed $default = null): mixed
    {
        $source = $this->decryptedBody() ?? $this->rawBody();
        if ($source === '') {
            return $default;
        }
        try {
            $decoded = json_decode($source, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $default;
        }
        if ($path === null) {
            return $decoded;
        }
        $cursor = $decoded;
        foreach (explode('.', $path) as $segment) {
            if (! is_array($cursor) || ! array_key_exists($segment, $cursor)) {
                return $default;
            }
            $cursor = $cursor[$segment];
        }

        return $cursor;
    }
}
