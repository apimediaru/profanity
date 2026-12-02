<?php

namespace ApiMedia\Profanity\Pipelines;

use ApiMedia\Profanity\Contracts\ProfanityDictionaryContract;
use ApiMedia\Profanity\Contracts\ProfanityFilterContract;
use ApiMedia\Profanity\Contracts\ProfanityNormalizerContract;
use ApiMedia\Profanity\Contracts\ProfanityPipelineContract;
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

    /** @var list<Wildcard> */
    private array $wildcardExceptions = [];

    /** @param list<ProfanityFilterContract> $filters */
    public function __construct(
        private ProfanityNormalizerContract $normalizer,
        ProfanityDictionaryContract $dictionary,
        private array $filters,
        private int $maxPatternTokenLength,
        private ?Closure $mask = null,
    ) {
        foreach ($dictionary->getExceptions() as $exception) {
            $exception = trim($exception);

            if (str_contains($exception, '*')) {
                $this->wildcardExceptions[] = new Wildcard($exception, anchored: true);
            } else {
                $normalized = $this->normalizeExactException($exception);

                if ($normalized !== '') {
                    $this->exactExceptions[$normalized] = true;
                }
            }
        }
    }

    public function process(string $text, ?Closure $mask = null): string
    {
        if ($text === '' || ! Pcre::checked(
            preg_match_all('/['.Text::TOKEN_CHARACTERS.']+/u', $text, $matches, PREG_OFFSET_CAPTURE),
            'Tokenizing text',
        )) {
            return $text;
        }

        $mask ??= $this->mask ?? Text::asteriskMask(...);
        $tokens = $matches[0];
        $result = substr($text, 0, $tokens[0][1]);

        foreach ($tokens as $index => [$word, $offset]) {
            $end = $offset + strlen($word);
            $nextStart = $tokens[$index + 1][1] ?? strlen($text);
            $delimiter = substr($text, $end, $nextStart - $end);

            // Preserve asterisk-only tokens already present in the input.
            if (strspn($word, '*') !== strlen($word) && ! $this->isAllowed($word)) {
                foreach ($this->filters as $filter) {
                    if ($filter->check($word)) {
                        $word = $mask($word);

                        break;
                    }
                }
            }

            $result .= $word.$delimiter;
        }

        return $result;
    }

    private function isAllowed(string $word): bool
    {
        if ($this->exactExceptions !== [] && isset($this->exactExceptions[$this->normalizeExactException($word)])) {
            return true;
        }

        if ($this->wildcardExceptions === [] || mb_strlen($word, 'UTF-8') > $this->maxPatternTokenLength) {
            return false;
        }

        $folded = Wildcard::fold($word);

        foreach ($this->wildcardExceptions as $wildcard) {
            if ($wildcard->matches($folded)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeExactException(string $word): string
    {
        return $this->normalizer->normalize(trim($word, Text::TOKEN_SYMBOLS));
    }
}
