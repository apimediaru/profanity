<?php

namespace ApiMedia\Profanity\Filters;

use ApiMedia\Profanity\Contracts\ProfanityFilterContract;
use ApiMedia\Profanity\Exceptions\ProfanityMatchFailed;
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

    /** @var list<Wildcard> */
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
        $this->wildcards = array_values($activeWildcards);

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

    public function check(string $word): bool
    {
        if ($word === '' || mb_strlen($word, 'UTF-8') > $this->maxTokenLength) {
            return false;
        }

        foreach ($this->expressions as $expression => $fragments) {
            if (! isset($this->failedExpressions[$expression])) {
                $matched = @preg_match($expression, $word);

                if ($matched !== false && preg_last_error() === PREG_NO_ERROR) {
                    if ($matched === 1) {
                        return true;
                    }

                    continue;
                }

                // Keep using the individual fragments so a disabled one cannot run again.
                $this->failedExpressions[$expression] = true;
            }

            $matched = false;
            foreach ($fragments as $fragment) {
                if ($this->matchesFragment($fragment, $word)) {
                    $matched = true;
                }
            }

            if ($matched) {
                return true;
            }
        }

        foreach ($this->isolated as $fragment) {
            if ($this->matchesFragment($fragment, $word)) {
                return true;
            }
        }

        if ($this->wildcards !== []) {
            $folded = Wildcard::fold($word);

            foreach ($this->wildcardPrefilters as $expression) {
                if (@preg_match($expression, $folded) !== 0) {
                    // A PCRE failure also falls through to the linear matcher.
                    foreach ($this->wildcards as $wildcard) {
                        if ($wildcard->matches($folded)) {
                            return true;
                        }
                    }

                    break;
                }
            }
        }

        return false;
    }

    private static function wrapFragment(string $fragment): string
    {
        return '/(?:'.$fragment.')/iu';
    }

    private function matchesFragment(string $fragment, string $word): bool
    {
        if (isset($this->disabled[$fragment])) {
            return false;
        }

        $matched = @preg_match(self::wrapFragment($fragment), $word);
        $code = preg_last_error();

        if ($matched !== false && $code === PREG_NO_ERROR) {
            return $matched === 1;
        }

        [$dictionaryKey, $rule] = $this->regexSources[$fragment];
        $error = new ProfanityMatchFailed('Matching token patterns', preg_last_error_msg(), $code, $rule, $dictionaryKey, $word);
        $this->disabled[$fragment] = true;

        if ($this->onMatchError === null) {
            throw $error;
        }

        ($this->onMatchError)($error);

        return false;
    }
}
