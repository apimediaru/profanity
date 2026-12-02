<?php

namespace ApiMedia\Profanity\Exceptions;

use InvalidArgumentException;

class InvalidProfanityRule extends InvalidArgumentException implements ProfanityException
{
    /** @param array<mixed> $entry */
    public function __construct(
        public readonly array $entry,
        public readonly string $reason,
        public readonly string $dictionaryKey,
    ) {
        parent::__construct("Invalid profanity rule in dictionary '$dictionaryKey': $reason");
    }
}
