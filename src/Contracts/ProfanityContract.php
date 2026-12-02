<?php

namespace ApiMedia\Profanity\Contracts;

interface ProfanityContract
{
    /**
     * Filter text by replacing profanity with the configured mask
     */
    public function filter(string $text): string;

    /**
     * Check if text contains profanity
     */
    public function contains(string $text): bool;
}
