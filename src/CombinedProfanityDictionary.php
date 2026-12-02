<?php

namespace ApiMedia\Profanity;

use ApiMedia\Profanity\Contracts\ProfanityDictionaryContract;

class CombinedProfanityDictionary implements ProfanityDictionaryContract
{
    /** @var list<string> */
    private array $dbWords = [];

    /** @var list<string> */
    private array $dbPhrases = [];

    /** @var list<string> */
    private array $dbPatterns = [];

    public function __construct(
        iterable $rules,
        private readonly ProfanityDictionary $base = new ProfanityDictionary,
    ) {
        $this->categorizeRules($rules);
    }

    public function getWords(): array
    {
        return array_merge($this->base->getWords(), $this->dbWords);
    }

    public function getExceptions(): array
    {
        return $this->base->getExceptions();
    }

    public function getPatterns(): array
    {
        return array_merge($this->base->getPatterns(), $this->dbPatterns);
    }

    public function getRoots(): array
    {
        return $this->base->getRoots();
    }

    public function getPhrases(): array
    {
        return array_merge($this->base->getPhrases(), $this->dbPhrases);
    }

    private function categorizeRules(iterable $rules): void
    {
        foreach ($rules as $rule) {
            $type = ProfanityPatternType::from($rule['pattern_type']);
            $pattern = $rule['pattern'];

            match ($type) {
                ProfanityPatternType::Exact => $this->categorizeExact($pattern),
                ProfanityPatternType::Wildcard => $this->dbPatterns[] = $this->wildcardToRegex($pattern),
                ProfanityPatternType::Regex => $this->dbPatterns[] = $pattern,
            };
        }
    }

    private function categorizeExact(string $pattern): void
    {
        if (preg_match('/[\s\-]/', $pattern)) {
            $this->dbPhrases[] = $pattern;
        } else {
            $this->dbWords[] = mb_strtolower($pattern);
        }
    }

    private function wildcardToRegex(string $pattern): string
    {
        return str_replace('\*', '.*', preg_quote($pattern, '/'));
    }
}
