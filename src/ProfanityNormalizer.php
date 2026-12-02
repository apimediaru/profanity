<?php

namespace ApiMedia\Profanity;

use ApiMedia\Profanity\Contracts\ProfanityNormalizerContract;

class ProfanityNormalizer implements ProfanityNormalizerContract
{
    private static array $charMap = [
        'а' => ['a', '@', '4', 'α'],
        'б' => ['6', 'b', 'ß', 'ϐ'],
        'в' => ['v', 'w', 'β'],
        'г' => ['g', 'Γ', 'ɾ', 'ғ', 'ɢ'],
        'д' => ['d', 'ɖ', 'đ', '∂', 'δ'],
        'е' => ['e', '3', '€', 'ε', 'ɛ', 'є', 'ё', 'ë', 'ê'],
        'ж' => ['j', 'җ', 'ĵ'],
        'з' => ['z', 'ʒ', 'ȝ', 'ƹ'],
        'и' => ['i', '1', '|', 'ɩ', 'ɨ', 'η'],
        'к' => ['k', 'c', 'κ', 'ĸ'],
        'л' => ['l', 'ʟ', 'λ', '£'],
        'м' => ['m', 'ɱ', 'ϻ'],
        'н' => ['n', 'ɳ', 'ң', 'ɲ'],
        'о' => ['o', '0', 'ο', 'σ', 'ø', 'ö', 'ô'],
        'п' => ['n', 'π', '∏'],
        'р' => ['r', 'p', 'ρ', 'ϱ', 'ʀ'],
        'с' => ['c', 's', 'ς', 'ç', 'ć', 'č', '¢'],
        'т' => ['t', '7', 'τ', '†'],
        'у' => ['y', 'u', 'γ', 'ʏ', 'ý', 'ÿ'],
        'ф' => ['f', 'φ', 'ϕ'],
        'х' => ['x', 'h', 'χ', 'ӽ'],
        'ц' => ['ts', 'u', 'ҵ'],
        'ч' => ['4', 'ch', 'ҷ'],
        'ш' => ['w', 'sh', 'ω', 'ʃ'],
        'щ' => ['sch', 'шч'],
        'ъ' => ['b', 'ъ̆'],
        'ы' => ['ы̆'],
        'ь' => ['b', 'ь̆'],
        'ю' => ['ju', 'yu'],
        'я' => ['ya', 'ja', 'q'],
        'й' => ['j', 'y', 'u', 'ĭ', 'ј'],
    ];

    private static ?array $flatMap = null;

    private static ?array $multiReplacements = null;

    private static ?string $multiPattern = null;

    public function __construct()
    {
        if (self::$flatMap === null) {
            $this->buildMaps();
        }
    }

    private function buildMaps(): void
    {
        $multiEntries = [];

        foreach (self::$charMap as $letter => $variants) {
            foreach ($variants as $variant) {
                $variantLower = mb_strtolower($variant);

                if (mb_strlen($variant) > 1) {
                    $multiEntries[] = [
                        'original' => $variantLower,
                        'quoted' => preg_quote($variantLower, '/'),
                        'letter' => $letter,
                    ];
                } elseif (! isset(self::$flatMap[$variantLower])) {
                    self::$flatMap[$variantLower] = $letter;
                }
            }
        }

        if (! empty($multiEntries)) {
            usort($multiEntries, fn ($a, $b) => mb_strlen($b['original']) <=> mb_strlen($a['original']));
            self::$multiReplacements = array_column($multiEntries, 'letter', 'original');
            self::$multiPattern = '/('.implode('|', array_column($multiEntries, 'quoted')).')/u';
        }
    }

    public function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        $text = $this->replaceMultiCharPatterns($text);
        $text = $this->replaceSingleChars($text);
        $text = $this->removeInternalDelimiters($text);
        $text = $this->collapseRepeats($text);

        return $text;
    }

    public function normalizeWithMap(string $text): array
    {
        [$normalized, $ranges] = $this->normalizeCharsWithMap($text);
        $chars = mb_str_split($normalized);
        $positionMap = array_column($ranges, 0);
        [$chars, $positionMap] = $this->removeInternalDelimitersWithMap($chars, $positionMap);
        [$chars, $positionMap] = $this->collapseRepeatsWithMap($chars, $positionMap);

        return [implode('', $chars), $positionMap];
    }

    public function normalizeCharsWithMap(string $text): array
    {
        $lowercase = mb_strtolower($text);
        $sourcePositions = [];

        // Full Unicode lowercasing can expand a single source character (e.g. İ).
        if (mb_strlen($lowercase) !== mb_strlen($text)) {
            foreach (mb_str_split($text) as $index => $char) {
                $length = mb_strlen(mb_strtolower($char));

                for ($i = 0; $i < $length; $i++) {
                    $sourcePositions[] = $index;
                }
            }
        }

        $parts = self::$multiPattern === null
            ? [$lowercase]
            : preg_split(self::$multiPattern, $lowercase, -1, PREG_SPLIT_DELIM_CAPTURE);
        $normalized = '';
        $ranges = [];
        $offset = 0;

        foreach ($parts as $index => $part) {
            if ($index % 2 === 1) {
                $last = $offset + mb_strlen($part) - 1;
                $replacement = self::$multiReplacements[$part];
                $normalized .= self::$flatMap[$replacement] ?? $replacement;
                $ranges[] = [$sourcePositions[$offset] ?? $offset, ($sourcePositions[$last] ?? $last) + 1];
                $offset = $last + 1;

                continue;
            }

            foreach (mb_str_split($part) as $char) {
                $source = $sourcePositions[$offset] ?? $offset;
                $normalized .= self::$flatMap[$char] ?? $char;
                $ranges[] = [$source, $source + 1];
                $offset++;
            }
        }

        return [$normalized, $ranges];
    }

    public function normalizeCharsOnly(string $text): string
    {
        $text = mb_strtolower($text);
        $text = $this->replaceMultiCharPatterns($text);

        return $this->replaceSingleChars($text);
    }

    private function replaceSingleChars(string $text): string
    {
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);

        return implode('', array_map(
            fn ($char) => self::$flatMap[$char] ?? $char,
            $chars
        ));
    }

    private function replaceMultiCharPatterns(string $text): string
    {
        if (empty(self::$multiPattern)) {
            return $text;
        }

        return preg_replace_callback(
            self::$multiPattern,
            fn ($matches) => self::$multiReplacements[$matches[1]] ?? $matches[0],
            $text
        );
    }

    private function removeInternalDelimiters(string $text): string
    {
        return preg_replace('/[\s\.\-_,]+/', '', $text);
    }

    private function removeInternalDelimitersWithMap(array $chars, array $positionMap): array
    {
        $result = [];
        $newMap = [];

        foreach ($chars as $i => $char) {
            if (! preg_match('/[\s.\-_,]/u', $char)) {
                $result[] = $char;
                $newMap[] = $positionMap[$i];
            }
        }

        return [$result, $newMap];
    }

    private function collapseRepeats(string $text): string
    {
        return preg_replace('/(.)\1+/u', '$1', $text);
    }

    private function collapseRepeatsWithMap(array $chars, array $positionMap): array
    {
        $result = [];
        $newMap = [];
        $prevChar = null;

        foreach ($chars as $i => $char) {
            if ($char !== $prevChar) {
                $result[] = $char;
                $newMap[] = $positionMap[$i];
                $prevChar = $char;
            }
        }

        return [$result, $newMap];
    }
}
