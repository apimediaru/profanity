<?php

declare(strict_types=1);

namespace ApiMedia\Profanity\Internal;

use ReflectionReference;

/**
 * Rows from one dictionary and stage. Repeated column names and values are
 * shared. Keep uncommon shapes and PHP references verbatim.
 *
 * @internal
 */
final class RuleRows
{
    /** @var list<string> */
    private array $keys = [];

    /** @var array<mixed>|null */
    private ?array $template = null;

    /** @var list<int|string> */
    private array $fields = [];

    /** @var array<array<mixed>> */
    private array $overrides = [];

    /** @var array<int, string|array<mixed>> */
    private array $originals = [];

    /** @param string|array<mixed> $original */
    public function add(string $key, string|array $original): void
    {
        $offset = count($this->keys);
        $this->keys[] = $key;
        if (is_string($original)) {
            if ($original !== $key || $this->template !== null) {
                $this->originals[$offset] = $original;
            }

            return;
        }

        $fields = array_keys($original);
        foreach ($original as $field => $value) {
            if (is_array($value) || is_float($value) || ReflectionReference::fromArrayElement($original, $field) !== null) {
                $this->originals[$offset] = $original;

                return;
            }
        }

        if ($offset === 0) {
            $this->fields = $fields;
            $this->template = $original;
        }
        if ($this->template === null || $fields !== $this->fields) {
            $this->originals[$offset] = $original;

            return;
        }

        foreach ($original as $field => $value) {
            if ($field === 'pattern' ? $value !== $key : $value !== $this->template[$field]) {
                $this->overrides[$field][$offset] = $value;
            }
        }
    }

    /** @return \Generator<int, array{string, string|array<mixed>}> */
    public function entries(): \Generator
    {
        foreach ($this->keys as $offset => $key) {
            if (isset($this->originals[$offset]) || $this->template === null) {
                yield [$key, $this->originals[$offset] ?? $key];

                continue;
            }

            $row = $this->template;
            $row['pattern'] = $key;
            foreach ($this->overrides as $field => $values) {
                if (array_key_exists($offset, $values)) {
                    $row[$field] = $values[$offset];
                }
            }

            yield [$key, $row];
        }
    }

    public function count(): int
    {
        return count($this->keys);
    }
}
