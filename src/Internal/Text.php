<?php

declare(strict_types=1);

namespace ApiMedia\Profanity\Internal;

use ApiMedia\Profanity\Contracts\ProfanityNormalizerContract;
use ApiMedia\Profanity\Exceptions\ProfanityBuildFailed;
use Closure;

/** @internal */
final class Text
{
    public const string TOKEN_SYMBOLS = '@#%!*$';

    public const string TOKEN_CHARACTERS = '\p{L}\p{N}'.self::TOKEN_SYMBOLS;

    public static function normalizeException(ProfanityNormalizerContract $normalizer, string $text): string
    {
        return $normalizer->normalize(trim($text, self::TOKEN_SYMBOLS));
    }

    public static function asteriskMask(string $original): string
    {
        return str_repeat('*', mb_strlen($original, 'UTF-8'));
    }

    public static function masker(string|Closure|null $mask): Closure
    {
        return is_string($mask)
            ? static fn (string $original): string => str_repeat($mask, mb_strlen($original, 'UTF-8'))
            : ($mask ?? self::asteriskMask(...));
    }

    /** @return list<string> */
    public static function malformedUtf8Units(string $text): array
    {
        // A malformed sequence consumes the longest prefix that could start a valid code point.
        $pattern = <<<'PCRE'
            /
                [\xC2-\xDF][\x80-\xBF]?
              | \xE0(?:[\xA0-\xBF][\x80-\xBF]?)?
              | \xED(?:[\x80-\x9F][\x80-\xBF]?)?
              | [\xE1-\xEC\xEE-\xEF][\x80-\xBF]{0,2}
              | \xF0(?:[\x90-\xBF][\x80-\xBF]{0,2})?
              | \xF4(?:[\x80-\x8F][\x80-\xBF]{0,2})?
              | [\xF1-\xF3][\x80-\xBF]{0,3}
              | .
            /xs
            PCRE;
        Pcre::checked(preg_match_all($pattern, $text, $units), 'Mapping malformed UTF-8');

        return $units[0];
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
