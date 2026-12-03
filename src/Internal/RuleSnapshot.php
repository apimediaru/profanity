<?php

declare(strict_types=1);

namespace ApiMedia\Profanity\Internal;

use ApiMedia\Profanity\ProfanityNormalizer;

/**
 * @internal
 *
 * @phpstan-type Origin array{string, string|array<mixed>}
 * @phpstan-type Groups array<string, array<string, RuleRows>>
 * @phpstan-type Origins array<string, array<non-empty-list<Origin>>>
 */
final readonly class RuleSnapshot
{
    /**
     * @param  Groups  $groups
     * @param  array<Origin>  $regexSources
     * @param  Origins  $excluded
     * @param  list<string>  $keys
     */
    public function __construct(
        private ProfanityNormalizer $normalizer,
        private array $groups,
        private array $regexSources,
        private array $excluded,
        private array $keys,
    ) {}

    public function catalog(): RuleCatalog
    {
        $sizes = array_fill_keys($this->keys, 0);
        foreach ($this->groups as $dictionaries) {
            foreach ($dictionaries as $dictionaryKey => $rows) {
                $sizes[$dictionaryKey] = ($sizes[$dictionaryKey] ?? 0) + $rows->count();
            }
        }

        foreach ($this->regexSources as [$dictionaryKey]) {
            $sizes[$dictionaryKey] = ($sizes[$dictionaryKey] ?? 0) + 1;
        }

        return new RuleCatalog($this->normalizer, $this->regexSources, $this->excluded, $sizes, $this->groups);
    }
}
