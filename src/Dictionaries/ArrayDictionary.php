<?php

namespace ApiMedia\Profanity\Dictionaries;

use ApiMedia\Profanity\Contracts\ProfanityDictionaryContract;
use ApiMedia\Profanity\Internal\RuleEntries;
use InvalidArgumentException;

class ArrayDictionary implements ProfanityDictionaryContract
{
    /** @param array<string, array<string>> $entries */
    private function __construct(private readonly array $entries) {}

    /** @param array<mixed> $entries */
    public static function fromArray(array $entries): self
    {
        foreach ($entries as $kind => $values) {
            if (! isset(RuleEntries::ACCESSORS[$kind])) {
                throw new InvalidArgumentException("Unknown dictionary field '$kind'.");
            }

            if (! is_array($values)) {
                throw new InvalidArgumentException("Dictionary field '$kind' must be an array.");
            }
        }

        // Individual records are validated by the builder with the dictionary's error policy.
        /** @var array<string, array<string>> $entries */
        return new self($entries);
    }

    public static function fromFile(string $path): self
    {
        $resolved = realpath($path);

        if ($resolved === false || ! is_file($resolved) || ! is_readable($resolved)) {
            throw new InvalidArgumentException("Dictionary file '$path' is not readable.");
        }

        $entries = (static fn () => require $resolved)();

        if (! is_array($entries)) {
            throw new InvalidArgumentException("Dictionary file '$path' must return an array.");
        }

        return self::fromArray($entries);
    }

    public function getWords(): array
    {
        return $this->entries['words'] ?? [];
    }

    public function getRoots(): array
    {
        return $this->entries['roots'] ?? [];
    }

    public function getPatterns(): array
    {
        return $this->entries['patterns'] ?? [];
    }

    public function getPhrases(): array
    {
        return $this->entries['phrases'] ?? [];
    }

    public function getExceptions(): array
    {
        return $this->entries['exceptions'] ?? [];
    }
}
