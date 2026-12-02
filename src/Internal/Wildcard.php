<?php

declare(strict_types=1);

namespace ApiMedia\Profanity\Internal;

/** @internal */
final class Wildcard
{
    /** @var list<string> */
    private array $segments;

    private string $prefix = '';

    private string $suffix = '';

    public function __construct(string $pattern, bool $anchored)
    {
        $segments = explode('*', self::fold($pattern));

        if ($anchored) {
            $this->prefix = array_shift($segments);
            $this->suffix = array_pop($segments) ?? '';
        }

        $this->segments = array_values(array_filter($segments, static fn (string $segment): bool => $segment !== ''));
    }

    public function longestSegment(): string
    {
        $longest = '';
        foreach ($this->segments as $segment) {
            if (strlen($segment) > strlen($longest)) {
                $longest = $segment;
            }
        }

        return $longest;
    }

    public static function fold(string $text): string
    {
        return mb_convert_case($text, MB_CASE_FOLD_SIMPLE, 'UTF-8');
    }

    public function matches(string $foldedWord): bool
    {
        if ($this->prefix === '' && $this->suffix === '' && count($this->segments) === 1) {
            return str_contains($foldedWord, $this->segments[0]);
        }

        $offset = strlen($this->prefix);
        $end = strlen($foldedWord) - strlen($this->suffix);

        if ($offset > $end || ! str_starts_with($foldedWord, $this->prefix) || ! str_ends_with($foldedWord, $this->suffix)) {
            return false;
        }

        // The earliest occurrence of each segment leaves the most room for the rest.
        foreach ($this->segments as $segment) {
            $start = strpos($foldedWord, $segment, $offset);

            if ($start === false || $start + strlen($segment) > $end) {
                return false;
            }

            $offset = $start + strlen($segment);
        }

        return true;
    }
}
