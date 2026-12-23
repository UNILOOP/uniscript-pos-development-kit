<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Flow;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;

/** The fixed set of value formats a flow can use. Nothing here evaluates user-supplied code. */
final class Formats
{
    public const array NAMES = [
        'uppercase', 'lowercase', 'digits', 'phone10', 'phone_e164', 'date', 'number', 'whole_number', 'text', 'yes_no',
        'lookup', 'first_word', 'remaining_words', 'shorten', 'zip5', 'join', 'first', 'count', 'npi', 'ndc11', 'stable_id', 'stable_number', 'fingerprint', 'json_text',
    ];

    /** @param array<string, mixed> $format */
    public static function apply(array $format, mixed $value): mixed
    {
        $name = $format['name'] ?? null;
        if (! in_array($name, self::NAMES, true)) {
            throw new InvalidArgumentException('flow_format_unknown');
        }
        if (in_array($name, ['join', 'first', 'count'], true)) {
            $list = is_array($value) ? array_values($value) : ($value === null || $value === '' ? [] : [$value]);

            return match ($name) {
                'join' => implode((string) ($format['separator'] ?? ', '), array_filter(array_map(self::text(...), $list), static fn (string $item): bool => $item !== '')),
                'first' => $list[0] ?? null,
                default => count($list),
            };
        }
        if ($name === 'yes_no') {
            $yes = $value === true || in_array(strtolower(self::text($value)), ['1', 'true', 'yes', 'y'], true);

            return $yes ? ($format['yes'] ?? true) : ($format['no'] ?? false);
        }
        if ($name === 'json_text') {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $text = self::text($value);
        if ($text === '') {
            return null;
        }

        return match ($name) {
            'uppercase' => mb_strtoupper($text),
            'lowercase' => mb_strtolower($text),
            'text' => $text,
            'digits' => preg_replace('/\D+/', '', $text),
            'phone10' => self::phone($text),
            'phone_e164' => ($phone = self::phone($text)) === null ? null : '+1'.$phone,
            'date' => self::date($text, (string) ($format['to'] ?? 'Y-m-d'), is_string($format['timezone'] ?? null) ? $format['timezone'] : null),
            'number' => self::number($text, false),
            'whole_number' => self::number($text, true),
            'lookup' => self::lookup($format, $text),
            'first_word' => preg_split('/\s+/', $text, 2)[0],
            'remaining_words' => preg_split('/\s+/', $text, 2)[1] ?? null,
            'shorten' => mb_substr($text, 0, max(1, (int) ($format['length'] ?? 100))),
            'zip5' => preg_match('/\A(\d{5})(?:-?\d{4})?\z/D', $text, $zip) ? $zip[1] : null,
            'npi' => self::validNpi($text) ? $text : null,
            'ndc11' => self::ndc($text),
            'stable_id' => self::stableId($text),
            'stable_number' => max(1, (int) hexdec(substr(hash('sha256', $text), 0, 8)) & 0x7FFFFFFF),
            'fingerprint' => substr(hash('sha256', $text), 0, max(8, min(64, (int) ($format['length'] ?? 64)))),
        };
    }

    public static function text(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : (is_bool($value) ? ($value ? 'true' : 'false') : '');
    }

    /** Ten digits with a valid check digit (80840 prefix). */
    public static function validNpi(string $npi): bool
    {
        if (! preg_match('/\A\d{10}\z/D', $npi)) {
            return false;
        }
        $sum = 0;
        foreach (array_reverse(str_split('80840'.$npi)) as $position => $digit) {
            $doubled = $position % 2 === 1 ? (int) $digit * 2 : (int) $digit;
            $sum += $doubled > 9 ? $doubled - 9 : $doubled;
        }

        return $sum % 10 === 0;
    }

    /** Eleven digits, adding the leading zero that 10-digit package codes leave out. */
    private static function ndc(string $text): ?string
    {
        if (preg_match('/\A(\d{4,5})-(\d{3,4})-(\d{1,2})\z/D', $text, $part)) {
            $text = str_pad($part[1], 5, '0', STR_PAD_LEFT).str_pad($part[2], 4, '0', STR_PAD_LEFT).str_pad($part[3], 2, '0', STR_PAD_LEFT);
        }

        return preg_match('/\A\d{11}\z/D', $text) ? $text : null;
    }

    /** The same input always gives the same UUID, so a retry never looks like a new record. */
    public static function stableId(string $seed): string
    {
        $bytes = substr(hash('sha256', $seed, true), 0, 16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private static function phone(string $text): ?string
    {
        $digits = (string) preg_replace('/\D+/', '', $text);
        if (strlen($digits) === 11 && $digits[0] === '1') {
            $digits = substr($digits, 1);
        }

        return strlen($digits) === 10 ? $digits : null;
    }

    private static function number(string $text, bool $whole): int|float|null
    {
        if (! preg_match('/\A-?\d{1,12}(?:\.\d{1,8})?\z/D', $text)) {
            return null;
        }
        $number = (float) $text;
        if (floor($number) === $number) {
            return (int) $number;
        }

        return $whole ? null : $number;
    }

    private static function date(string $text, string $to, ?string $timezone): ?string
    {
        // Calendar dates are never shifted between time zones.
        if (preg_match('/\A(\d{4})-?(\d{2})-?(\d{2})\z/D', $text, $parts)) {
            if (! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                return null;
            }

            return (new DateTimeImmutable("{$parts[1]}-{$parts[2]}-{$parts[3]} 00:00:00", new DateTimeZone('UTC')))->format($to);
        }
        if (! preg_match('/\A(\d{4})-?(\d{2})-?(\d{2})[T ]?\d{2}/', $text)) {
            return null;
        }
        try {
            $date = new DateTimeImmutable(str_replace(' Z', 'Z', $text), new DateTimeZone('UTC'));

            return ($timezone === null ? $date : $date->setTimezone(new DateTimeZone($timezone)))->format($to);
        } catch (Exception) {
            return null;
        }
    }

    /** @param array<string, mixed> $format */
    private static function lookup(array $format, string $text): mixed
    {
        foreach (is_array($format['choices'] ?? null) ? $format['choices'] : [] as $choice) {
            if (is_array($choice) && mb_strtolower(self::text($choice['from'] ?? null)) === mb_strtolower($text)) {
                return $choice['to'] ?? null;
            }
        }

        return ($format['otherwise'] ?? null) === 'keep' ? $text : ($format['otherwise_value'] ?? null);
    }
}
