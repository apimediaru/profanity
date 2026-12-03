<?php

declare(strict_types=1);

namespace ApiMedia\Profanity\Contracts;

use ApiMedia\Profanity\ProfanityReport;

interface ExplainsProfanity
{
    public function explain(string $text): ProfanityReport;
}
