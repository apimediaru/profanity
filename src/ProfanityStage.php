<?php

declare(strict_types=1);

namespace ApiMedia\Profanity;

enum ProfanityStage: string
{
    case Word = 'word';
    case Root = 'root';
    case Pattern = 'pattern';
    case Phrase = 'phrase';
}
