<?php

namespace ApiMedia\Profanity;

use ApiMedia\Profanity\Contracts\ProfanityNormalizerContract;
use ApiMedia\Profanity\Internal\Pcre;
use InvalidArgumentException;

final class ProfanityNormalizer implements ProfanityNormalizerContract
{
    private const array CHAR_MAP = [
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

    /** @var array{array<string, string>, array<string, string>}|null */
    private static ?array $defaultMaps = null;

    /** @var array<string, string> */
    private readonly array $flatMap;

    /** @var array<string, string> */
    private readonly array $multiReplacements;

    private readonly ?string $multiPattern;

    /** @param array<string|int, list<string>> $extraCharMap */
    public function __construct(array $extraCharMap = [], bool $replaceBuiltInMap = false)
    {
        [$single, $multi] = $replaceBuiltInMap ? [[], []] : (self::$defaultMaps ??= self::buildMaps(self::CHAR_MAP));
        [$extraSingle, $extraMulti] = self::buildMaps($extraCharMap);

        $this->flatMap = $extraSingle + $single;
        $multi = $extraMulti + $multi;
        uksort($multi, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $this->multiReplacements = $multi;

        $parts = array_map(static fn (string $alias): string => preg_quote($alias, '/'), array_keys($multi));
        $this->multiPattern = $parts === [] ? null : '/('.implode('|', $parts).')/u';

        if ($extraMulti !== [] && $this->multiPattern !== null && ($error = Pcre::regexError($this->multiPattern)) !== null) {
            throw new InvalidArgumentException('Cannot compile normalizer aliases: '.$error);
        }
    }

    /**
     * @param  array<mixed>  $charMap
     * @return array{array<string, string>, array<string, string>}
     */
    private static function buildMaps(array $charMap): array
    {
        $single = [];
        $multi = [];

        foreach ($charMap as $letter => $variants) {
            $letter = (string) $letter;
            if (! mb_check_encoding($letter, 'UTF-8') || mb_strlen(mb_strtolower($letter, 'UTF-8'), 'UTF-8') !== 1) {
                throw new InvalidArgumentException('A normalizer map key must be one UTF-8 character after lowercasing.');
            }

            if (! is_array($variants) || ! array_is_list($variants) || $variants === []) {
                throw new InvalidArgumentException('Normalizer aliases must be a non-empty list of strings.');
            }

            $letter = mb_strtolower($letter, 'UTF-8');
            foreach ($variants as $variant) {
                if (! is_string($variant) || $variant === '' || ! mb_check_encoding($variant, 'UTF-8')) {
                    throw new InvalidArgumentException('A normalizer alias must be a non-empty UTF-8 string.');
                }

                $alias = mb_strtolower($variant, 'UTF-8');
                if (mb_strlen($alias, 'UTF-8') > 1) {
                    $multi[$alias] = $letter;
                } else {
                    $single[$alias] ??= $letter;
                }
            }
        }

        return [$single, $multi];
    }

    /** @internal */
    public function normalize(string $text): string
    {
        return $this->collapseRepeats($this->removeInternalDelimiters($this->normalizeCharsOnly($text)));
    }

    /** @internal */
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

        $parts = $this->multiPattern === null
            ? [$lowercase]
            : Pcre::checked(
                preg_split($this->multiPattern, $lowercase, -1, PREG_SPLIT_DELIM_CAPTURE),
                'Normalizing character sequences',
            );
        $normalized = '';
        $ranges = [];
        $offset = 0;

        foreach ($parts as $index => $part) {
            if ($index % 2 === 1) {
                $last = $offset + mb_strlen($part) - 1;
                $replacement = $this->multiReplacements[$part];
                $normalized .= $this->flatMap[$replacement] ?? $replacement;
                $ranges[] = [$sourcePositions[$offset] ?? $offset, ($sourcePositions[$last] ?? $last) + 1];
                $offset = $last + 1;

                continue;
            }

            foreach (mb_str_split($part) as $char) {
                $source = $sourcePositions[$offset] ?? $offset;
                $normalized .= $this->flatMap[$char] ?? $char;
                $ranges[] = [$source, $source + 1];
                $offset++;
            }
        }

        return [$normalized, $ranges];
    }

    /** @internal */
    public function normalizeCharsOnly(string $text): string
    {
        $text = strtr(mb_strtolower($text), $this->multiReplacements);

        return strtr($text, $this->flatMap);
    }

    private function removeInternalDelimiters(string $text): string
    {
        return Pcre::checked(preg_replace('/[\s\.\-_,]+/', '', $text), 'Removing delimiters');
    }

    private function collapseRepeats(string $text): string
    {
        return Pcre::checked(preg_replace('/(.)\1+/u', '$1', $text), 'Collapsing repeated characters');
    }
}
