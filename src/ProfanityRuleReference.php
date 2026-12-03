<?php

declare(strict_types=1);

namespace ApiMedia\Profanity;

final readonly class ProfanityRuleReference
{
    /** @param string|array<mixed> $original */
    public function __construct(
        public ProfanityPatternType $type,
        public string $pattern,
        public string|array $original,
    ) {}
}
