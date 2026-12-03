<?php

namespace ApiMedia\Profanity\Filters;

use ApiMedia\Profanity\Contracts\ProfanityDictionaryContract;
use ApiMedia\Profanity\Contracts\ProfanityFilterContract;
use ApiMedia\Profanity\Contracts\ProfanityNormalizerContract;
use ApiMedia\Profanity\Internal\HitCollector;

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

    public function check(string $word, ?HitCollector $sink = null): bool
    {
        if ($word === '' || $this->roots === []) {
            return false;
        }

        return $this->matchRoots($this->normalizer->normalize($word), $this->roots, $sink);
    }

    public function inspect(string $word, HitCollector $sink): void
    {
        $normalized = $this->normalizer->normalize($word);
        $this->matchRoots($normalized, $this->roots, $sink, $sink->tokenRule(...));
        $excluded = array_values(array_filter($sink->excludedKeys('roots'), static fn (string $root): bool => $root !== ''));
        $this->matchRoots($normalized, $excluded, $sink,
            static fn (string $kind, string $key, string $normalized) => $sink->tokenRule($kind, $key, $normalized, excluded: true));
    }

    /** @param list<string> $roots */
    private function matchRoots(string $normalized, array $roots, ?HitCollector $sink, ?\Closure $record = null): bool
    {
        foreach ($roots as $root) {
            if (str_contains($normalized, $root)) {
                if ($record === null) {
                    $sink?->decide('roots', $root, $normalized);

                    return true;
                }
                $record('roots', $root, $normalized);
            }
        }

        return false;
    }
}
