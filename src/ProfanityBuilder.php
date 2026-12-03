<?php

namespace ApiMedia\Profanity;

use ApiMedia\Profanity\Contracts\ProfanityDictionaryContract;
use ApiMedia\Profanity\Dictionaries\ArrayDictionary;
use ApiMedia\Profanity\Dictionaries\RussianDictionary;
use ApiMedia\Profanity\Exceptions\InvalidProfanityRule;
use ApiMedia\Profanity\Exceptions\ProfanityBuildFailed;
use ApiMedia\Profanity\Exceptions\ProfanityMatchFailed;
use ApiMedia\Profanity\Filters\ProfanityPatternFilter;
use ApiMedia\Profanity\Filters\ProfanityRootFilter;
use ApiMedia\Profanity\Filters\ProfanityWordFilter;
use ApiMedia\Profanity\Internal\RuleEntries;
use ApiMedia\Profanity\Internal\RuleRows;
use ApiMedia\Profanity\Internal\RuleSnapshot;
use ApiMedia\Profanity\Internal\Text;
use ApiMedia\Profanity\Pipelines\ProfanityFilterPipeline;
use ApiMedia\Profanity\Pipelines\ProfanityPhrasePipeline;
use Closure;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * @phpstan-import-type Origins from RuleSnapshot
 * @phpstan-import-type Groups from RuleSnapshot
 */
final class ProfanityBuilder
{
    /** @var array<array{ProfanityDictionaryContract|list<mixed>, ?callable}> */
    private array $sources = [];

    /** @var array<string, array<string, string>> */
    private array $excluded = [];

    /** @var list<array{array<mixed>, ?callable}> */
    private array $allowed = [];

    private ?ProfanityNormalizer $normalizer = null;

    private string|Closure|null $mask = null;

    private ?Closure $matchErrorHandler = null;

    private int $maxPatternTokenLength = 256;

    public function dictionary(string $key, ProfanityDictionaryContract $dictionary, ?callable $onInvalid = null): self
    {
        $this->sources[$key] = [$dictionary, $onInvalid];

        return $this;
    }

    public function withoutDictionary(string $key): self
    {
        unset($this->sources[$key]);

        return $this;
    }

    /** @param array<mixed> $entries */
    public function except(array $entries): self
    {
        $excluded = $this->excluded;

        foreach ($entries as $kind => $values) {
            if (! isset(RuleEntries::ACCESSORS[$kind]) || ! is_array($values)) {
                throw new InvalidArgumentException("Expected an array of excluded entries for dictionary field '$kind'.");
            }

            foreach ($values as $value) {
                if (! is_string($value)) {
                    throw new InvalidArgumentException("Excluded $kind entries must be strings.");
                }

                $excluded[$kind][self::exclusionKey($kind, $value)] = $value;
            }
        }

        $this->excluded = $excluded;

        return $this;
    }

    /** @param iterable<mixed> $rows */
    public function rules(string $key, iterable $rows, ?callable $onInvalid = null): self
    {
        $this->sources[$key] = [iterator_to_array($rows, preserve_keys: false), $onInvalid];

        return $this;
    }

    /** @param array<mixed> $patterns */
    public function allow(array $patterns, ?callable $onInvalid = null): self
    {
        $this->allowed[] = [$patterns, $onInvalid];

        return $this;
    }

    public function mask(string|Closure $mask): self
    {
        if ($mask instanceof Closure) {
            $this->mask = static function (string $original) use ($mask): string {
                $result = $mask($original);

                if (! is_string($result)) {
                    throw new UnexpectedValueException('The mask must return a string, got '.get_debug_type($result).'.');
                }

                return $result;
            };
        } elseif (mb_check_encoding($mask, 'UTF-8') && mb_strlen($mask, 'UTF-8') === 1) {
            $this->mask = $mask;
        } else {
            throw new InvalidArgumentException('A mask must be a single UTF-8 character or a Closure.');
        }

        return $this;
    }

    public function normalizer(ProfanityNormalizer $normalizer): self
    {
        $this->normalizer = $normalizer;

        return $this;
    }

    public function maxPatternTokenLength(int $length): self
    {
        if ($length < 0) {
            throw new InvalidArgumentException('Maximum pattern token length must be non-negative.');
        }

        $this->maxPatternTokenLength = $length;

        return $this;
    }

    /** @param callable(ProfanityMatchFailed): void $handler */
    public function onMatchError(callable $handler): self
    {
        $this->matchErrorHandler = Closure::fromCallable($handler);

        return $this;
    }

    public function build(): Profanity
    {
        $sources = $this->sources;
        [$dictionary, $origins, $groups, $excluded] = $this->buildDictionary();
        $onCompileError = function (string $kind, string $pattern, string $reason) use (&$origins, $sources): void {
            $entries = $origins[$kind][$pattern] ?? [];
            if ($entries === []) {
                throw new ProfanityBuildFailed($reason);
            }

            foreach ($entries as [$key, $original]) {
                $entry = is_array($original) ? $original : RuleEntries::fromDictionary($kind, $original);
                $this->invalid($entry, $reason, $key, $sources[$key][1]);
            }

            unset($origins[$kind][$pattern]);
        };
        $regexSources = array_map(static fn (array $entries): array => $entries[0], $origins['patterns'] ?? []);
        $wildcards = array_map(strval(...), array_keys($origins['wildcards'] ?? []));
        $normalizer = $this->normalizer ?? new ProfanityNormalizer;
        $mask = $this->mask;
        $maxPatternTokenLength = $this->maxPatternTokenLength;

        $patternFilter = new ProfanityPatternFilter(
            $regexSources, $wildcards, $maxPatternTokenLength, $this->matchErrorHandler, $onCompileError,
        );
        $phrasePipeline = new ProfanityPhrasePipeline($normalizer, $dictionary, $mask, $onCompileError);

        try {
            $filterPipeline = new ProfanityFilterPipeline(
                $normalizer,
                $dictionary,
                new ProfanityWordFilter($normalizer, $dictionary),
                $patternFilter,
                new ProfanityRootFilter($normalizer, $dictionary),
                $maxPatternTokenLength,
                $mask,
            );
        } catch (ProfanityMatchFailed $error) {
            throw new ProfanityBuildFailed($error->getMessage(), $error);
        }

        foreach ($origins as $kind => $patterns) {
            foreach ($patterns as $pattern => $rows) {
                foreach ($rows as $slot => [$key, $original]) {
                    // The regex filter already owns the first source for each fragment.
                    if ($kind === 'patterns' && $slot === 0) {
                        continue;
                    }
                    ($groups[$kind][$key] ??= new RuleRows)->add((string) $pattern, $original);
                }
            }
        }
        if (count($regexSources) !== count($origins['patterns'] ?? [])) {
            $regexSources = array_intersect_key($regexSources, $origins['patterns'] ?? []);
        }

        $keys = array_map(strval(...), array_keys($sources));

        return new Profanity(
            $phrasePipeline, $filterPipeline,
            new RuleSnapshot($normalizer, $groups, $regexSources, $excluded, $keys),
        );
    }

    /** @return array{ArrayDictionary, Origins, Groups, Origins} */
    private function buildDictionary(): array
    {
        $entries = [];
        $origins = [];
        $groups = [];
        $excluded = [];

        foreach ($this->sources as $key => [$source, $onInvalid]) {
            if ($source instanceof ProfanityDictionaryContract) {
                $trusted = $source::class === RussianDictionary::class;

                foreach (RuleEntries::ACCESSORS as $kind => $accessor) {
                    foreach ($source->$accessor() as $pattern) {
                        if (! $trusted && ! $this->validateDictionaryEntry($kind, $pattern, (string) $key, $onInvalid)) {
                            continue;
                        }

                        $value = $kind === 'patterns' ? $pattern : trim($pattern);
                        $originKind = $kind === 'exceptions' && str_contains($value, '*') ? 'wildcardExceptions' : $kind;
                        $exclusion = $this->exclusion($kind, $value);
                        if ($exclusion !== null) {
                            $excluded[$originKind][$value] = [['except', $exclusion]];

                            continue;
                        }

                        if (in_array($originKind, ['patterns', 'wildcards', 'phrases'], true)) {
                            $origins[$originKind][$value][] = [(string) $key, $pattern];
                        } else {
                            ($groups[$originKind][$key] ??= new RuleRows)->add($value, $pattern);
                        }
                        if ($kind !== 'patterns') {
                            $entries[$kind][] = $value;
                        }
                    }
                }

                continue;
            }

            foreach ($source as $rule) {
                if (! is_array($rule)) {
                    $this->invalid(['entry' => $rule], 'A rule must be an array.', (string) $key, $onInvalid);

                    continue;
                }

                if ($this->isValid($rule, (string) $key, $onInvalid)) {
                    [$kind, $pattern, $type] = RuleEntries::dictionaryEntry($rule);

                    $originKind = match (true) {
                        $kind === 'exceptions' && str_contains($pattern, '*') => 'wildcardExceptions',
                        $kind === 'patterns' && $type === ProfanityPatternType::Wildcard => 'wildcards',
                        default => $kind,
                    };
                    $exclusion = $this->exclusion($kind, $pattern);
                    if ($exclusion !== null) {
                        $excluded[$originKind][$pattern] = [['except', $exclusion]];

                        continue;
                    }

                    if (in_array($originKind, ['patterns', 'wildcards', 'phrases'], true)) {
                        $origins[$originKind][$pattern][] = [(string) $key, $rule];
                    } else {
                        ($groups[$originKind][$key] ??= new RuleRows)->add($pattern, $rule);
                    }
                    if ($kind !== 'patterns') {
                        $entries[$kind][] = $pattern;
                    }
                }
            }
        }

        foreach ($entries as $kind => $values) {
            $entries[$kind] = array_values(array_unique($values));
            sort($entries[$kind], SORT_STRING);
        }

        foreach ($this->allowed as [$patterns, $onInvalid]) {
            foreach ($patterns as $pattern) {
                if ($this->isValid(RuleEntries::allowEntry($pattern), 'allow', $onInvalid)) {
                    $value = trim($pattern);
                    $entries['exceptions'][] = $value;
                    $kind = str_contains($value, '*') ? 'wildcardExceptions' : 'exceptions';
                    ($groups[$kind]['allow'] ??= new RuleRows)->add($value, $pattern);
                }
            }
        }

        if (isset($origins['patterns'])) {
            ksort($origins['patterns'], SORT_STRING);
        }

        return [ArrayDictionary::fromArray($entries), $origins, $groups, $excluded];
    }

    private function exclusion(string $kind, string $pattern): ?string
    {
        return isset($this->excluded[$kind])
            ? ($this->excluded[$kind][self::exclusionKey($kind, $pattern)] ?? null)
            : null;
    }

    private static function exclusionKey(string $kind, string $pattern): string
    {
        if ($kind === 'patterns') {
            return $pattern;
        }

        $folded = str_replace('ё', 'е', mb_strtolower(trim($pattern), 'UTF-8'));

        return $kind === 'phrases' ? implode(' ', Text::phraseWords($folded)) : $folded;
    }

    private function validateDictionaryEntry(string $kind, mixed $pattern, string $key, ?callable $onInvalid): bool
    {
        $entry = RuleEntries::fromDictionary($kind, $pattern);
        $shapeError = is_string($pattern) ? RuleEntries::dictionaryShapeError($kind, trim($pattern)) : null;

        return $this->isValid($entry, $key, $onInvalid, $shapeError);
    }

    /** @param array<mixed> $entry */
    private function isValid(array $entry, string $key, ?callable $onInvalid, ?string $shapeError = null): bool
    {
        $reason = $shapeError ?? RuleValidator::validate($entry);

        if ($reason === null) {
            return true;
        }

        $this->invalid($entry, $reason, $key, $onInvalid);

        return false;
    }

    /** @param array<mixed> $entry */
    private function invalid(array $entry, string $reason, string $key, ?callable $onInvalid): void
    {
        if ($onInvalid === null) {
            throw new InvalidProfanityRule($entry, $reason, $key);
        }

        $onInvalid($entry, $reason, $key);
    }
}
