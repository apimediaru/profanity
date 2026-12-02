<?php

namespace ApiMedia\Profanity\Pipelines;

use ApiMedia\Profanity\Contracts\ProfanityDictionaryContract;
use ApiMedia\Profanity\Contracts\ProfanityNormalizerContract;
use ApiMedia\Profanity\Contracts\ProfanityPipelineContract;
use ApiMedia\Profanity\Filters\ProfanityPatternFilter;
use ApiMedia\Profanity\Filters\ProfanityRootFilter;
use ApiMedia\Profanity\Filters\ProfanityWordFilter;

/**
 * Pipeline for filtering profanity at the word/token level.
 *
 * This pipeline tokenizes the text, marks exception words centrally,
 * then runs tokens through a sequence of filters: Word → Pattern → Root.
 *
 * The order encodes a performance/precision tradeoff:
 * - ProfanityWordFilter: Exact dictionary matches (cheapest, most precise)
 * - ProfanityPatternFilter: Obfuscation patterns like "х*й" (moderate cost)
 * - ProfanityRootFilter: Substring matching (most expensive, most permissive)
 */
class ProfanityFilterPipeline implements ProfanityPipelineContract
{
    private ProfanityWordFilter $wordFilter;

    private ProfanityPatternFilter $patternFilter;

    private ProfanityRootFilter $rootFilter;

    public function __construct(
        private ProfanityNormalizerContract $normalizer,
        private ProfanityDictionaryContract $dictionary
    ) {
        // Inline filter creation for simplicity
        $this->wordFilter = new ProfanityWordFilter($normalizer, $dictionary);
        $this->patternFilter = new ProfanityPatternFilter($dictionary);
        $this->rootFilter = new ProfanityRootFilter($normalizer, $dictionary);
    }

    public function process(string $text): string
    {
        if (empty($text)) {
            return $text;
        }

        // Tokenize once
        $tokens = $this->tokenize($text);

        // Mark exceptions centrally to avoid redundant checks in each filter
        $tokens = $this->markExceptions($tokens);

        // Process tokens through filter sequence
        $result = '';

        foreach ($tokens as $token) {
            if ($this->shouldSkipToken($token)) {
                $result .= $token['word'].$token['delimiter'];

                continue;
            }

            // Run through filter pipeline: Word → Pattern → Root
            $isProfanity = $this->wordFilter->check($token)
                || $this->patternFilter->check($token)
                || $this->rootFilter->check($token);

            if ($isProfanity) {
                $result .= str_repeat('*', mb_strlen($token['word'])).$token['delimiter'];
            } else {
                $result .= $token['word'].$token['delimiter'];
            }
        }

        return $result;
    }

    /**
     * Tokenize text into word/delimiter pairs.
     *
     * @return list<array{word: string, delimiter: string, isException: bool}>
     */
    private function tokenize(string $text): array
    {
        $tokens = [];
        $currentWord = '';
        $currentDelimiter = '';
        $length = mb_strlen($text);

        for ($i = 0; $i < $length; $i++) {
            $char = mb_substr($text, $i, 1);

            if (preg_match('/[\p{L}\p{N}@#%!*$]/u', $char)) {
                if ($currentDelimiter !== '') {
                    $tokens[] = [
                        'word' => $currentWord,
                        'delimiter' => $currentDelimiter,
                        'isException' => false,
                    ];
                    $currentWord = '';
                    $currentDelimiter = '';
                }
                $currentWord .= $char;
            } else {
                $currentDelimiter .= $char;
            }
        }

        if ($currentWord !== '' || $currentDelimiter !== '') {
            $tokens[] = [
                'word' => $currentWord,
                'delimiter' => $currentDelimiter,
                'isException' => false,
            ];
        }

        return $tokens;
    }

    /**
     * Mark exception words in tokens.
     * Centralized here to avoid redundant checks in each filter.
     *
     * @param  list<array{word: string, delimiter: string, isException: bool}>  $tokens
     * @return list<array{word: string, delimiter: string, isException: bool}>
     */
    private function markExceptions(array $tokens): array
    {
        $exceptions = array_flip($this->dictionary->getExceptions());

        foreach ($tokens as &$token) {
            if (empty($token['word'])) {
                continue;
            }

            // Skip already censored tokens
            if (preg_match('/^\*+$/u', $token['word'])) {
                continue;
            }

            $normalized = $this->normalizer->normalize($token['word']);

            if (empty($normalized)) {
                continue;
            }

            if (isset($exceptions[$normalized])) {
                $token['isException'] = true;
            }
        }

        return $tokens;
    }

    /**
     * Check if token should be skipped (empty, exception, or already censored).
     *
     * @param  array{word: string, delimiter: string, isException: bool}  $token
     */
    private function shouldSkipToken(array $token): bool
    {
        if (empty($token['word'])) {
            return true;
        }

        if ($token['isException']) {
            return true;
        }

        // Skip already censored tokens
        if (preg_match('/^\*+$/u', $token['word'])) {
            return true;
        }

        return false;
    }
}
