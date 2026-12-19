<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Support;

use InvalidArgumentException;
use JsonException;

/**
 * Fluent builder and validator for Protocol v2 structured PDF specifications
 * matching host PackageDocumentService::renderPdf() (mode: 'structured').
 */
final class PdfDocumentBuilder
{
    public const int MAX_INPUT_BYTES = 262_144;

    public const int MAX_TITLE_LENGTH = 200;

    public const int MAX_SUBTITLE_LENGTH = 300;

    public const int MAX_BANNER_LENGTH = 300;

    public const int MAX_FOOTER_LENGTH = 500;

    public const int MAX_METADATA_ITEMS = 40;

    public const int MAX_SECTIONS = 30;

    public const int MAX_SECTION_HEADING_LENGTH = 200;

    public const int MAX_SECTION_KEY_VALUES = 60;

    public const int MAX_SECTION_PARAGRAPHS = 50;

    public const int MAX_PARAGRAPH_LENGTH = 4000;

    public const int MAX_TABLE_COLUMNS = 20;

    public const int MAX_TABLE_COLUMN_LENGTH = 160;

    public const int MAX_TABLE_ROWS = 500;

    public const int MAX_TABLE_CELL_LENGTH = 1000;

    public const int MAX_KEY_LABEL_LENGTH = 160;

    public const int MAX_KEY_VALUE_LENGTH = 2000;

    public const int MAX_NOTES = 20;

    public const int MAX_NOTE_LENGTH = 2000;

    public const int MAX_SINGLE_NOTE_LENGTH = 4000;

    /** @var list<string> */
    public const array PAPERS = ['letter', 'a4'];

    /** @var list<string> */
    public const array ORIENTATIONS = ['portrait', 'landscape'];

    private ?string $title = null;

    private ?string $subtitle = null;

    private ?string $banner = null;

    /** @var list<array{label: string, value: string}> */
    private array $metadata = [];

    /**
     * @var list<array{
     *     heading: ?string,
     *     key_values: list<array{label: string, value: string}>,
     *     paragraphs: list<string>,
     *     table: ?array{columns: list<string>, rows: list<list<string>>}
     * }>
     */
    private array $sections = [];

    /** @var list<string> */
    private array $notes = [];

    private ?string $footer = null;

    private string $paper = 'letter';

    private string $orientation = 'portrait';

    private function __construct() {}

    public static function make(?string $title = null): self
    {
        $builder = new self;
        if ($title !== null) {
            $builder->title($title);
        }

        return $builder;
    }

    public function title(string $title): self
    {
        $this->title = self::cleanText($title, self::MAX_TITLE_LENGTH, required: true);

        return $this;
    }

    public function subtitle(?string $subtitle): self
    {
        $this->subtitle = self::cleanText($subtitle, self::MAX_SUBTITLE_LENGTH);

        return $this;
    }

    public function banner(?string $banner): self
    {
        $this->banner = self::cleanText($banner, self::MAX_BANNER_LENGTH);

        return $this;
    }

    /**
     * Append top-level metadata key-value pairs (associative map or list of {label, value} entries).
     *
     * @param  array<int|string, mixed>  $pairs
     */
    public function metadata(array $pairs): self
    {
        $normalized = self::normalizeKeyValues($pairs, self::MAX_METADATA_ITEMS);
        if (count($this->metadata) + count($normalized) > self::MAX_METADATA_ITEMS) {
            throw new InvalidArgumentException('package_pdf_spec_invalid');
        }
        foreach ($normalized as $entry) {
            $this->metadata[] = $entry;
        }

        return $this;
    }

    /**
     * Start a new document section. Subsequent keyValues(), paragraph(), and table() calls target this section.
     *
     * @param  (callable(self): void)|null  $configure
     */
    public function section(?string $heading = null, ?callable $configure = null): self
    {
        if (count($this->sections) >= self::MAX_SECTIONS) {
            throw new InvalidArgumentException('package_pdf_spec_invalid');
        }
        $this->sections[] = [
            'heading' => self::cleanText($heading, self::MAX_SECTION_HEADING_LENGTH),
            'key_values' => [],
            'paragraphs' => [],
            'table' => null,
        ];
        if ($configure !== null) {
            $configure($this);
        }

        return $this;
    }

    /**
     * Append key-value pairs to the current section (opening an untitled section if none exists).
     *
     * @param  array<int|string, mixed>  $pairs
     */
    public function keyValues(array $pairs): self
    {
        $index = $this->ensureCurrentSectionIndex();
        $normalized = self::normalizeKeyValues($pairs, self::MAX_SECTION_KEY_VALUES);
        if (count($this->sections[$index]['key_values']) + count($normalized) > self::MAX_SECTION_KEY_VALUES) {
            throw new InvalidArgumentException('package_pdf_spec_invalid');
        }
        foreach ($normalized as $entry) {
            $this->sections[$index]['key_values'][] = $entry;
        }

        return $this;
    }

    /**
     * Append a paragraph to the current section (opening an untitled section if none exists).
     */
    public function paragraph(string $text): self
    {
        $index = $this->ensureCurrentSectionIndex();
        if (count($this->sections[$index]['paragraphs']) >= self::MAX_SECTION_PARAGRAPHS) {
            throw new InvalidArgumentException('package_pdf_spec_invalid');
        }
        $cleaned = self::cleanText($text, self::MAX_PARAGRAPH_LENGTH, required: true);
        if ($cleaned !== null) {
            $this->sections[$index]['paragraphs'][] = $cleaned;
        }

        return $this;
    }

    /**
     * Attach a table to the current section (or start a continuation untitled section if the current section already has a table).
     *
     * @param  list<string>  $columns
     * @param  list<list<string|int|float|bool|null>>  $rows
     */
    public function table(array $columns, array $rows = []): self
    {
        $index = $this->ensureCurrentSectionIndex();
        if ($this->sections[$index]['table'] !== null) {
            $this->section(null);
            $index = count($this->sections) - 1;
        }
        $this->sections[$index]['table'] = self::normalizeTable([
            'columns' => $columns,
            'rows' => $rows,
        ]);

        return $this;
    }

    /**
     * Append one or more document notes rendered in the footer notes callout box.
     *
     * @param  string|list<string>  $notes
     */
    public function notes(string|array $notes): self
    {
        $items = is_string($notes) ? [$notes] : $notes;
        if (! array_is_list($items)) {
            throw new InvalidArgumentException('package_pdf_spec_invalid');
        }
        if (count($this->notes) + count($items) > self::MAX_NOTES) {
            throw new InvalidArgumentException('package_pdf_spec_invalid');
        }
        foreach ($items as $item) {
            $cleaned = self::cleanText($item, self::MAX_NOTE_LENGTH, required: true);
            if ($cleaned !== null) {
                $this->notes[] = $cleaned;
            }
        }

        return $this;
    }

    public function footer(?string $footer): self
    {
        $this->footer = self::cleanText($footer, self::MAX_FOOTER_LENGTH);

        return $this;
    }

    public function paper(string $paper): self
    {
        if (! in_array($paper, self::PAPERS, true)) {
            throw new InvalidArgumentException('package_pdf_layout_invalid');
        }
        $this->paper = $paper;

        return $this;
    }

    public function orientation(string $orientation): self
    {
        if (! in_array($orientation, self::ORIENTATIONS, true)) {
            throw new InvalidArgumentException('package_pdf_layout_invalid');
        }
        $this->orientation = $orientation;

        return $this;
    }

    /**
     * Serialize to the exact structured PDF spec array accepted by host `documents.render_pdf`.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if ($this->title === null || $this->title === '') {
            throw new InvalidArgumentException('package_pdf_spec_invalid');
        }

        $spec = [
            'title' => $this->title,
        ];
        if ($this->subtitle !== null) {
            $spec['subtitle'] = $this->subtitle;
        }
        if ($this->banner !== null) {
            $spec['banner'] = $this->banner;
        }
        if ($this->metadata !== []) {
            $spec['metadata'] = $this->metadata;
        }
        if ($this->sections !== []) {
            $sectionsOut = [];
            foreach ($this->sections as $section) {
                $entry = [];
                if ($section['heading'] !== null) {
                    $entry['heading'] = $section['heading'];
                }
                if ($section['key_values'] !== []) {
                    $entry['key_values'] = $section['key_values'];
                }
                if ($section['paragraphs'] !== []) {
                    $entry['paragraphs'] = $section['paragraphs'];
                }
                if ($section['table'] !== null) {
                    $entry['table'] = $section['table'];
                }
                $sectionsOut[] = $entry;
            }
            $spec['sections'] = $sectionsOut;
        }
        if ($this->notes !== []) {
            $spec['notes'] = $this->notes;
        }
        if ($this->footer !== null) {
            $spec['footer'] = $this->footer;
        }
        $spec['paper'] = $this->paper;
        $spec['orientation'] = $this->orientation;

        self::validateSpec($spec);

        return $spec;
    }

    /**
     * Validate a full `documents.render_pdf` structured-mode arguments array matching host PackageDocumentService.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{
     *     title: string,
     *     subtitle: ?string,
     *     banner: ?string,
     *     metadata: list<array{label: string, value: string}>,
     *     sections: list<array{
     *         heading: ?string,
     *         key_values: list<array{label: string, value: string}>,
     *         paragraphs: list<string>,
     *         table: ?array{columns: list<string>, rows: list<list<string>>}
     *     }>,
     *     notes: list<string>,
     *     footer: ?string,
     *     paper: string,
     *     orientation: string
     * }
     */
    public static function validateRenderArguments(array $arguments): array
    {
        if (array_key_exists('spec', $arguments)) {
            if (! is_array($arguments['spec'])
                || array_diff(array_keys($arguments), ['mode', 'document_role', 'document_key', 'paper', 'orientation', 'spec']) !== []) {
                throw new InvalidArgumentException('package_pdf_spec_invalid');
            }
            $rawSpec = $arguments['spec'];
        } else {
            $rawSpec = array_diff_key($arguments, array_flip(['mode', 'document_role', 'document_key']));
        }

        $normalized = self::validateSpec($rawSpec);
        $paper = $arguments['paper'] ?? $normalized['paper'];
        $orientation = $arguments['orientation'] ?? $normalized['orientation'];

        if (! is_string($paper) || ! in_array($paper, self::PAPERS, true)) {
            throw new InvalidArgumentException('package_pdf_layout_invalid');
        }
        if (! is_string($orientation) || ! in_array($orientation, self::ORIENTATIONS, true)) {
            throw new InvalidArgumentException('package_pdf_layout_invalid');
        }

        $normalized['paper'] = $paper;
        $normalized['orientation'] = $orientation;

        return $normalized;
    }

    /**
     * Validate and normalize a raw structured spec array matching host PackageDocumentService::validateStructuredSpec().
     *
     * @param  array<string, mixed>  $rawSpec
     * @return array{
     *     title: string,
     *     subtitle: ?string,
     *     banner: ?string,
     *     metadata: list<array{label: string, value: string}>,
     *     sections: list<array{
     *         heading: ?string,
     *         key_values: list<array{label: string, value: string}>,
     *         paragraphs: list<string>,
     *         table: ?array{columns: list<string>, rows: list<list<string>>}
     *     }>,
     *     notes: list<string>,
     *     footer: ?string,
     *     paper: string,
     *     orientation: string
     * }
     */
    public static function validateSpec(array $rawSpec): array
    {
        try {
            $encoded = json_encode($rawSpec, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('package_pdf_spec_invalid');
        }

        if (strlen($encoded) > self::MAX_INPUT_BYTES) {
            throw new InvalidArgumentException('package_pdf_input_too_large');
        }

        $allowedSpecKeys = ['title', 'subtitle', 'banner', 'metadata', 'sections', 'notes', 'footer', 'paper', 'orientation'];
        if (array_diff(array_keys($rawSpec), $allowedSpecKeys) !== []) {
            throw new InvalidArgumentException('package_pdf_spec_invalid');
        }

        $paper = $rawSpec['paper'] ?? 'letter';
        $orientation = $rawSpec['orientation'] ?? 'portrait';
        if (! is_string($paper) || ! in_array($paper, self::PAPERS, true)) {
            throw new InvalidArgumentException('package_pdf_layout_invalid');
        }
        if (! is_string($orientation) || ! in_array($orientation, self::ORIENTATIONS, true)) {
            throw new InvalidArgumentException('package_pdf_layout_invalid');
        }

        $title = self::cleanText($rawSpec['title'] ?? null, self::MAX_TITLE_LENGTH, required: true);
        $subtitle = self::cleanText($rawSpec['subtitle'] ?? null, self::MAX_SUBTITLE_LENGTH);
        $banner = self::cleanText($rawSpec['banner'] ?? null, self::MAX_BANNER_LENGTH);
        $footer = self::cleanText($rawSpec['footer'] ?? null, self::MAX_FOOTER_LENGTH);
        $metadata = self::normalizeKeyValues($rawSpec['metadata'] ?? [], self::MAX_METADATA_ITEMS);

        $sectionsRaw = $rawSpec['sections'] ?? [];
        if (! is_array($sectionsRaw) || ! array_is_list($sectionsRaw) || count($sectionsRaw) > self::MAX_SECTIONS) {
            throw new InvalidArgumentException('package_pdf_spec_invalid');
        }

        $sections = [];
        foreach ($sectionsRaw as $section) {
            if (! is_array($section)) {
                throw new InvalidArgumentException('package_pdf_spec_invalid');
            }
            if (array_diff(array_keys($section), ['heading', 'key_values', 'paragraphs', 'table']) !== []) {
                throw new InvalidArgumentException('package_pdf_spec_invalid');
            }

            $heading = self::cleanText($section['heading'] ?? null, self::MAX_SECTION_HEADING_LENGTH);
            $keyValues = self::normalizeKeyValues($section['key_values'] ?? [], self::MAX_SECTION_KEY_VALUES);

            $paragraphsRaw = $section['paragraphs'] ?? [];
            if (! is_array($paragraphsRaw) || ! array_is_list($paragraphsRaw) || count($paragraphsRaw) > self::MAX_SECTION_PARAGRAPHS) {
                throw new InvalidArgumentException('package_pdf_spec_invalid');
            }
            $paragraphs = [];
            foreach ($paragraphsRaw as $paragraph) {
                $text = self::cleanText($paragraph, self::MAX_PARAGRAPH_LENGTH, required: true);
                if ($text !== null) {
                    $paragraphs[] = $text;
                }
            }

            $table = null;
            if (array_key_exists('table', $section) && $section['table'] !== null) {
                $table = self::normalizeTable($section['table']);
            }

            $sections[] = [
                'heading' => $heading,
                'key_values' => $keyValues,
                'paragraphs' => $paragraphs,
                'table' => $table,
            ];
        }

        $notesRaw = $rawSpec['notes'] ?? [];
        $notes = [];
        if (is_string($notesRaw)) {
            $note = self::cleanText($notesRaw, self::MAX_SINGLE_NOTE_LENGTH);
            if ($note !== null) {
                $notes[] = $note;
            }
        } elseif (is_array($notesRaw) && array_is_list($notesRaw) && count($notesRaw) <= self::MAX_NOTES) {
            foreach ($notesRaw as $noteItem) {
                $note = self::cleanText($noteItem, self::MAX_NOTE_LENGTH, required: true);
                if ($note !== null) {
                    $notes[] = $note;
                }
            }
        } elseif ($notesRaw !== null) {
            throw new InvalidArgumentException('package_pdf_spec_invalid');
        }

        return [
            'title' => (string) $title,
            'subtitle' => $subtitle,
            'banner' => $banner,
            'metadata' => $metadata,
            'sections' => $sections,
            'notes' => $notes,
            'footer' => $footer,
            'paper' => $paper,
            'orientation' => $orientation,
        ];
    }

    private function ensureCurrentSectionIndex(): int
    {
        if ($this->sections === []) {
            $this->section(null);
        }

        return count($this->sections) - 1;
    }

    /**
     * @return list<array{label: string, value: string}>
     */
    private static function normalizeKeyValues(mixed $raw, int $maxItems): array
    {
        if ($raw === null || $raw === []) {
            return [];
        }
        if (! is_array($raw) || count($raw) > $maxItems) {
            throw new InvalidArgumentException('package_pdf_spec_invalid');
        }

        $pairs = [];
        if (array_is_list($raw)) {
            foreach ($raw as $entry) {
                if (! is_array($entry)) {
                    throw new InvalidArgumentException('package_pdf_spec_invalid');
                }
                $label = self::cleanText($entry['label'] ?? $entry['key'] ?? null, self::MAX_KEY_LABEL_LENGTH, required: true);
                $value = self::scalarToString($entry['value'] ?? '', self::MAX_KEY_VALUE_LENGTH);
                $pairs[] = ['label' => (string) $label, 'value' => $value];
            }

            return $pairs;
        }

        foreach ($raw as $key => $value) {
            if (! is_string($key) || trim($key) === '') {
                throw new InvalidArgumentException('package_pdf_spec_invalid');
            }
            $pairs[] = [
                'label' => mb_substr(trim($key), 0, self::MAX_KEY_LABEL_LENGTH),
                'value' => self::scalarToString($value, self::MAX_KEY_VALUE_LENGTH),
            ];
        }

        return $pairs;
    }

    /**
     * @return array{columns: list<string>, rows: list<list<string>>}
     */
    private static function normalizeTable(mixed $raw): array
    {
        if (! is_array($raw) || array_diff(array_keys($raw), ['columns', 'rows']) !== []) {
            throw new InvalidArgumentException('package_pdf_spec_invalid');
        }

        $columnsRaw = $raw['columns'] ?? null;
        $rowsRaw = $raw['rows'] ?? [];

        if (! is_array($columnsRaw) || ! array_is_list($columnsRaw) || $columnsRaw === [] || count($columnsRaw) > self::MAX_TABLE_COLUMNS) {
            throw new InvalidArgumentException('package_pdf_spec_invalid');
        }
        if (! is_array($rowsRaw) || ! array_is_list($rowsRaw) || count($rowsRaw) > self::MAX_TABLE_ROWS) {
            throw new InvalidArgumentException('package_pdf_spec_invalid');
        }

        $columns = [];
        foreach ($columnsRaw as $column) {
            $columns[] = (string) self::cleanText($column, self::MAX_TABLE_COLUMN_LENGTH, required: true);
        }

        $columnCount = count($columns);
        $rows = [];
        foreach ($rowsRaw as $row) {
            if (! is_array($row) || ! array_is_list($row) || count($row) > $columnCount) {
                throw new InvalidArgumentException('package_pdf_spec_invalid');
            }
            $cells = [];
            for ($i = 0; $i < $columnCount; $i++) {
                $cells[] = self::scalarToString($row[$i] ?? '', self::MAX_TABLE_CELL_LENGTH);
            }
            $rows[] = $cells;
        }

        return [
            'columns' => $columns,
            'rows' => $rows,
        ];
    }

    private static function cleanText(mixed $value, int $maxLength, bool $required = false): ?string
    {
        if ($value === null) {
            if ($required) {
                throw new InvalidArgumentException('package_pdf_spec_invalid');
            }

            return null;
        }
        if (! is_string($value)) {
            throw new InvalidArgumentException('package_pdf_spec_invalid');
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            if ($required) {
                throw new InvalidArgumentException('package_pdf_spec_invalid');
            }

            return null;
        }
        if (mb_strlen($trimmed) > $maxLength) {
            throw new InvalidArgumentException('package_pdf_spec_invalid');
        }

        return $trimmed;
    }

    private static function scalarToString(mixed $value, int $maxLength): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            throw new InvalidArgumentException('package_pdf_spec_invalid');
        }
        $string = trim((string) $value);
        if (mb_strlen($string) > $maxLength) {
            throw new InvalidArgumentException('package_pdf_spec_invalid');
        }

        return $string;
    }
}
