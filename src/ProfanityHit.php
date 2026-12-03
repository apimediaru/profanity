<?php

declare(strict_types=1);

namespace ApiMedia\Profanity;

final readonly class ProfanityHit
{
    /** Position and length count Unicode code points in the original text. */
    public function __construct(
        public int $position,
        public int $length,
        public string $original,
        public string $normalized,
        public ProfanityStage $stage,
        public ProfanityEffect $effect,
        public bool $decisive,
        public string $dictionaryKey,
        public ProfanityRuleReference $rule,
    ) {}
}
