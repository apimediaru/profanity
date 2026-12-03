<?php

declare(strict_types=1);

namespace ApiMedia\Profanity;

final readonly class ProfanityPcreEvent
{
    public function __construct(
        public ?ProfanityRuleReference $rule,
        public string $token,
        public ?string $dictionaryKey,
        public int $pcreCode,
        public string $reason,
        public bool $disabled = true,
    ) {}
}
