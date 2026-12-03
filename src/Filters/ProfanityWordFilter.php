<?php

namespace ApiMedia\Profanity\Filters;

use ApiMedia\Profanity\Contracts\ProfanityDictionaryContract;
use ApiMedia\Profanity\Contracts\ProfanityFilterContract;
use ApiMedia\Profanity\Contracts\ProfanityNormalizerContract;
use ApiMedia\Profanity\Internal\HitCollector;

/**
 * Filter for exact dictionary word matching.
 *
 * Checks if normalized words exist in the profanity dictionary.
 * Uses hash map (array_flip) for O(1) lookup performance.
 *
 * @internal
 */
final class ProfanityWordFilter implements ProfanityFilterContract
{
    /** @var array<string, int> */
    private array $wordSet;

    public function __construct(
        private ProfanityNormalizerContract $normalizer,
        ProfanityDictionaryContract $dictionary
    ) {
        // Build hash map for O(1) lookups. Normalize keys so collapsed words like
        // "телеграмм" → "телеграм" match the normalized input from check().
        $this->wordSet = array_flip(array_map(
            fn (string $word) => $this->normalizer->normalize($word),
            $dictionary->getWords()
        ));
    }

    public function check(string $word, ?HitCollector $sink = null, ?string $normalized = null): bool
    {
        if ($word === '') {
            return false;
        }

        $normalized ??= $this->normalizer->normalize($word);

        if (! isset($this->wordSet[$normalized])) {
            return false;
        }

        $sink?->decide('words', $normalized, $normalized);

        return true;
    }

    public function inspect(string $word, HitCollector $sink): void
    {
        $normalized = $this->normalizer->normalize($word);
        if (isset($this->wordSet[$normalized])) {
            $sink->tokenRule('words', $normalized, $normalized);
        }
        $sink->tokenRule('words', $normalized, $normalized, excluded: true);
    }
}
