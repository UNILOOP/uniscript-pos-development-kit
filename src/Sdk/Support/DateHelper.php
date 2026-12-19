<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/** Dependency-free UTC, timezone, date formatting, and webhook skew helpers. */
final class DateHelper
{
    public static function nowUtc(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
    }

    public static function toUtc(string|DateTimeInterface $value, ?string $sourceTimezone = null): string
    {
        $dt = self::parse($value, $sourceTimezone);

        return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    public static function formatDate(string|DateTimeInterface $value, string $format = 'Y-m-d', ?string $sourceTimezone = null, ?string $targetTimezone = null): string
    {
        $dt = self::parse($value, $sourceTimezone);
        if ($targetTimezone !== null) {
            if (! self::isValidTimezone($targetTimezone)) {
                throw new InvalidArgumentException('invalid_timezone');
            }
            $dt = $dt->setTimezone(new DateTimeZone($targetTimezone));
        }

        return $dt->format($format);
    }

    public static function isValidTimezone(string $timezone): bool
    {
        return in_array($timezone, DateTimeZone::listIdentifiers(), true);
    }

    public static function isExpired(string|DateTimeInterface $isoUtc, ?DateTimeImmutable $now = null): bool
    {
        $target = self::parse($isoUtc, 'UTC');
        $reference = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));

        return $target <= $reference;
    }

    public static function isWithinSkew(int|string $timestamp, int $maxSkewSeconds = 300, ?DateTimeImmutable $now = null): bool
    {
        $reference = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->getTimestamp();
        if (is_int($timestamp) || (is_string($timestamp) && ctype_digit($timestamp))) {
            $epoch = (int) $timestamp;
        } else {
            try {
                $epoch = self::parse((string) $timestamp, 'UTC')->getTimestamp();
            } catch (InvalidArgumentException) {
                return false;
            }
        }

        return abs($reference - $epoch) <= max(0, $maxSkewSeconds);
    }

    private static function parse(string|DateTimeInterface $value, ?string $sourceTimezone): DateTimeImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }
        $tz = null;
        if ($sourceTimezone !== null) {
            if (! self::isValidTimezone($sourceTimezone)) {
                throw new InvalidArgumentException('invalid_timezone');
            }
            $tz = new DateTimeZone($sourceTimezone);
        }
        try {
            return new DateTimeImmutable($value, $tz ?? new DateTimeZone('UTC'));
        } catch (\Throwable) {
            throw new InvalidArgumentException('invalid_date_value');
        }
    }
}
