<?php

namespace ApiMedia\Profanity;

use ApiMedia\Profanity\Internal\Pcre;
use ApiMedia\Profanity\Internal\RuleEntries;
use ApiMedia\Profanity\Internal\Text;

final class RuleValidator
{
    private const int CACHE_LIMIT = 10_000;

    private const int MAX_PATTERN_LENGTH = 1000;

    /** @var array<string, ?string> */
    private static array $results = [];

    /** @param array<mixed> $entry */
    public static function validate(array $entry): ?string
    {
        $patternType = $entry['pattern_type'] ?? null;
        if (is_string($patternType)) {
            $patternType = ProfanityPatternType::tryFrom($patternType);
        }

        if (! $patternType instanceof ProfanityPatternType) {
            return 'pattern_type must be exact, wildcard or regex.';
        }

        $pattern = $entry['pattern'] ?? null;

        if (! is_string($pattern)) {
            return 'pattern must be a non-empty UTF-8 string.';
        }

        $effect = array_key_exists('effect', $entry) ? $entry['effect'] : 'block';

        if ($effect !== 'block' && $effect !== 'allow') {
            return 'effect must be block or allow.';
        }

        if (! mb_check_encoding($pattern, 'UTF-8') || trim($pattern) === '') {
            return 'pattern must be a non-empty UTF-8 string.';
        }

        if (mb_strlen($pattern, 'UTF-8') > self::MAX_PATTERN_LENGTH) {
            return 'pattern must not exceed '.self::MAX_PATTERN_LENGTH.' UTF-8 characters.';
        }

        // Only the free-form pattern can contain a separator.
        $key = $patternType->value."\0".$effect."\0".$pattern;

        if (array_key_exists($key, self::$results)) {
            return self::$results[$key];
        }

        if (count(self::$results) >= self::CACHE_LIMIT) {
            self::$results = [];
        }

        return self::$results[$key] = self::validatePattern($patternType, $effect, $pattern);
    }

    private static function validatePattern(ProfanityPatternType $patternType, string $effect, string $pattern): ?string
    {
        if ($patternType !== ProfanityPatternType::Regex) {
            $pattern = trim($pattern);
        }

        if ($patternType === ProfanityPatternType::Wildcard && ! preg_match('/\A['.Text::TOKEN_CHARACTERS.']+\z/u', $pattern)) {
            return 'A wildcard with a token separator can never match.';
        }

        if ($patternType === ProfanityPatternType::Exact && RuleEntries::isPhrase($pattern) && count(Text::phraseWords($pattern)) < 2) {
            return 'An exact phrase with fewer than two words can never match.';
        }

        if ($effect === 'allow' && (
            $patternType === ProfanityPatternType::Regex
            || ($patternType === ProfanityPatternType::Exact && (str_contains($pattern, '*') || ! preg_match('/\A['.Text::TOKEN_CHARACTERS.']+\z/u', $pattern)))
        )) {
            return 'allow requires an exact word or a wildcard within a single token.';
        }

        if ($patternType === ProfanityPatternType::Wildcard && preg_match_all('/[\p{L}\p{N}]/u', $pattern) < 2) {
            return 'A wildcard must contain at least two literal letters or digits.';
        }

        return match ($patternType) {
            ProfanityPatternType::Exact, ProfanityPatternType::Wildcard => null,
            ProfanityPatternType::Regex => self::validateFragment($pattern),
        };
    }

    private static function validateFragment(string $fragment): ?string
    {
        $raw = '/(*NO_JIT)'.$fragment.'/iu';
        $probe = strpbrk($fragment, '+*{?(') !== false;
        // Start optimizations can hide expensive failures from the pathological probes.
        $options = $probe ? '(*NO_JIT)(*NO_START_OPT)' : '(*NO_JIT)';
        $wrapped = '/'.$options.'(?:'.$fragment.')/iu';

        $error = Pcre::regexError($raw) ?? Pcre::regexError($wrapped);
        if ($error !== null) {
            return $error;
        }

        $backtrack = ini_set('pcre.backtrack_limit', '10000');
        $recursion = ini_set('pcre.recursion_limit', '100000');

        try {
            $matched = preg_match($wrapped, '');
            if (preg_last_error() !== PREG_NO_ERROR) {
                return self::regexExecutionError();
            }

            if ($matched === 1) {
                return 'A regex must not match an empty string.';
            }

            if (! $probe) {
                return null;
            }

            $subjects = ['чай', str_repeat('аБz9@!#%', 38)];
            if (strpbrk($fragment, '+*{') !== false && preg_match_all('/\\\\.(*SKIP)(*F)|[\p{L}\p{N}]/u', $fragment, $literals)) {
                $subjects[] = str_repeat($literals[0][0], 256);
                $subjects[] = str_repeat(implode('', array_slice($literals[0], 0, 2)), 128);
            }

            foreach ($subjects as $subject) {
                preg_match($wrapped, $subject);
                if (preg_last_error() !== PREG_NO_ERROR) {
                    return self::regexExecutionError();
                }
            }

            return null;
        } finally {
            ini_set('pcre.backtrack_limit', $backtrack);
            ini_set('pcre.recursion_limit', $recursion);
        }
    }

    private static function regexExecutionError(): string
    {
        $reason = preg_last_error() === PREG_BACKTRACK_LIMIT_ERROR
            ? 'The expression is too complex and may cause catastrophic backtracking. Limit repetitions, for example use .{0,N} instead of .*.'
            : preg_last_error_msg();

        return 'Regex execution failed: '.$reason;
    }
}
