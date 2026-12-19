<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Support;

use InvalidArgumentException;

/** RFC 4180 CSV parser and builder with CSV formula-injection neutralization. */
final class CsvHelper
{
    /**
     * @return list<array<int|string, string>>
     */
    public static function parse(string $csv, bool $hasHeader = true, string $delimiter = ',', int $maxRows = 10000): array
    {
        if (strlen($delimiter) !== 1) {
            throw new InvalidArgumentException('csv_delimiter_invalid');
        }
        if (str_starts_with($csv, "\xEF\xBB\xBF")) {
            $csv = substr($csv, 3);
        }
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            throw new InvalidArgumentException('csv_stream_failed');
        }
        try {
            fwrite($stream, $csv);
            rewind($stream);
            $headers = null;
            $rows = [];
            while (($row = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
                if ($row === [null]) {
                    continue;
                }
                if ($hasHeader && $headers === null) {
                    $headers = array_map(static fn (?string $col): string => trim((string) $col), $row);

                    continue;
                }
                if (count($rows) >= $maxRows) {
                    throw new InvalidArgumentException('csv_row_limit');
                }
                if ($headers !== null) {
                    $assoc = [];
                    foreach ($headers as $index => $colName) {
                        if ($colName === '') {
                            continue;
                        }
                        $assoc[$colName] = (string) ($row[$index] ?? '');
                    }
                    $rows[] = $assoc;
                } else {
                    $rows[] = array_map(static fn (?string $cell): string => (string) $cell, $row);
                }
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param  list<array<int|string, mixed>>  $rows
     * @param  list<string>|null  $headers
     */
    public static function build(array $rows, ?array $headers = null, string $delimiter = ',', bool $neutralizeFormulas = true): string
    {
        if (strlen($delimiter) !== 1) {
            throw new InvalidArgumentException('csv_delimiter_invalid');
        }
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            throw new InvalidArgumentException('csv_stream_failed');
        }
        try {
            if ($headers === null && $rows !== [] && ! array_is_list($rows[0])) {
                $headers = array_map(strval(...), array_keys($rows[0]));
            }
            if ($headers !== null) {
                fputcsv($stream, array_map(static fn (string $cell): string => $neutralizeFormulas ? self::safeCell($cell) : $cell, $headers), $delimiter, '"', '');
            }
            foreach ($rows as $row) {
                $ordered = $headers !== null && ! array_is_list($row)
                    ? array_map(static fn (string $key): string => self::formatValue($row[$key] ?? '', $neutralizeFormulas), $headers)
                    : array_map(static fn (mixed $val): string => self::formatValue($val, $neutralizeFormulas), array_values($row));
                fputcsv($stream, $ordered, $delimiter, '"', '');
            }
            rewind($stream);

            return (string) stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }

    private static function formatValue(mixed $value, bool $neutralizeFormulas): string
    {
        $text = is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? (string) $value : '');

        return $neutralizeFormulas ? self::safeCell($text) : $text;
    }

    private static function safeCell(string $cell): string
    {
        if ($cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$cell;
        }

        return $cell;
    }
}
