<?php

namespace ApiMedia\Profanity\Pipelines;

use ApiMedia\Profanity\Contracts\ProfanityDictionaryContract;
use ApiMedia\Profanity\Contracts\ProfanityNormalizerContract;
use ApiMedia\Profanity\Contracts\ProfanityPipelineContract;
use ApiMedia\Profanity\Exceptions\ProfanityBuildFailed;
use ApiMedia\Profanity\Exceptions\ProfanityMatchFailed;
use ApiMedia\Profanity\Internal\HitCollector;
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

    /** @var array<string> */
    private array $parts;

    /** @param Closure(string, string, string): void $onCompileError */
    public function __construct(
        private ProfanityNormalizerContract $normalizer,
        ProfanityDictionaryContract $dictionary,
        private string|Closure|null $mask,
        Closure $onCompileError,
    ) {
        try {
            $parts = $this->buildParts($dictionary->getPhrases());
        } catch (ProfanityMatchFailed $error) {
            throw new ProfanityBuildFailed($error->getMessage(), $error);
        }

        $this->expressions = array_keys(Pcre::alternations(
            $parts,
            static fn (array $parts): string => '/'.self::phraseExpression(implode('|', $parts)).'/iu',
            static function (string $pattern, string $reason) use (&$parts, $onCompileError): void {
                $onCompileError('phrases', $pattern, $reason);
                unset($parts[$pattern]);
            },
        ));
        $this->parts = $parts;
    }

    public function process(
        string $text,
        ?Closure $mask = null,
        ?Closure $filterUnmasked = null,
        ?HitCollector $sink = null,
        ?Closure $inspectMasked = null,
    ): string {
        $filterUnmasked ??= static fn (string $original): string => $original;
        $ranges = $this->findRanges($text, $sink);

        if ($ranges === []) {
            return $filterUnmasked($text);
        }

        $mask ??= Text::masker($this->mask);
        $chars = mb_str_split($text);
        $result = '';
        $offset = 0;

        foreach ($ranges as [$start, $end]) {
            $result .= $filterUnmasked(implode('', array_slice($chars, $offset, $start - $offset)), $offset);
            $original = implode('', array_slice($chars, $start, $end - $start));
            $result .= $mask($original);

            $offset = $end;
        }

        $result .= $filterUnmasked(implode('', array_slice($chars, $offset)), $offset);
        if ($inspectMasked !== null && $sink !== null) {
            foreach ($ranges as [$start, $end]) {
                $inspectMasked(implode('', array_slice($chars, $start, $end - $start)), $start, $sink);
            }
        }

        return $result;
    }

    /** @return list<array{int, int}> */
    private function findRanges(string $text, ?HitCollector $sink): array
    {
        if ($text === '' || ($this->expressions === [] && ($sink === null || $sink->excludedKeys('phrases') === []))) {
            return [];
        }

        [$normalizedText, $sourceRanges] = $this->normalizer->normalizeCharsWithMap($text);

        $ranges = [];
        $selected = [];
        $previousByteOffset = 0;
        $normStart = 0;

        foreach ($this->matches($normalizedText) as [$matchedString, $byteOffset]) {
            $normStart += mb_strlen(substr($normalizedText, $previousByteOffset, $byteOffset - $previousByteOffset));
            $normEnd = $normStart + mb_strlen($matchedString) - 1;
            $previousByteOffset = $byteOffset;

            [$origStart] = $sourceRanges[$normStart];
            [, $origEnd] = $sourceRanges[$normEnd];
            if ($sink !== null) {
                $selected[$byteOffset] = $matchedString;
            }
            $previous = array_key_last($ranges);

            if ($previous !== null && $origStart < $ranges[$previous][1]) {
                // Multiple normalized characters can map to the same original character.
                $ranges[$previous][1] = max($origEnd, $ranges[$previous][1]);
            } else {
                $ranges[] = [$origStart, $origEnd];
            }
        }

        if ($sink !== null) {
            $this->inspect($normalizedText, $sourceRanges, $selected, $sink);
        }

        return $ranges;
    }

    /** @return Generator<array{string, int}> */
    private function matches(string $text): Generator
    {
        if ($this->expressions === []) {
            return;
        }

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

    /**
     * @param  list<array{int, int}>  $sourceRanges
     * @param  array<int, string>  $selected
     */
    private function inspect(string $text, array $sourceRanges, array $selected, HitCollector $sink): void
    {
        $byteToChar = [];
        $byte = 0;
        foreach (mb_str_split($text, 1, 'UTF-8') as $index => $char) {
            $byteToChar[$byte] = $index;
            $byte += strlen($char);
        }
        $byteToChar[$byte] = count($sourceRanges);

        foreach ([$this->parts, $this->buildParts($sink->excludedKeys('phrases'))] as $set => $parts) {
            $excluded = $set === 1;
            foreach ($parts as $phrase => $part) {
                // Lookahead also finds phrases that start inside another match.
                if (@preg_match_all('/(?='.self::phraseExpression($part, capture: true).')/iu', $text, $matches, PREG_OFFSET_CAPTURE) === false) {
                    $sink->phrasePcre((string) $phrase, $excluded, preg_last_error(), preg_last_error_msg());

                    continue;
                }
                foreach ($matches[1] as [$matched, $offset]) {
                    [$start] = $sourceRanges[$byteToChar[$offset]];
                    [, $end] = $sourceRanges[$byteToChar[$offset + strlen($matched)] - 1];
                    $decisive = ! $excluded && ($selected[$offset] ?? null) === $matched;
                    if ($decisive) {
                        unset($selected[$offset]);
                    }
                    $sink->phrase($start, $end, (string) $phrase, $matched, $decisive, $excluded);
                }
            }
        }
        foreach ($selected as $offset => $matched) {
            [$start] = $sourceRanges[$byteToChar[$offset]];
            [, $end] = $sourceRanges[$byteToChar[$offset + strlen($matched)] - 1];
            $sink->unattributedMask($start, $end);
        }
    }

    private static function phraseExpression(string $part, bool $capture = false): string
    {
        return '(?<![\\p{L}\\p{N}])'.($capture ? '(' : '(?:').$part.')(?![\\p{L}\\p{N}])';
    }

    /**
     * @param  array<string>  $phrases
     * @return array<string>
     */
    private function buildParts(array $phrases): array
    {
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
