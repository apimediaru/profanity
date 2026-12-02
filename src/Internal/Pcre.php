<?php

declare(strict_types=1);

namespace ApiMedia\Profanity\Internal;

use ApiMedia\Profanity\Exceptions\ProfanityMatchFailed;

/** @internal */
final class Pcre
{
    /**
     * @template T of int|string|array<mixed>
     *
     * @param  T|false|null  $result
     * @return T
     */
    public static function checked(mixed $result, string $operation): mixed
    {
        $error = preg_last_error();

        if ($error !== PREG_NO_ERROR || $result === false || $result === null) {
            throw new ProfanityMatchFailed($operation, preg_last_error_msg(), $error);
        }

        return $result;
    }

    /**
     * @param  array<string>  $parts  Expressions keyed by their source pattern.
     * @param  callable(list<string>): string  $expression
     * @param  callable(string, string): void  $onInvalid
     * @return array<string, non-empty-list<string>>
     */
    public static function alternations(array $parts, callable $expression, callable $onInvalid): array
    {
        if ($parts === []) {
            return [];
        }

        $values = array_values($parts);
        $compiled = $expression($values);
        if (strlen($compiled) <= 8192 || count($parts) === 1) {
            $error = self::regexError($compiled);

            if ($error === null) {
                return [$compiled => $values];
            }

            if (count($parts) === 1) {
                $onInvalid((string) array_key_first($parts), $error);

                return [];
            }
        }

        $middle = intdiv(count($parts), 2);

        return self::alternations(array_slice($parts, 0, $middle, preserve_keys: true), $expression, $onInvalid)
            + self::alternations(array_slice($parts, $middle, preserve_keys: true), $expression, $onInvalid);
    }

    public static function regexError(string $expression): ?string
    {
        $warning = null;
        set_error_handler(static function (int $level, string $message) use (&$warning): bool {
            $warning = $message;

            return true;
        }, E_WARNING);

        try {
            // PCRE compiles the expression before rejecting this UTF-8 subject.
            preg_match($expression, "\xff");

            if (preg_last_error() === PREG_BAD_UTF8_ERROR) {
                return null;
            }

            $reason = self::withoutFunctionPrefix($warning ?? preg_last_error_msg());

            // PCRE offsets point into the generated expression, including its wrapper.
            return preg_replace('/ at offset [0-9]+\z/', '', $reason) ?? $reason;
        } finally {
            restore_error_handler();
        }
    }

    private static function withoutFunctionPrefix(string $warning): string
    {
        $prefix = 'preg_match(): ';

        return str_starts_with($warning, $prefix) ? substr($warning, strlen($prefix)) : $warning;
    }
}
