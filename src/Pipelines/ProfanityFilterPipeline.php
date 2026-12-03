<?php

namespace ApiMedia\Profanity\Pipelines;

use ApiMedia\Profanity\Contracts\ProfanityDictionaryContract;
use ApiMedia\Profanity\Contracts\ProfanityNormalizerContract;
use ApiMedia\Profanity\Contracts\ProfanityPipelineContract;
use ApiMedia\Profanity\Filters\ProfanityPatternFilter;
use ApiMedia\Profanity\Filters\ProfanityRootFilter;
use ApiMedia\Profanity\Filters\ProfanityWordFilter;
use ApiMedia\Profanity\Internal\HitCollector;
use ApiMedia\Profanity\Internal\Pcre;
use ApiMedia\Profanity\Internal\Text;
use ApiMedia\Profanity\Internal\Wildcard;
use Closure;

/**
 * Pipeline for filtering profanity at the word/token level.
 *
 * This pipeline tokenizes the text, skips allowed tokens,
 * then runs tokens through a sequence of filters: Word → Pattern → Root.
 *
 * The order encodes a performance/precision tradeoff:
 * - ProfanityWordFilter: Exact dictionary matches (cheapest, most precise)
 * - ProfanityPatternFilter: Obfuscation patterns like "х*й" (moderate cost)
 * - ProfanityRootFilter: Substring matching (most expensive, most permissive)
 *
 * @internal
 */
final class ProfanityFilterPipeline implements ProfanityPipelineContract
{
    /** @var array<string, true> */
    private array $exactExceptions = [];

    /** @var array<Wildcard> */
    private array $wildcardExceptions = [];

    public function __construct(
        private ProfanityNormalizerContract $normalizer,
        ProfanityDictionaryContract $dictionary,
        private ProfanityWordFilter $words,
        private ProfanityPatternFilter $patterns,
        private ProfanityRootFilter $roots,
        private int $maxPatternTokenLength,
        private string|Closure|null $mask = null,
    ) {
        foreach ($dictionary->getExceptions() as $exception) {
            $exception = trim($exception);

            if (str_contains($exception, '*')) {
                $this->wildcardExceptions[$exception] = new Wildcard($exception, anchored: true);
            } else {
                $normalized = Text::normalizeException($this->normalizer, $exception);

                if ($normalized !== '') {
                    $this->exactExceptions[$normalized] = true;
                }
            }
        }
    }

    public function process(string $text, ?Closure $mask = null, ?HitCollector $sink = null, int $position = 0): string
    {
        $tokens = self::tokens($text);
        if ($tokens === []) {
            return $text;
        }

        $mask ??= Text::masker($this->mask);
        $previousOffset = 0;
        $result = substr($text, 0, $tokens[0][1]);

        foreach ($tokens as $index => [$word, $offset]) {
            $end = $offset + strlen($word);
            $nextStart = $tokens[$index + 1][1] ?? strlen($text);
            $delimiter = substr($text, $end, $nextStart - $end);

            // Preserve asterisk-only tokens already present in the input.
            if (strspn($word, '*') !== strlen($word)) {
                $sink?->startToken();
                $exceptionWord = $this->exactExceptions === [] ? null : trim($word, Text::TOKEN_SYMBOLS);
                $exceptionKey = $exceptionWord === null ? null : $this->normalizer->normalize($exceptionWord);
                $blocked = ! $this->isAllowed($word, $exceptionKey, $sink) && (
                    $this->words->check($word, $sink, $exceptionWord === $word ? $exceptionKey : null)
                    || $this->patterns->check($word, $sink)
                    || $this->roots->check($word, $sink)
                );

                if ($sink !== null) {
                    $position += mb_strlen(substr($text, $previousOffset, $offset - $previousOffset), 'UTF-8');
                    $previousOffset = $offset;
                    $this->inspect($word, $sink, $position, maskedByPhrase: false, blocked: $blocked);
                }
                if ($blocked) {
                    $word = $mask($word);
                }
            }

            $result .= $word.$delimiter;
        }

        return $result;
    }

    public function inspectMasked(string $text, int $position, HitCollector $sink): void
    {
        $previousOffset = 0;
        foreach (self::tokens($text) as [$word, $offset]) {
            $position += mb_strlen(substr($text, $previousOffset, $offset - $previousOffset), 'UTF-8');
            $previousOffset = $offset;
            if (strspn($word, '*') !== strlen($word)) {
                $sink->startToken();
                $this->inspect($word, $sink, $position, maskedByPhrase: true, blocked: false);
            }
        }
    }

    /** @return list<array{string, int}> */
    private static function tokens(string $text): array
    {
        if ($text === '' || ! Pcre::checked(
            preg_match_all('/['.Text::TOKEN_CHARACTERS.']+/u', $text, $matches, PREG_OFFSET_CAPTURE),
            'Tokenizing text',
        )) {
            return [];
        }

        return $matches[0];
    }

    private function inspect(string $word, HitCollector $sink, int $position, bool $maskedByPhrase, bool $blocked): void
    {
        $exceptionKey = Text::normalizeException($this->normalizer, $word);
        $this->isAllowed($word, $exceptionKey, $sink, $sink->tokenRule(...));
        $sink->tokenRule('exceptions', $exceptionKey, $exceptionKey, excluded: true);

        if (mb_strlen($word, 'UTF-8') <= $this->maxPatternTokenLength) {
            $folded = Wildcard::fold($word);
            foreach ($sink->excludedKeys('wildcardExceptions') as $pattern) {
                if (new Wildcard($pattern, anchored: true)->matches($folded)) {
                    $sink->tokenRule('wildcardExceptions', $pattern, $folded, excluded: true);
                }
            }
        }

        $this->words->inspect($word, $sink);
        $this->patterns->inspect($word, $sink);
        $this->roots->inspect($word, $sink);
        $sink->finishToken($position, $position + mb_strlen($word, 'UTF-8'), $maskedByPhrase, $blocked);
    }

    private function isAllowed(string $word, ?string $exceptionKey, ?HitCollector $sink, ?Closure $record = null): bool
    {
        if ($exceptionKey !== null && isset($this->exactExceptions[$exceptionKey])) {
            if ($record === null) {
                $sink?->decide('exceptions', $exceptionKey, $exceptionKey);

                return true;
            }
            $record('exceptions', $exceptionKey, $exceptionKey);
        }

        if ($this->wildcardExceptions === [] || mb_strlen($word, 'UTF-8') > $this->maxPatternTokenLength) {
            return false;
        }

        $folded = Wildcard::fold($word);

        foreach ($this->wildcardExceptions as $pattern => $wildcard) {
            if ($wildcard->matches($folded)) {
                if ($record === null) {
                    $sink?->decide('wildcardExceptions', (string) $pattern, $folded);

                    return true;
                }
                $record('wildcardExceptions', (string) $pattern, $folded);
            }
        }

        return false;
    }
}
