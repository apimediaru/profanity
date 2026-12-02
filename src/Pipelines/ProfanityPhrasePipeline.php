<?php

namespace ApiMedia\Profanity\Pipelines;

use ApiMedia\Profanity\Contracts\ProfanityDictionaryContract;
use ApiMedia\Profanity\Contracts\ProfanityNormalizerContract;
use ApiMedia\Profanity\Contracts\ProfanityPipelineContract;
use ApiMedia\Profanity\Exceptions\ProfanityBuildFailed;
use ApiMedia\Profanity\Exceptions\ProfanityMatchFailed;
use ApiMedia\Profanity\Internal\Pcre;
use ApiMedia\Profanity\Internal\Text;
use Closure;
use Generator;

/**
 * Pipeline for detecting and filtering multi-word profanity phrases.
 *
 * Operates on raw text before tokenization, detecting phrases like
 * "бляха-муха" or "ёб твою мать" that span multiple words.
 *
 * @internal
 */
final class ProfanityPhrasePipeline implements ProfanityPipelineContract
{
    /** @var list<string> */
    private array $expressions;

    /** @param Closure(string, string, string): void $onCompileError */
    public function __construct(
        private ProfanityNormalizerContract $normalizer,
        private ProfanityDictionaryContract $dictionary,
        private ?Closure $mask,
        Closure $onCompileError,
    ) {
        try {
            $parts = $this->buildParts();
        } catch (ProfanityMatchFailed $error) {
            throw new ProfanityBuildFailed($error->getMessage(), $error);
        }

        $this->expressions = array_keys(Pcre::alternations(
            $parts,
            static fn (array $parts): string => '/(?<![\p{L}\p{N}])(?:'.implode('|', $parts).')(?![\p{L}\p{N}])/iu',
            static fn (string $pattern, string $reason) => $onCompileError('phrases', $pattern, $reason),
        ));
    }

    public function process(string $text, ?Closure $mask = null, ?Closure $filterUnmasked = null): string
    {
        $filterUnmasked ??= static fn (string $original): string => $original;
        $ranges = $this->findRanges($text);

        if ($ranges === []) {
            return $filterUnmasked($text);
        }

        $mask ??= $this->mask ?? Text::asteriskMask(...);
        $chars = mb_str_split($text);
        $result = '';
        $offset = 0;

        foreach ($ranges as [$start, $end]) {
            $result .= $filterUnmasked(implode('', array_slice($chars, $offset, $start - $offset)));
            $result .= $mask(implode('', array_slice($chars, $start, $end - $start)));
            $offset = $end;
        }

        return $result.$filterUnmasked(implode('', array_slice($chars, $offset)));
    }

    /** @return list<array{int, int}> */
    private function findRanges(string $text): array
    {
        if ($text === '' || $this->expressions === []) {
            return [];
        }

        [$normalizedText, $sourceRanges] = $this->normalizer->normalizeCharsWithMap($text);

        $ranges = [];
        $previousByteOffset = 0;
        $normStart = 0;

        foreach ($this->matches($normalizedText) as [$matchedString, $byteOffset]) {
            $normStart += mb_strlen(substr($normalizedText, $previousByteOffset, $byteOffset - $previousByteOffset));
            $normEnd = $normStart + mb_strlen($matchedString) - 1;
            $previousByteOffset = $byteOffset;

            [$origStart] = $sourceRanges[$normStart];
            [, $origEnd] = $sourceRanges[$normEnd];
            $previous = array_key_last($ranges);

            if ($previous !== null && $origStart < $ranges[$previous][1]) {
                // Multiple normalized characters can map to the same original character.
                $ranges[$previous][1] = max($origEnd, $ranges[$previous][1]);
            } else {
                $ranges[] = [$origStart, $origEnd];
            }
        }

        return $ranges;
    }

    /** @return Generator<array{string, int}> */
    private function matches(string $text): Generator
    {
        if (count($this->expressions) === 1) {
            Pcre::checked(
                @preg_match_all($this->expressions[0], $text, $matches, PREG_OFFSET_CAPTURE),
                'Matching phrases',
            );

            yield from $matches[0];

            return;
        }

        $offset = 0;
        $pending = [];
        while (true) {
            $first = null;
            foreach ($this->expressions as $index => $expression) {
                if (! array_key_exists($index, $pending) || ($pending[$index] !== null && $pending[$index][1] < $offset)) {
                    $matched = Pcre::checked(
                        @preg_match($expression, $text, $match, PREG_OFFSET_CAPTURE, $offset),
                        'Matching phrases',
                    );
                    $pending[$index] = $matched ? $match[0] : null;
                }

                $candidate = $pending[$index];
                // At the same offset, the earlier expression has the earlier alternative.
                if ($candidate !== null && ($first === null || $candidate[1] < $first[1])) {
                    $first = $candidate;
                }
            }

            if ($first === null) {
                return;
            }

            yield $first;
            $offset = $first[1] + strlen($first[0]);
        }
    }

    /** @return array<string> */
    private function buildParts(): array
    {
        $phrases = $this->dictionary->getPhrases();

        $lengths = array_map(static fn (string $phrase): int => mb_strlen($phrase, 'UTF-8'), $phrases);
        arsort($lengths, SORT_NUMERIC);

        $parts = [];

        foreach (array_keys($lengths) as $index) {
            $words = Text::phraseWords($phrases[$index]);

            if (count($words) < 2) {
                continue;
            }

            $normalizedWords = array_map(
                fn (string $word) => preg_quote($this->normalizer->normalizeCharsOnly($word), '/'),
                $words
            );

            $parts[$phrases[$index]] = implode('[\s.\-_,]*', $normalizedWords);
        }

        return $parts;
    }
}
