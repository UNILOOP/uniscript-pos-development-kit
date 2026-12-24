<?php

declare(strict_types=1);

namespace UniScript\PosSdk\Flow;

use Closure;
use InvalidArgumentException;

/** Resolves the values, rows and conditions of a flow against one event's data. */
final class FlowData
{
    /** @var array<string, array<string, mixed>|null> */
    private array $saved = [];

    /** @var list<array{path: string, reason_code: string}> */
    private array $missing = [];

    /** @var list<string> */
    private array $documents = [];

    /**
     * @param  array<string, mixed>  $roots  Data the flow can read, by first path segment.
     * @param  Closure(string, self): ?array<string, mixed>  $loadSaved
     * @param  array<string, Closure>  $functions
     */
    public function __construct(private array $roots, private readonly Closure $loadSaved, private readonly array $functions = []) {}

    /** @param array<string, mixed> $values */
    public function with(array $values): self
    {
        $copy = clone $this;
        $copy->roots = [...$this->roots, ...$values];
        // Saved information can depend on the current item, so an item scope looks it up again.
        if (array_key_exists('item', $values)) {
            $copy->saved = [];
        }
        $copy->missing = [];
        $copy->documents = [];

        return $copy;
    }

    public function put(string $root, string $key, mixed $value): void
    {
        $this->roots[$root][$key] = $value;
    }

    /** @param array<string, mixed>|null $record */
    public function remember(string $kind, ?array $record): void
    {
        $this->saved[$kind] = $record;
    }

    public function get(string $path): mixed
    {
        $segments = explode('.', $path);
        $root = array_shift($segments);
        if ($root === 'saved') {
            $kind = array_shift($segments) ?? '';
            if (! array_key_exists($kind, $this->saved)) {
                $this->saved[$kind] = ($this->loadSaved)($kind, $this);
            }
            $cursor = $this->saved[$kind];
        } else {
            $cursor = $this->roots[$root] ?? null;
        }
        foreach ($segments as $segment) {
            if (! is_array($cursor) || ! array_key_exists($segment, $cursor)) {
                return null;
            }
            $cursor = $cursor[$segment];
        }

        return $cursor;
    }

    /** @param list<string> $paths The first path that holds something. */
    public function first(array $paths): mixed
    {
        foreach ($paths as $path) {
            $value = $this->get($path);
            if (! self::blank($value)) {
                return $value;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $value */
    public function value(array $value): mixed
    {
        $resolved = match ($value['source'] ?? 'field') {
            'field' => self::inert($this->get((string) ($value['path'] ?? ''))),
            'fixed' => $value['value'] ?? null,
            'secret' => self::secret($value),
            'token' => ($value['prefix'] ?? '').self::signInPlaceholder((string) ($value['path'] ?? '')),
            'combine' => $this->combine($value),
            'document' => $this->document((string) ($value['path'] ?? 'order.prescription_pdf')),
            'function' => self::inert($this->callFunction((string) ($value['name'] ?? ''), $this)),
            default => throw new InvalidArgumentException('flow_value_source_unknown'),
        };
        foreach (is_array($value['formats'] ?? null) ? $value['formats'] : [] as $format) {
            if (is_string($format['timezone_from'] ?? null)) {
                $format['timezone'] = Formats::text($this->get($format['timezone_from'])) ?: 'UTC';
            }
            $resolved = Formats::apply($format, $resolved);
        }
        if (self::blank($resolved) && is_array($value['otherwise'] ?? null)) {
            return $this->value($value['otherwise']);
        }

        return $resolved;
    }

    /**
     * Build a request body from rows of "their field" and "our value".
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function build(array $rows): array
    {
        $body = [];
        foreach ($rows as $row) {
            if (is_array($row['when'] ?? null) && ! $this->matches($row['when'])) {
                continue;
            }
            $target = (string) ($row['to'] ?? '');
            if (is_string($row['each'] ?? null)) {
                $value = $this->buildList($row);
            } else {
                $value = $this->value($row['value'] ?? []);
            }
            if (self::blank($value)) {
                if (($row['required'] ?? false) === true) {
                    $this->missing[] = ['path' => $this->sourcePath($row), 'reason_code' => 'required'];
                }
                if (! array_key_exists('empty', $row)) {
                    continue;
                }
                $value = $row['empty'];
            }
            self::set($body, $target, $value);
        }

        return $body;
    }

    /** @param array<string, mixed> $condition */
    public function matches(array $condition): bool
    {
        $rules = is_array($condition['rules'] ?? null) ? $condition['rules'] : [];
        $test = fn (array $rule): bool => is_array($rule['rules'] ?? null) ? $this->matches($rule) : $this->rule($rule);

        return ($condition['match'] ?? 'all') === 'any' ? array_any($rules, $test) : array_all($rules, $test);
    }

    /** Fill {order.field} tokens in wording or an address path. */
    public function fill(string $text, bool $encode = false): string
    {
        return (string) preg_replace_callback('/\{([a-z_]+(?:\.[A-Za-z0-9_-]+)*)\}/', function (array $match) use ($encode): string {
            if ($encode && str_starts_with($match[1], 'secrets.')) {
                return self::secretPlaceholder(substr($match[1], 8));
            }
            $value = Formats::text(self::inert($this->get($match[1])));
            if ($encode && $value === '') {
                throw new FlowStop(FlowStop::REJECTED, 'flow.missing_information', [['path' => $match[1], 'reason_code' => 'required']]);
            }

            return $encode ? rawurlencode($value) : $value;
        }, $text);
    }

    /** @return list<array{path: string, reason_code: string}> */
    public function missing(): array
    {
        return $this->missing;
    }

    /** @return list<string> */
    public function documents(): array
    {
        return array_values(array_unique($this->documents));
    }

    public function callFunction(string $name, mixed ...$arguments): mixed
    {
        $function = $this->functions[$name] ?? throw new InvalidArgumentException('flow_function_missing');

        return $function(...$arguments);
    }

    public static function blank(mixed $value): bool
    {
        return $value === null || $value === [] || (is_string($value) && trim($value) === '');
    }

    /**
     * Order data must never be read as a host placeholder such as {{vault.key}}.
     */
    public static function inert(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::inert(...), $value);
        }

        return is_string($value) ? str_replace(['{{', '}}'], ['{ {', '} }'], $value) : $value;
    }

    /** @param array<string, mixed> $row */
    private function buildList(array $row): array
    {
        $items = [];
        foreach ($this->each((string) $row['each']) as $scope) {
            if (is_array($row['only'] ?? null) && ! $scope->matches($row['only'])) {
                continue;
            }
            $built = is_array($row['item'] ?? null) ? $scope->value($row['item']) : $scope->build($row['rows'] ?? []);
            $this->missing = [...$this->missing, ...$scope->missing];
            $this->documents = [...$this->documents, ...$scope->documents];
            if (! self::blank($built)) {
                $items[] = $built;
            }
        }

        return $items;
    }

    /** @return list<self> One scope per item, with item, parent, index and number set. */
    public function each(string $path): array
    {
        $scopes = [];
        foreach ($this->items($path) as $index => $item) {
            $scopes[] = $this->with(['item' => $item, 'parent' => $this->roots['item'] ?? null, 'index' => $index, 'number' => $index + 1, 'item_path' => $this->absolute($path).'.'.$index]);
        }

        return $scopes;
    }

    /** @return list<mixed> */
    public function items(string $path): array
    {
        $list = $this->get($path);

        return is_array($list) ? array_values(array_is_list($list) ? $list : [$list]) : [];
    }

    /** @param array<string, mixed> $rule */
    private function rule(array $rule): bool
    {
        $left = is_array($rule['value_of'] ?? null) ? $this->value($rule['value_of']) : $this->get((string) ($rule['field'] ?? ''));
        $expected = $rule['value'] ?? null;
        $same = static fn (mixed $a, mixed $b): bool => $a === $b || (is_scalar($a) && is_scalar($b) && mb_strtolower(Formats::text($a)) === mb_strtolower(Formats::text($b)));

        return match ($rule['is'] ?? 'present') {
            'present' => ! self::blank($left),
            'missing' => self::blank($left),
            'equals' => $same($left, $expected),
            'not_equals' => ! $same($left, $expected),
            'one_of' => array_any(is_array($expected) ? $expected : [], static fn (mixed $choice): bool => $same($left, $choice)),
            'not_one_of' => ! array_any(is_array($expected) ? $expected : [], static fn (mixed $choice): bool => $same($left, $choice)),
            'contains' => is_array($left) ? array_any($left, static fn (mixed $item): bool => $same($item, $expected)) : (Formats::text($expected) !== '' && mb_stripos(Formats::text($left), Formats::text($expected)) !== false),
            'more_than' => is_numeric($left) && is_numeric($expected) && (float) $left > (float) $expected,
            'less_than' => is_numeric($left) && is_numeric($expected) && (float) $left < (float) $expected,
            'listed_in' => array_any($this->items((string) ($rule['list'] ?? '')), fn (mixed $item): bool => $same($left, is_array($item) ? ($item[$rule['key'] ?? ''] ?? null) : $item)),
            'at_least_years_old' => is_string($born = Formats::apply(['name' => 'date'], $left)) && $born <= gmdate('Y-m-d', (int) strtotime('-'.max(0, (int) $expected).' years')),
            'not_po_box' => ! preg_match('/\bP\.?\s*O\.?\s*(?:BOX|B)\b/i', Formats::text($left)),
            'empty_list' => $left === [],
            'valid_npi' => Formats::validNpi(Formats::text($left)),
            'valid_ndc' => Formats::apply(['name' => 'ndc11'], $left) !== null,
            'valid_phone' => Formats::apply(['name' => 'phone10'], $left) !== null,
            default => throw new InvalidArgumentException('flow_condition_unknown'),
        };
    }

    /** @param array<string, mixed> $value */
    private function combine(array $value): ?string
    {
        $parts = array_map(fn (array $part): string => Formats::text($this->value($part)), is_array($value['parts'] ?? null) ? $value['parts'] : []);
        if (($value['skip_empty'] ?? true) === true) {
            $parts = array_filter($parts, static fn (string $part): bool => $part !== '');
        }

        return $parts === [] ? null : implode((string) ($value['separator'] ?? ''), $parts);
    }

    private function document(string $path): ?string
    {
        $handle = $this->get($path);
        if (! is_string($handle) || ! preg_match('/\A[a-zA-Z0-9._:-]{1,120}\z/D', $handle)) {
            return null;
        }
        $this->documents[] = $handle;

        return '{{doc_base64:'.$handle.'}}';
    }

    /** @param array<string, mixed> $value */
    private static function secret(array $value): string
    {
        return self::secretPlaceholder((string) ($value['path'] ?? ''), (string) ($value['prefix'] ?? ''));
    }

    /** The host swaps this for the real value. The package never sees it. */
    public static function secretPlaceholder(string $field, string $prefix = ''): string
    {
        if (! preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $field)) {
            throw new InvalidArgumentException('flow_secret_invalid');
        }

        return $prefix.'{{vault.'.$field.'}}';
    }

    /** The runner swaps this for the host's own placeholder once we are signed in. */
    private static function signInPlaceholder(string $name): string
    {
        if (! preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $name)) {
            throw new InvalidArgumentException('flow_sign_in_value_invalid');
        }

        return '{{sign_in.'.$name.'}}';
    }

    /** @param array<string, mixed> $row */
    private function sourcePath(array $row): string
    {
        $path = $row['each'] ?? $row['value']['path'] ?? $row['value']['parts'][0]['path'] ?? null;

        return is_string($path) && $path !== '' ? $this->absolute($path) : (string) ($row['to'] ?? 'order');
    }

    public function absolute(string $path): string
    {
        $itemPath = $this->roots['item_path'] ?? null;

        return is_string($itemPath) && ($path === 'item' || str_starts_with($path, 'item.')) ? $itemPath.substr($path, 4) : $path;
    }

    /** @param array<int|string, mixed> $body */
    private static function set(array &$body, string $path, mixed $value): void
    {
        if ($path === '') {
            throw new InvalidArgumentException('flow_target_missing');
        }
        $cursor = &$body;
        foreach (explode('.', $path) as $segment) {
            if (! is_array($cursor)) {
                $cursor = [];
            }
            $key = ctype_digit($segment) ? (int) $segment : $segment;
            $cursor[$key] ??= null;
            $cursor = &$cursor[$key];
        }
        $cursor = $value;
    }
}
