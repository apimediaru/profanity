<?php

namespace ApiMedia\Profanity;

enum ProfanityPatternType: string
{
    case Exact = 'exact';
    case Wildcard = 'wildcard';
    case Regex = 'regex';
}
