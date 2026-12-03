<?php

declare(strict_types=1);

namespace ApiMedia\Profanity\Internal;

use ApiMedia\Profanity\ProfanityEffect;
use ApiMedia\Profanity\ProfanityHit;
use ApiMedia\Profanity\ProfanityPcreEvent;
use ApiMedia\Profanity\ProfanityReport;
use ApiMedia\Profanity\ProfanityStage;

/** @internal */
final class HitCollector
{
    /** @var list<ProfanityHit> */
    private array $hits = [];

    /** @var array<string, true> */
    private array $recordedExclusions = [];

    /** @var list<array{int, int, string, string}> */
    private array $excludedPhrases = [];

    /** @var list<array{int, int}> */
    private array $unattributedMasks = [];

    /** @var list<ProfanityPcreEvent> */
    private array $events = [];

    /** @var list<string> */
    private array $originalChars;

    /** @var list<int>|null */
    private ?array $sourcePositions = null;

    /** @var array{string, string}|null */
    private ?array $winner = null;

    /** @var array<string, array{string, string, bool, string}> */
    private array $tokenRules = [];

    public function __construct(private string $original, private RuleCatalog $catalog)
    {
        if (mb_check_encoding($original, 'UTF-8')) {
            $this->originalChars = mb_str_split($original, 1, 'UTF-8');

            return;
        }

        $this->originalChars = Text::malformedUtf8Units($original);
        $this->sourcePositions = [];
        foreach ($this->originalChars as $position => $unit) {
            $length = mb_strlen(mb_scrub($unit, 'UTF-8'), 'UTF-8');
            for ($i = 0; $i < $length; $i++) {
                $this->sourcePositions[] = $position;
            }
        }
    }

    public function startToken(): void
    {
        $this->winner = null;
        $this->tokenRules = [];
    }

    public function decide(string $kind, string $key, string $normalized): void
    {
        $this->winner = [$kind, $key];
        $this->tokenRule($kind, $key, $normalized);
    }

    public function tokenRule(string $kind, string $key, string $normalized, bool $excluded = false): void
    {
        if ($this->catalog->rules($kind, $key, $excluded) === []) {
            return;
        }

        $this->tokenRules[$kind."\0".$key."\0".(int) $excluded] = [$kind, $key, $excluded, $normalized];
    }

    /** @return list<string> */
    public function excludedKeys(string $kind): array
    {
        return $this->catalog->excludedKeys($kind);
    }

    public function finishToken(int $start, int $end, bool $maskedByPhrase, bool $blocked): void
    {
        if ($blocked && $this->winner === null) {
            $this->unattributedMask($start, $end);
        }
        $decided = $this->winner !== null || $maskedByPhrase || $blocked;

        foreach ($this->tokenRules as [$kind, $key, $excluded, $normalized]) {
            $decisive = ! $maskedByPhrase && ! $excluded && [$kind, $key] === $this->winner;
            if ($excluded && ! $decided && ! self::isAllow($kind)) {
                $decisive = $decided = true;
            }
            $this->record($start, $end, $kind, $key, $normalized, $decisive, $excluded);
        }
    }

    public function phrase(int $start, int $end, string $key, string $normalized, bool $decisive, bool $excluded): void
    {
        if ($excluded) {
            $this->excludedPhrases[] = [$start, $end, $key, $normalized];

            return;
        }

        $this->record($start, $end, 'phrases', $key, $normalized, $decisive, excluded: false);
    }

    private function record(int $start, int $end, string $kind, string $key, string $normalized, bool $decisive, bool $excluded): void
    {
        $rules = $this->catalog->rules($kind, $key, $excluded);
        if ($rules === []) {
            return;
        }

        $startInSource = $this->sourcePositions[$start] ?? $start;
        $endInSource = ($this->sourcePositions[$end - 1] ?? ($end - 1)) + 1;
        $length = $endInSource - $startInSource;
        $original = implode('', array_slice($this->originalChars, $startInSource, $length));
        $stage = match ($kind) {
            'roots' => ProfanityStage::Root,
            'patterns', 'wildcards', 'wildcardExceptions' => ProfanityStage::Pattern,
            'phrases' => ProfanityStage::Phrase,
            default => ProfanityStage::Word,
        };

        $effect = $excluded || self::isAllow($kind) ? ProfanityEffect::Allow : ProfanityEffect::Block;
        foreach ($rules as [$dictionaryKey, $rule]) {
            if ($excluded) {
                $exclusion = $startInSource.':'.$length.':'.$kind.':'.$rule->pattern;
                if (isset($this->recordedExclusions[$exclusion])) {
                    continue;
                }
                $this->recordedExclusions[$exclusion] = true;
            }

            $this->hits[] = new ProfanityHit(
                $startInSource, $length, $original, $normalized, $stage,
                $effect, $decisive, $dictionaryKey, $rule,
            );
            $decisive = false;
        }
    }

    private static function isAllow(string $kind): bool
    {
        return $kind === 'exceptions' || $kind === 'wildcardExceptions';
    }

    /** @param array<mixed>|string $rule */
    public function pcre(string $dictionaryKey, array|string $rule, string $token, int $code, string $reason, bool $disabled = true): void
    {
        $this->events[] = new ProfanityPcreEvent(RuleEntries::describe('patterns', $rule), $token, $dictionaryKey, $code, $reason, $disabled);
    }

    public function phrasePcre(string $key, bool $excluded, int $code, string $reason): void
    {
        foreach ($this->catalog->rules('phrases', $key, $excluded) as [$dictionaryKey, $rule]) {
            $this->events[] = new ProfanityPcreEvent($rule, $this->original, $dictionaryKey, $code, $reason, false);
        }
    }

    public function unattributedPatternPcre(string $token, int $code, string $reason): void
    {
        $this->events[] = new ProfanityPcreEvent(null, $token, null, $code, $reason, false);
    }

    public function unattributedMask(int $start, int $end): void
    {
        $this->unattributedMasks[] = [$this->sourcePositions[$start] ?? $start, ($this->sourcePositions[$end - 1] ?? ($end - 1)) + 1];
    }

    private function recordExcludedPhrases(): void
    {
        if ($this->excludedPhrases === []) {
            return;
        }

        $decisions = array_filter($this->hits, static fn (ProfanityHit $hit): bool => $hit->decisive);
        foreach ($this->excludedPhrases as [$start, $end, $key, $normalized]) {
            $startInSource = $this->sourcePositions[$start] ?? $start;
            $endInSource = ($this->sourcePositions[$end - 1] ?? ($end - 1)) + 1;
            $decisive = true;
            foreach ($decisions as $hit) {
                $hitEnd = $hit->position + $hit->length;
                if (($startInSource === $hit->position && $endInSource === $hitEnd)
                    || ($hit->effect === ProfanityEffect::Block && $startInSource < $hitEnd && $endInSource > $hit->position)) {
                    $decisive = false;
                    break;
                }
            }

            foreach ($this->unattributedMasks as [$maskStart, $maskEnd]) {
                if ($startInSource < $maskEnd && $endInSource > $maskStart) {
                    $decisive = false;
                    break;
                }
            }

            $previous = count($this->hits);
            $this->record($start, $end, 'phrases', $key, $normalized, $decisive, excluded: true);
            if ($decisive && isset($this->hits[$previous])) {
                $decisions[] = $this->hits[$previous];
            }
        }
    }

    public function report(string $masked): ProfanityReport
    {
        $this->recordExcludedPhrases();
        usort($this->hits, static fn (ProfanityHit $a, ProfanityHit $b): int => $a->position <=> $b->position ?: $b->decisive <=> $a->decisive);

        return new ProfanityReport($this->original, $masked, $this->hits, [
            ProfanityStage::Phrase, ProfanityStage::Word, ProfanityStage::Pattern, ProfanityStage::Root,
        ], $this->catalog->sizes, $this->events);
    }
}
