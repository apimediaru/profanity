<?php

namespace ApiMedia\Profanity\Contracts;

interface ProfanityDictionaryContract
{
    /**
     * @return array<string>
     */
    public function getWords(): array;

    /**
     * @return array<string>
     */
    public function getExceptions(): array;

    /**
     * @return array<string>
     */
    public function getPatterns(): array;

    /**
     * @return array<string>
     */
    public function getRoots(): array;

    /**
     * @return array<string>
     */
    public function getPhrases(): array;
}
