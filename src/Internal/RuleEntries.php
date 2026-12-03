<?php

declare(strict_types=1);

namespace ApiMedia\Profanity\Internal;

use ApiMedia\Profanity\ProfanityPatternType;
use ApiMedia\Profanity\ProfanityRuleReference;

/** @internal */
final class RuleEntries
{
    public const array ACCESSORS = [
        'words' => 'getWords',
        'roots' => 'getRoots',
        'patterns' => 'getPatterns',
        'phrases' => 'getPhrases',
        'exceptions' => 'getExceptions',
    ];

    /**
     * @return array{pattern_type: string, pattern: mixed, effect: string}
     */
    public static function allowEntry(mixed $pattern): array
    {
        return [
            'pattern_type' => is_string($pattern) && str_contains($pattern, '*') ? 'wildcard' : 'exact',
            'pattern' => $pattern,
            'effect' => 'allow',
        ];
    }

    /** @return array<string, mixed> */
    public static function fromDictionary(string $kind, mixed $pattern): array
    {
        $entry = $kind === 'exceptions'
            ? self::allowEntry($pattern)
            : ['pattern_type' => $kind === 'patterns' ? 'regex' : 'exact', 'pattern' => $pattern];
        $entry['kind'] = $kind;

        return $entry;
    }

    /**
     * @param  array<mixed>  $rule  A validated rule
     * @return array{string, string, ProfanityPatternType} Kind, dictionary value and pattern type.
     */
    public static function dictionaryEntry(array $rule): array
    {
        $type = $rule['pattern_type'];
        if (! $type instanceof ProfanityPatternType) {
            $type = ProfanityPatternType::from($type);
        }
        $pattern = $type === ProfanityPatternType::Regex ? $rule['pattern'] : trim($rule['pattern']);

        if (($rule['effect'] ?? 'block') === 'allow') {
            return ['exceptions', $pattern, $type];
        }

        [$kind, $value] = match ($type) {
            ProfanityPatternType::Exact => self::isPhrase($pattern)
                ? ['phrases', $pattern]
                : ['words', mb_strtolower($pattern)],
            ProfanityPatternType::Wildcard, ProfanityPatternType::Regex => ['patterns', $pattern],
        };

        return [$kind, $value, $type];
    }

    /** @param string|array<mixed> $original */
    public static function describe(string $kind, string|array $original): ProfanityRuleReference
    {
        $entry = match (true) {
            is_array($original) => $original,
            $kind === 'wildcards', $kind === 'wildcardExceptions' => ['pattern_type' => 'wildcard', 'pattern' => $original],
            default => self::fromDictionary($kind, $original),
        };
        $type = $entry['pattern_type'];

        return new ProfanityRuleReference(
            $type instanceof ProfanityPatternType ? $type : ProfanityPatternType::from($type),
            $entry['pattern'],
            $original,
        );
    }

    public static function dictionaryShapeError(string $kind, string $pattern): ?string
    {
        if (! mb_check_encoding($pattern, 'UTF-8')) {
            return null;
        }

        if ($kind === 'words' && self::isPhrase($pattern)) {
            return 'A dictionary word must not contain spaces or hyphens.';
        }

        if ($kind === 'phrases' && count(Text::phraseWords($pattern)) < 2) {
            return 'A dictionary phrase with fewer than two words can never match.';
        }

        return null;
    }

    public static function isPhrase(string $pattern): bool
    {
        return preg_match('/[\s\-]/u', $pattern) === 1;
    }
}
