<?php

namespace ApiMedia\Profanity\Contracts;

use ApiMedia\Profanity\Internal\HitCollector;

/** @internal */
interface ProfanityFilterContract
{
    public function check(string $word, ?HitCollector $sink = null): bool;
}
