<?php

namespace ApiMedia\Profanity\Filters;

use ApiMedia\Profanity\Contracts\ProfanityFilterContract;
use ApiMedia\Profanity\Exceptions\ProfanityMatchFailed;
use ApiMedia\Profanity\Internal\HitCollector;
use ApiMedia\Profanity\Internal\Pcre;
use ApiMedia\Profanity\Internal\Wildcard;
use Closure;

/**
 * Filter for obfuscation pattern matching.
 *
 * Detects profanity with inserted symbols like "х*й", "п*зд*" etc.
 * Ordinary fragments are grouped in alternations.
 *
 * @internal
 */
final class ProfanityPatternFilter implements ProfanityFilterContract
{
    /** @var array<string, non-empty-list<string>> */
    private array $expressions;

    /** @var array<string, true> */
    private array $failedExpressions = [];

    /** @var array<string, true> */
    private array $disabled = [];

    /** @var list<string> */
    private array $isolated = [];

    /** @var array<Wildcard> */
    private array $wildcards;

    /** @var list<string> */
    private array $wildcardPrefilters;

    /**
     * @param  array<array{string, string|array<mixed>}>  $regexSources
     * @param  list<string>  $wildcards
     * @param  Closure(string, string, string): void  $onCompileError
     */
    public function __construct(
        private array $regexSources,
        array $wildcards,
        private int $maxTokenLength,
        private ?Closure $onMatchError,
        Closure $onCompileError,
    ) {
        $literals = [];
        $activeWildcards = [];
        foreach ($wildcards as $pattern) {
            $wildcard = new Wildcard($pattern, anchored: false);
            $activeWildcards[$pattern] = $wildcard;
            $literals[$pattern] = preg_quote(mb_strcut($wildcard->longestSegment(), 0, 4096, 'UTF-8'), '/');
        }

        $this->wildcardPrefilters = array_keys(Pcre::alternations(
            $literals,
            static fn (array $parts): string => '/(?:'.implode('|', array_unique($parts)).')/u',
            static function (string $pattern, string $reason) use ($onCompileError, &$activeWildcards): void {
                $onCompileError('wildcards', $pattern, $reason);
                unset($activeWildcards[$pattern]);
            },
        ));
        $this->wildcards = $activeWildcards;

        $ordinary = [];
        foreach (array_keys($regexSources) as $key) {
            $fragment = (string) $key;

            // Non-capturing groups without escapes are safe to combine across rules.
            if (str_contains($fragment, '(') && (str_contains($fragment, '\\') || str_contains(str_replace('(?:', '', $fragment), '('))) {
                $error = Pcre::regexError(self::wrapFragment($fragment));
                if ($error !== null) {
                    $onCompileError('patterns', $fragment, $error);

                    continue;
                }

                $this->isolated[] = $fragment;
            } else {
                $ordinary[$fragment] = $fragment;
            }
        }

        $this->expressions = Pcre::alternations(
            $ordinary,
            static fn (array $parts): string => self::wrapFragment(implode(')|(?:', $parts)),
            static fn (string $pattern, string $reason) => $onCompileError('patterns', $pattern, $reason),
        );
    }

    public function check(string $word, ?HitCollector $sink = null): bool
    {
        if ($word === '' || mb_strlen($word, 'UTF-8') > $this->maxTokenLength) {
            return false;
        }

        foreach ($this->expressions as $expression => $fragments) {
            if (! isset($this->failedExpressions[$expression])) {
                $matched = @preg_match($expression, $word);

                if ($matched !== false && preg_last_error() === PREG_NO_ERROR) {
                    if ($matched === 1) {
                        if ($sink !== null) {
                            $winner = $this->winningFragment($fragments, $word, $sink);
                            if ($winner !== null) {
                                $sink->decide('patterns', $winner, $word);
                            }
                        }

                        return true;
                    }

                    continue;
                }

                // Keep using the individual fragments so a disabled one cannot run again.
                $this->failedExpressions[$expression] = true;
            }

            $matched = false;
            foreach ($fragments as $fragment) {
                if ($this->matchesFragment($fragment, $word, $sink)) {
                    if (! $matched) {
                        $sink?->decide('patterns', $fragment, $word);
                    }
                    $matched = true;
                }
            }

            if ($matched) {
                return true;
            }
        }

        foreach ($this->isolated as $fragment) {
            if ($this->matchesFragment($fragment, $word, $sink)) {
                $sink?->decide('patterns', $fragment, $word);

                return true;
            }
        }

        if ($this->wildcards !== []) {
            $folded = Wildcard::fold($word);

            foreach ($this->wildcardPrefilters as $expression) {
                if (@preg_match($expression, $folded) !== 0) {
                    // A PCRE failure also falls through to the linear matcher.
                    return self::matchWildcards($folded, $this->wildcards, $sink);
                }
            }
        }

        return false;
    }

    public function inspect(string $word, HitCollector $sink): void
    {
        if (mb_strlen($word, 'UTF-8') > $this->maxTokenLength) {
            return;
        }

        foreach ($this->regexSources as $fragment => $_) {
            $fragment = (string) $fragment;
            if (! isset($this->disabled[$fragment])) {
                $this->inspectFragment($fragment, $word, $sink, excluded: false);
            }
        }
        foreach ($sink->excludedKeys('patterns') as $fragment) {
            $this->inspectFragment($fragment, $word, $sink, excluded: true);
        }

        $folded = Wildcard::fold($word);
        self::matchWildcards($folded, $this->wildcards, $sink, $sink->tokenRule(...));
        $excluded = [];
        foreach ($sink->excludedKeys('wildcards') as $pattern) {
            $excluded[$pattern] = new Wildcard($pattern, anchored: false);
        }
        self::matchWildcards($folded, $excluded, $sink,
            static fn (string $kind, string $key, string $normalized) => $sink->tokenRule($kind, $key, $normalized, excluded: true));
    }

    private function inspectFragment(string $fragment, string $word, HitCollector $sink, bool $excluded): void
    {
        $matched = self::matchFragment($fragment, $word);
        $code = preg_last_error();
        if ($matched === false || $code !== PREG_NO_ERROR) {
            [$dictionaryKey, $rule] = $excluded ? ['except', $fragment] : $this->regexSources[$fragment];
            $sink->pcre($dictionaryKey, $rule, $word, $code, preg_last_error_msg(), disabled: false);
        } elseif ($matched === 1) {
            $sink->tokenRule('patterns', $fragment, $word, $excluded);
        }
    }

    /** @param array<Wildcard> $wildcards */
    private static function matchWildcards(string $folded, array $wildcards, ?HitCollector $sink, ?Closure $record = null): bool
    {
        foreach ($wildcards as $pattern => $wildcard) {
            if ($wildcard->matches($folded)) {
                if ($record === null) {
                    $sink?->decide('wildcards', (string) $pattern, $folded);

                    return true;
                }
                $record('wildcards', (string) $pattern, $folded);
            }
        }

        return false;
    }

    /** @param non-empty-list<string> $fragments */
    private function winningFragment(array $fragments, string $word, HitCollector $sink): ?string
    {
        if (count($fragments) === 1) {
            return $fragments[0];
        }

        // The group chooses the first successful alternative at the earliest start.
        // Marks preserve that choice even when a fragment resets the reported start with \K.
        $marked = [];
        foreach ($fragments as $index => $fragment) {
            $marked[] = '(*MARK:'.$index.')(?:'.$fragment.')';
        }
        if (@preg_match(self::wrapFragment(implode(')|(?:', $marked)), $word, $match) === 1 && isset($match['MARK'])) {
            return $fragments[(int) $match['MARK']];
        }

        $code = preg_last_error();
        $reason = preg_last_error_msg();
        $first = null;
        $offset = PHP_INT_MAX;
        foreach ($fragments as $fragment) {
            $matched = @preg_match(self::wrapFragment($fragment), $word, $match, PREG_OFFSET_CAPTURE);
            if ($matched === 1 && $match[0][1] < $offset) {
                $first = $fragment;
                $offset = $match[0][1];
            } elseif ($matched === false && $code === PREG_NO_ERROR) {
                $code = preg_last_error();
                $reason = preg_last_error_msg();
            }
        }

        if ($first === null) {
            $sink->unattributedPatternPcre($word, $code, $code === PREG_NO_ERROR ? 'Could not identify the matching pattern.' : $reason);
        }

        return $first;
    }

    private static function wrapFragment(string $fragment): string
    {
        return '/(?:'.$fragment.')/iu';
    }

    private static function matchFragment(string $fragment, string $word): int|false
    {
        return @preg_match(self::wrapFragment($fragment), $word);
    }

    private function matchesFragment(string $fragment, string $word, ?HitCollector $sink): bool
    {
        if (isset($this->disabled[$fragment])) {
            return false;
        }

        $matched = self::matchFragment($fragment, $word);
        $code = preg_last_error();

        if ($matched !== false && $code === PREG_NO_ERROR) {
            return $matched === 1;
        }

        [$dictionaryKey, $rule] = $this->regexSources[$fragment];
        $reason = preg_last_error_msg();
        $error = new ProfanityMatchFailed('Matching token patterns', $reason, $code, $rule, $dictionaryKey, $word);
        $this->disabled[$fragment] = true;
        $sink?->pcre($dictionaryKey, $rule, $word, $code, $reason);

        if ($this->onMatchError === null) {
            throw $error;
        }

        ($this->onMatchError)($error);

        return false;
    }
}
