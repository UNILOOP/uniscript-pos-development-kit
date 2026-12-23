<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Client;

use InvalidArgumentException;
use RuntimeException;
use UniScript\Integration\Services;

final readonly class HttpClient
{
    public function __construct(private Services $services) {}

    /** @param array<string, mixed> $options */
    public function get(string $url, array $options = []): HttpResponse
    {
        return $this->send('GET', $url, $options);
    }

    /** @param array<string, mixed> $options */
    public function post(string $url, array $options = []): HttpResponse
    {
        return $this->send('POST', $url, $options);
    }

    /** @param array<string, mixed> $options */
    public function put(string $url, array $options = []): HttpResponse
    {
        return $this->send('PUT', $url, $options);
    }

    /** @param array<string, mixed> $options */
    public function patch(string $url, array $options = []): HttpResponse
    {
        return $this->send('PATCH', $url, $options);
    }

    /** @param array<string, mixed> $options */
    public function delete(string $url, array $options = []): HttpResponse
    {
        return $this->send('DELETE', $url, $options);
    }

    /** @param array<string, mixed> $options */
    public function send(string $method, string $url, array $options = []): HttpResponse
    {
        $method = strtoupper($method);
        if (! in_array($method, ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            throw new InvalidArgumentException('unsupported_http_method');
        }
        $arguments = [
            'method' => $method,
            'url' => $url,
            'mutating' => (bool) ($options['mutating'] ?? in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)),
        ];
        if (isset($options['query']) && is_array($options['query'])) {
            $arguments['query'] = $options['query'];
        }
        if (isset($options['headers']) && is_array($options['headers'])) {
            $arguments['headers'] = $options['headers'];
        }
        if (array_key_exists('json', $options)) {
            $arguments['content_type'] = 'json';
            $arguments['body'] = $options['json'];
        } elseif (array_key_exists('form', $options)) {
            $arguments['content_type'] = 'form';
            $arguments['body'] = $options['form'];
        } elseif (array_key_exists('xml', $options)) {
            $arguments['content_type'] = 'xml';
            $arguments['body'] = $options['xml'];
        } elseif (array_key_exists('multipart', $options)) {
            $arguments['content_type'] = 'multipart/form-data';
            $arguments['multipart'] = $options['multipart'];
        } else {
            if (isset($options['content_type']) && is_string($options['content_type'])) {
                $arguments['content_type'] = $options['content_type'];
            }
            if (array_key_exists('body', $options)) {
                $arguments['body'] = $options['body'];
            }
        }
        foreach (['idempotency_step', 'capture_secret', 'timeout_seconds', 'effect', 'reject_when', 'accept_statuses', 'capture_reference'] as $field) {
            if (array_key_exists($field, $options) && $options[$field] !== null) {
                $arguments[$field] = $options[$field];
            }
        }

        return HttpResponse::fromServiceResponse($this->services->request('http', 'send', $arguments));
    }

    /** @param array<string, mixed> $request */
    public function acquireToken(array $request): TokenHandle
    {
        $response = $this->services->request('http', 'acquire_token', $request);
        if (in_array($response['status'] ?? null, [401, 403], true)) {
            throw new RuntimeException('token_authentication_failed', $response['status']);
        }
        $handle = $response['token_handle'] ?? '';
        if (! is_string($handle) || $handle === '') {
            throw new InvalidArgumentException('token_handle_missing');
        }

        return new TokenHandle(
            handle: $handle,
            expiresAt: isset($response['expires_at']) && is_string($response['expires_at']) ? $response['expires_at'] : null,
            cached: (bool) ($response['cached'] ?? false),
        );
    }

    public function invalidateToken(string|TokenHandle $tokenHandle): bool
    {
        $handle = $tokenHandle instanceof TokenHandle ? $tokenHandle->handle() : $tokenHandle;
        $response = $this->services->request('http', 'invalidate_token', ['token_handle' => $handle]);

        return (bool) ($response['invalidated'] ?? true);
    }
}
