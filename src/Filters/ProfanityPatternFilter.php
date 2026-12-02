<?php

namespace ApiMedia\Profanity\Filters;

use ApiMedia\Profanity\Contracts\ProfanityDictionaryContract;
use ApiMedia\Profanity\Contracts\ProfanityFilterContract;

/**
 * Filter for obfuscation pattern matching.
 *
 * Detects profanity with inserted symbols like "х*й", "п*зд*" etc.
 * All patterns are compiled into a single combined regex at construction
 * time so check() makes exactly one preg_match call per token.
 */
class ProfanityPatternFilter implements ProfanityFilterContract
{
    private ?string $combinedPattern = null;

    public function __construct(
        private ProfanityDictionaryContract $dictionary
    ) {
        $patterns = $this->dictionary->getPatterns();

        if (! empty($patterns)) {
            $this->combinedPattern = '/('.implode('|', $patterns).')/iu';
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

        return (bool) preg_match($this->combinedPattern, $token['word']);
    }

    public function filter(string $text): string
    {
        return $text;
    }
}
