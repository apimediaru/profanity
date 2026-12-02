<?php

namespace ApiMedia\Profanity\Filters;

use ApiMedia\Profanity\Contracts\ProfanityDictionaryContract;
use ApiMedia\Profanity\Contracts\ProfanityFilterContract;
use ApiMedia\Profanity\Contracts\ProfanityNormalizerContract;

/**
 * Filter for root/substring matching.
 *
 * Detects profanity by matching word roots (e.g., "пизд", "хуй").
 * All roots are compiled into a single combined regex at construction
 * time so check() makes exactly one preg_match call per token.
 */
class ProfanityRootFilter implements ProfanityFilterContract
{
    private ?string $combinedPattern = null;

    public function __construct(
        private ProfanityNormalizerContract $normalizer,
        private ProfanityDictionaryContract $dictionary
    ) {
        $roots = $this->dictionary->getRoots();

        if (! empty($roots)) {
            $quoted = array_map(fn ($r) => preg_quote($r, '/'), $roots);
            $this->combinedPattern = '/('.implode('|', $quoted).')/u';
        }
    }

    /**
     * @param  array{word: string, delimiter: string, isException: bool}  $token
     */
    public function check(array $token): bool
    {
        if ($token['isException'] || empty($token['word']) || $this->combinedPattern === null) {
            return false;
        }

        $normalized = $this->normalizer->normalize($token['word']);

        return (bool) preg_match($this->combinedPattern, $normalized);
    }

    public function filter(string $text): string
    {
        return $text;
    }
}
