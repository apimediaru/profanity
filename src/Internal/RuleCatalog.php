<?php

declare(strict_types=1);

namespace ApiMedia\Profanity\Internal;

use ApiMedia\Profanity\ProfanityNormalizer;
use ApiMedia\Profanity\ProfanityRuleReference;

/**
 * @internal
 *
 * @phpstan-import-type Origin from RuleSnapshot
 * @phpstan-import-type Origins from RuleSnapshot
 * @phpstan-import-type Groups from RuleSnapshot
 *
 * @phpstan-type Rows array<non-empty-list<Origin>>
 */
final class RuleCatalog
{
    /** @var array<string, Rows> */
    private array $activeIndex = [];

    /** @var array<string, Rows> */
    private array $excludedIndex = [];

    /**
     * @param  Groups  $groups
     * @param  array<Origin>  $regexSources
     * @param  Origins  $excluded
     * @param  array<string, int>  $sizes
     */
    public function __construct(
        private ProfanityNormalizer $normalizer,
        private array $regexSources = [],
        private array $excluded = [],
        public readonly array $sizes = [],
        private array $groups = [],
    ) {}

    /**
     * @param  Rows  $rows
     * @return Rows
     */
    private function index(string $kind, array $rows): array
    {
        if ($kind !== 'words' && $kind !== 'roots' && $kind !== 'exceptions') {
            return $rows;
        }

        $indexed = [];
        foreach ($rows as $key => $origins) {
            $key = $kind === 'exceptions'
                ? Text::normalizeException($this->normalizer, (string) $key)
                : $this->normalizer->normalize((string) $key);

            foreach ($origins as $origin) {
                $indexed[$key][] = $origin;
            }
        }

        return $indexed;
    }

    /** @return Rows */
    private function activeIndex(string $kind): array
    {
        $rows = [];
        foreach ($this->groups[$kind] ?? [] as $dictionaryKey => $group) {
            foreach ($group->entries() as [$key, $original]) {
                $rows[$key][] = [(string) $dictionaryKey, $original];
            }
        }

        return $this->index($kind, $rows);
    }

    /** @return list<array{string, ProfanityRuleReference}> */
    public function rules(string $kind, string $key, bool $excluded): array
    {
        if ($excluded) {
            $this->excludedIndex[$kind] ??= $this->index($kind, $this->excluded[$kind] ?? []);
            $rows = $this->excludedIndex[$kind][$key] ?? [];
        } else {
            $this->activeIndex[$kind] ??= $this->activeIndex($kind);
            $rows = $this->activeIndex[$kind][$key] ?? [];
            if ($kind === 'patterns' && isset($this->regexSources[$key])) {
                array_unshift($rows, $this->regexSources[$key]);
            }
        }

        $rules = [];
        foreach ($rows as [$dictionaryKey, $original]) {
            $rules[] = [$dictionaryKey, RuleEntries::describe($kind, $original)];
        }

        return $rules;
    }

    /** @return list<string> */
    public function excludedKeys(string $kind): array
    {
        $this->excludedIndex[$kind] ??= $this->index($kind, $this->excluded[$kind] ?? []);

        return array_map(strval(...), array_keys($this->excludedIndex[$kind]));
    }
}
