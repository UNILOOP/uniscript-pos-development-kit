<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Client;

final class HttpResponse
{
    private bool $decodedLoaded = false;

    private mixed $decoded = null;

    /**
     * @param  array<string, string|list<string>>  $headers
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        private readonly int $status,
        private readonly string $body = '',
        private readonly array $headers = [],
        private readonly ?string $attemptId = null,
        private readonly bool $secretRotated = false,
        private readonly array $raw = [],
    ) {}

    /** @param array<string, mixed> $response */
    public static function fromServiceResponse(array $response): self
    {
        $body = $response['body'] ?? '';
        if (is_array($body)) {
            $body = json_encode($body, JSON_THROW_ON_ERROR);
        } elseif (! is_string($body)) {
            $body = (string) $body;
        }
        $headers = is_array($response['headers'] ?? null) ? $response['headers'] : [];
        $attemptId = isset($response['attempt_id']) && is_string($response['attempt_id']) ? $response['attempt_id'] : null;

        return new self(
            status: (int) ($response['status'] ?? 0),
            body: $body,
            headers: $headers,
            attemptId: $attemptId,
            secretRotated: (bool) ($response['secret_rotated'] ?? false),
            raw: $response,
        );
    }

    public function ok(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    public function json(?string $path = null, mixed $default = null): mixed
    {
        if (! $this->decodedLoaded) {
            $this->decodedLoaded = true;
            if ($this->body !== '') {
                try {
                    $this->decoded = json_decode($this->body, true, 64, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    $this->decoded = null;
                }
            }
        }
        if ($this->decoded === null) {
            return $default;
        }
        if ($path === null) {
            return $this->decoded;
        }
        $cursor = $this->decoded;
        foreach (explode('.', $path) as $segment) {
            if (! is_array($cursor) || ! array_key_exists($segment, $cursor)) {
                return $default;
            }
            $cursor = $cursor[$segment];
        }

        return $cursor;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        $target = strtolower($name);
        foreach ($this->headers as $key => $value) {
            if (strtolower((string) $key) === $target) {
                if (is_array($value)) {
                    return isset($value[0]) ? (string) $value[0] : $default;
                }

                return (string) $value;
            }
        }

        return $default;
    }

    /** @return array<string, string|list<string>> */
    public function headers(): array
    {
        return $this->headers;
    }

    public function attemptId(): ?string
    {
        return $this->attemptId;
    }

    public function isClientError(): bool
    {
        return $this->status >= 400 && $this->status < 500;
    }

    public function isServerError(): bool
    {
        return $this->status >= 500 && $this->status < 600;
    }

    public function secretRotated(): bool
    {
        return $this->secretRotated;
    }

    /** @return array<string, mixed> */
    public function raw(): array
    {
        return $this->raw;
    }
}
