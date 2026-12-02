<?php

namespace ApiMedia\Profanity\Contracts;

/**
 * Contract for profanity filters.
 *
 * Filters can operate in two modes:
 * 1. Pre-tokenization: filter() receives full text (e.g., PhraseFilter)
 * 2. Post-tokenization: check() receives individual tokens (e.g., WordFilter, PatternFilter, RootFilter)
 */
interface ProfanityFilterContract
{
    /**
     * Filter entire text.
     * Used for pre-tokenization filters like PhraseFilter.
     */
    public function filter(string $text): string;

    /**
     * Check if a token contains profanity.
     * Used for post-tokenization filters.
     *
     * @param  array{word: string, delimiter: string, isException: bool}  $token
     */
    public function check(array $token): bool;
}
