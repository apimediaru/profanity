<?php

declare(strict_types=1);

namespace ApiMedia\Profanity\Internal;

use ApiMedia\Profanity\Exceptions\ProfanityBuildFailed;

/** @internal */
final class Text
{
    public const string TOKEN_SYMBOLS = '@#%!*$';

    public const string TOKEN_CHARACTERS = '\p{L}\p{N}'.self::TOKEN_SYMBOLS;

    public static function asteriskMask(string $original): string
    {
        return str_repeat('*', mb_strlen($original, 'UTF-8'));
    }

    /** @return list<string> */
    public static function phraseWords(string $phrase): array
    {
        $words = preg_split('/[\s\-_.]+/u', $phrase, -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false) {
            throw new ProfanityBuildFailed('Splitting a dictionary phrase: '.preg_last_error_msg());
        }

        return $words;
    }
}
