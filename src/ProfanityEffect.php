<?php

declare(strict_types=1);

namespace ApiMedia\Profanity;

enum ProfanityEffect: string
{
    case Block = 'block';
    case Allow = 'allow';
}
