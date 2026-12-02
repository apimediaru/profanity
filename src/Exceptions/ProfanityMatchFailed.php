<?php

declare(strict_types=1);

namespace ApiMedia\Profanity\Exceptions;

use RuntimeException;

class ProfanityMatchFailed extends RuntimeException implements ProfanityException
{
    /** @param array<mixed>|string|null $rule */
    public function __construct(
        public readonly string $operation,
        public readonly string $reason,
        public readonly int $pcreCode,
        public readonly array|string|null $rule = null,
        public readonly ?string $dictionaryKey = null,
        public readonly ?string $token = null,
    ) {
        parent::__construct($operation.': '.$reason, $pcreCode);
    }
}
