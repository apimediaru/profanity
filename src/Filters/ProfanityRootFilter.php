<?php

namespace ApiMedia\Profanity\Filters;

use ApiMedia\Profanity\Contracts\ProfanityDictionaryContract;
use ApiMedia\Profanity\Contracts\ProfanityFilterContract;
use ApiMedia\Profanity\Contracts\ProfanityNormalizerContract;

/** @internal Filter for literal roots within a normalized token. */
final class ProfanityRootFilter implements ProfanityFilterContract
{
    /** @var list<string> */
    private array $roots;

    public function __construct(
        private ProfanityNormalizerContract $normalizer,
        ProfanityDictionaryContract $dictionary,
    ) {
        $roots = array_map($normalizer->normalize(...), $dictionary->getRoots());
        $this->roots = array_values(array_unique(array_filter($roots, static fn (string $root): bool => $root !== '')));
    }

    public function check(string $word): bool
    {
        if ($word === '' || $this->roots === []) {
            return false;
        }

        $normalized = $this->normalizer->normalize($word);

        foreach ($this->roots as $root) {
            if (str_contains($normalized, $root)) {
                return true;
            }
        }

        return false;
    }
}
