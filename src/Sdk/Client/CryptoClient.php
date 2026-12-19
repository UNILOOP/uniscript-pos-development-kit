<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Client;

use InvalidArgumentException;
use UniScript\Integration\Services;

final readonly class CryptoClient
{
    public function __construct(private Services $services) {}

    public function hmac(
        string $keyField,
        string $payload,
        string $algorithm = 'sha256',
        string $encoding = 'hex',
        ?string $endpointKey = null,
    ): string {
        $args = [
            'key_field' => $keyField,
            'payload' => $payload,
            'algorithm' => $algorithm,
            'encoding' => $encoding,
        ];
        if ($endpointKey !== null) {
            $args['endpoint_key'] = $endpointKey;
        }
        $response = $this->services->request('crypto', 'hmac', $args);

        return (string) ($response['signature'] ?? '');
    }

    public function verifyHmac(
        string $keyField,
        string $payload,
        string $signature,
        string $algorithm = 'sha256',
        string $encoding = 'hex',
        ?string $prefix = null,
        ?string $endpointKey = null,
    ): bool {
        $args = [
            'key_field' => $keyField,
            'payload' => $payload,
            'signature' => $signature,
            'algorithm' => $algorithm,
            'encoding' => $encoding,
        ];
        if ($prefix !== null) {
            $args['prefix'] = $prefix;
        }
        if ($endpointKey !== null) {
            $args['endpoint_key'] = $endpointKey;
        }
        $response = $this->services->request('crypto', 'verify_hmac', $args);

        return ($response['valid'] ?? false) === true;
    }

    public function verifySecret(string $keyField, string $candidate, ?string $endpointKey = null): bool
    {
        $args = [
            'key_field' => $keyField,
            'candidate' => $candidate,
        ];
        if ($endpointKey !== null) {
            $args['endpoint_key'] = $endpointKey;
        }
        $response = $this->services->request('crypto', 'verify_secret', $args);

        return ($response['valid'] ?? false) === true;
    }

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $headers
     */
    public function jwtSign(
        string $keyField,
        array $claims,
        string $algorithm = 'RS256',
        array $headers = [],
        int $ttlSeconds = 300,
    ): TokenHandle {
        $response = $this->services->request('crypto', 'jwt_sign', [
            'key_field' => $keyField,
            'claims' => $claims,
            'algorithm' => $algorithm,
            'headers' => $headers,
            'ttl_seconds' => $ttlSeconds,
        ]);
        $handle = $response['token_handle'] ?? '';
        if (! is_string($handle) || $handle === '') {
            throw new InvalidArgumentException('jwt_token_handle_missing');
        }

        return new TokenHandle(
            handle: $handle,
            expiresAt: isset($response['expires_at']) && is_string($response['expires_at']) ? $response['expires_at'] : null,
            cached: false,
        );
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function encrypt(
        string $keyField,
        string $plaintext,
        string $algorithm = 'aes-256-gcm',
        array $options = [],
    ): array {
        return $this->services->request('crypto', 'encrypt', [
            ...$options,
            'key_field' => $keyField,
            'plaintext' => $plaintext,
            'algorithm' => $algorithm,
        ]);
    }

    /** @param array<string, mixed> $options */
    public function decrypt(
        string $keyField,
        string $ciphertext,
        string $algorithm = 'aes-256-gcm',
        array $options = [],
    ): string {
        $response = $this->services->request('crypto', 'decrypt', [
            ...$options,
            'key_field' => $keyField,
            'ciphertext' => $ciphertext,
            'algorithm' => $algorithm,
        ]);
        if (! is_string($response['plaintext'] ?? null)) {
            throw new InvalidArgumentException('crypto_decrypt_failed');
        }

        return $response['plaintext'];
    }

    /** @param array<string, mixed> $options */
    public function jweEncrypt(string $keyField, string $plaintext, array $options = []): string
    {
        $response = $this->services->request('crypto', 'jwe_encrypt', [
            ...$options,
            'key_field' => $keyField,
            'plaintext' => $plaintext,
        ]);
        if (! is_string($response['compact'] ?? null)) {
            throw new InvalidArgumentException('crypto_jwe_encrypt_failed');
        }

        return $response['compact'];
    }

    /** @param array<string, mixed> $options */
    public function jweDecrypt(string $keyField, string $compactJwe, array $options = []): string
    {
        $response = $this->services->request('crypto', 'jwe_decrypt', [
            ...$options,
            'key_field' => $keyField,
            'compact' => $compactJwe,
        ]);
        if (! is_string($response['plaintext'] ?? null)) {
            throw new InvalidArgumentException('crypto_jwe_decrypt_failed');
        }

        return $response['plaintext'];
    }
}
