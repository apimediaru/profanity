<?php

namespace ApiMedia\Profanity\Pipelines;

use ApiMedia\Profanity\Contracts\ProfanityDictionaryContract;
use ApiMedia\Profanity\Contracts\ProfanityNormalizerContract;
use ApiMedia\Profanity\Contracts\ProfanityPipelineContract;

/**
 * Pipeline for detecting and filtering multi-word profanity phrases.
 *
 * Operates on raw text before tokenization, detecting phrases like
 * "бляха-муха" or "ёб твою мать" that span multiple words.
 *
 * All phrase patterns are compiled into a single alternation regex
 * at construction time, so process() makes exactly one preg_match_all
 * call regardless of phrase count.
 */
class ProfanityPhrasePipeline implements ProfanityPipelineContract
{
    private ?string $combinedPattern = null;

    public function __construct(
        private ProfanityNormalizerContract $normalizer,
        private ProfanityDictionaryContract $dictionary
    ) {
        $this->buildCombinedPattern();
    }

    public function process(string $text): string
    {
        if (empty($text) || $this->combinedPattern === null) {
            return $text;
        }

        [$normalizedText, $sourceRanges] = $this->normalizer->normalizeCharsWithMap($text);
        $originalLength = mb_strlen($text);
        $mask = array_fill(0, $originalLength, false);

        if (! preg_match_all($this->combinedPattern, $normalizedText, $matches, PREG_OFFSET_CAPTURE)) {
            return $text;
        }

        foreach ($matches[0] as [$matchedString, $byteOffset]) {
            $normStart = mb_strlen(substr($normalizedText, 0, $byteOffset));
            $normEnd = $normStart + mb_strlen($matchedString) - 1;

            [$origStart] = $sourceRanges[$normStart];
            [, $origEnd] = $sourceRanges[$normEnd];

            for ($i = $origStart; $i < $origEnd; $i++) {
                $mask[$i] = true;
            }
        }

        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        $result = '';

        foreach ($chars as $i => $char) {
            $result .= ($mask[$i] ?? false) ? '*' : $char;
        }

        return $result;
    }

    private function buildCombinedPattern(): void
    {
        $phrases = $this->dictionary->getPhrases();

        if (empty($phrases)) {
            return;
        }

        usort($phrases, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        $parts = [];

        foreach ($phrases as $phrase) {
            $words = preg_split('/[\s\-_.]+/', $phrase, -1, PREG_SPLIT_NO_EMPTY);

            if (count($words) < 2) {
                continue;
            }

            $normalizedWords = array_map(
                fn (string $word) => preg_quote($this->normalizer->normalizeCharsOnly($word), '/'),
                $words
            );

            $parts[] = implode('[\s.\-_,]*', $normalizedWords);
        }

        if (! empty($parts)) {
            $this->combinedPattern = '/(?<![\p{L}\p{N}])('.implode('|', $parts).')(?![\p{L}\p{N}])/iu';
        }
    }
}
