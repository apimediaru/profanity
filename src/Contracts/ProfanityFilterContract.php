<?php

namespace ApiMedia\Profanity\Contracts;

/** @internal */
interface ProfanityFilterContract
{
    public function check(string $word): bool;
}
