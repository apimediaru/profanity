<?php

namespace ApiMedia\Profanity\Filters;

use ApiMedia\Profanity\Contracts\ProfanityDictionaryContract;
use ApiMedia\Profanity\Contracts\ProfanityFilterContract;
use ApiMedia\Profanity\Contracts\ProfanityNormalizerContract;

/**
 * Filter for exact dictionary word matching.
 *
 * Checks if normalized words exist in the profanity dictionary.
 * Uses hash map (array_flip) for O(1) lookup performance.
 */
class ProfanityWordFilter implements ProfanityFilterContract
{
    /** @var array<string, int> */
    private array $wordSet;

    public function __construct(
        private ProfanityNormalizerContract $normalizer,
        private ProfanityDictionaryContract $dictionary
    ) {
        // Build hash map for O(1) lookups. Normalize keys so collapsed words like
        // "телеграмм" → "телеграм" match the normalized input from check().
        $this->wordSet = array_flip(array_map(
            fn (string $word) => $this->normalizer->normalize($word),
            $this->dictionary->getWords()
        ));
    }

    /**
     * Check if a word is profanity by exact match.
     *
     * @param  array{word: string, delimiter: string, isException: bool}  $token
     */
    public function check(array $token): bool
    {
        if ($token['isException'] || empty($token['word'])) {
            return false;
        }

        $normalized = $this->normalizer->normalize($token['word']);

        return isset($this->wordSet[$normalized]);
    }

    /**
     * Filter entire text (not used in pipeline, use check() instead).
     */
    public function filter(string $text): string
    {
        return $text;
    }
}
