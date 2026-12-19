<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Support;

use InvalidArgumentException;
use UniScript\Integration\ConfigurationSchema;

/** Builds PHI-free, XSS/BiDi-safe field errors and vendor reason_code mappings. */
final class SafeErrorBuilder
{
    /** @var list<array<string, mixed>> */
    private array $errors = [];

    public static function make(): self
    {
        return new self;
    }

    /** @param array<string, string|int|float|bool> $parameters */
    public function field(string $path, string $reasonCode, array $parameters = []): self
    {
        if ($path === '' || strlen($path) > 240 || preg_match('/\A[A-Za-z0-9_.\[\]-]+\z/D', $path) !== 1) {
            throw new InvalidArgumentException('invalid_field_error_path');
        }
        if (preg_match('/\A[a-z][a-z0-9_.]*\z/D', $reasonCode) !== 1 || strlen($reasonCode) > 100) {
            throw new InvalidArgumentException('invalid_field_error_reason_code');
        }
        $entry = ['path' => $path, 'reason_code' => $reasonCode];
        if ($parameters !== []) {
            $safeParams = [];
            foreach ($parameters as $key => $val) {
                $safeParams[(string) $key] = is_string($val) ? self::sanitizeText($val, 120) : $val;
            }
            $entry['message_parameters'] = $safeParams;
        }
        $this->errors[] = $entry;

        return $this;
    }

    /** @return list<array<string, mixed>> */
    public function fieldErrors(): array
    {
        return $this->errors;
    }

    public function hasErrors(): bool
    {
        return $this->errors !== [];
    }

    /**
     * Map an HTTP status and optional vendor error code to a safe UniScript reason_code (never raw vendor prose).
     *
     * @param  array<string, string>  $codeMap
     */
    public static function mapVendorError(int $status, ?string $vendorCode = null, array $codeMap = [], string $fallbackReason = 'vendor.request_failed'): string
    {
        if ($vendorCode !== null && isset($codeMap[$vendorCode])) {
            $mapped = $codeMap[$vendorCode];
            if (preg_match('/\A[a-z][a-z0-9_.]{1,99}\z/D', $mapped) === 1) {
                return $mapped;
            }
        }

        return match (true) {
            $status === 401 || $status === 403 => 'vendor.authentication_failed',
            $status === 404 => 'vendor.resource_not_found',
            $status === 409 => 'vendor.conflict',
            $status === 422 || $status === 400 => 'vendor.validation_failed',
            $status === 429 => 'vendor.rate_limited',
            $status >= 500 => 'vendor.service_unavailable',
            default => $fallbackReason,
        };
    }

    /** Strip angle brackets, control chars, and Unicode BiDi spoofing characters. */
    public static function sanitizeText(string $text, int $maxLength = 120, bool $multiline = false): string
    {
        $pattern = $multiline
            ? '/[<>\x00-\x09\x0b-\x1f\x7f\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u'
            : '/[<>\x00-\x1f\x7f\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';
        $clean = trim((string) preg_replace($pattern, '', $text));
        if (function_exists('mb_substr')) {
            return mb_substr($clean, 0, $maxLength, 'UTF-8');
        }

        return substr($clean, 0, $maxLength);
    }

    public static function assertSafeText(string $text, int $maxLength = 120, bool $multiline = false): void
    {
        if (! ConfigurationSchema::isSafeText($text, $maxLength, $multiline)) {
            throw new InvalidArgumentException('unsafe_text');
        }
    }
}
