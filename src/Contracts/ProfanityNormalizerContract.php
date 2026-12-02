<?php

namespace ApiMedia\Profanity\Contracts;

interface ProfanityNormalizerContract
{
    /**
     * Normalize text for profanity detection.
     * Converts various obfuscation techniques to standard cyrillic text.
     */
    public function normalize(string $text): string;

    /**
     * Normalize text and return position mapping.
     * Returns [normalizedText, positionMap] where positionMap[normalizedIndex] = originalIndex.
     */
    public function normalizeWithMap(string $text): array;

    /**
     * Normalize character-level obfuscation (homoglyphs, case)
     * but keep spaces, delimiters, and repeated characters intact — preserves word boundaries and exact positions.
     * Each normalized character maps to a source range with an exclusive end.
     *
     * @return array{string, list<array{int, int}>}
     */
    public function normalizeCharsWithMap(string $text): array;

    /**
     * Normalize character-level obfuscation (homoglyphs, case) only — no collapse, no delimiter removal.
     * Used for phrase pattern building to stay consistent with normalizeCharsWithMap.
     */
    public function normalizeCharsOnly(string $text): string;
}
