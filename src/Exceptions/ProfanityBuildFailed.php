<?php

namespace ApiMedia\Profanity\Exceptions;

use RuntimeException;
use Throwable;

final class ProfanityBuildFailed extends RuntimeException implements ProfanityException
{
    public function __construct(public readonly string $reason, ?Throwable $previous = null)
    {
        parent::__construct('Building profanity filter: '.$reason, previous: $previous);
    }
}
