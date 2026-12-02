<?php

namespace ApiMedia\Profanity\Contracts;

/** @internal */
interface ProfanityNormalizerContract
{
    /**
     * Normalize text for profanity detection.
     * Converts various obfuscation techniques to standard cyrillic text.
     */
    public function normalize(string $text): string;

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
