<?php

declare(strict_types=1);

namespace ApiMedia\Profanity;

final readonly class ProfanityReport
{
    /**
     * @param  list<ProfanityHit>  $hits
     * @param  list<ProfanityStage>  $stages
     * @param  array<string, int>  $dictionarySizes
     * @param  list<ProfanityPcreEvent>  $pcreEvents
     */
    public function __construct(
        public string $original,
        public string $masked,
        public array $hits,
        public array $stages,
        public array $dictionarySizes,
        public array $pcreEvents,
    ) {}
}
