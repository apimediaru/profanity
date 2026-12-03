<?php

namespace ApiMedia\Profanity;

use ApiMedia\Profanity\Contracts\ExplainsProfanity;
use ApiMedia\Profanity\Contracts\ProfanityContract;
use ApiMedia\Profanity\Contracts\ProfanityPipelineContract;
use ApiMedia\Profanity\Dictionaries\RussianDictionary;
use ApiMedia\Profanity\Internal\HitCollector;
use ApiMedia\Profanity\Internal\RuleCatalog;
use ApiMedia\Profanity\Internal\RuleSnapshot;
use ApiMedia\Profanity\Pipelines\ProfanityFilterPipeline;
use ApiMedia\Profanity\Pipelines\ProfanityPhrasePipeline;
use Closure;

/**
 * Main profanity filter orchestrator.
 *
 * Chains two pipelines in sequence:
 * 1. PhrasePipeline - Multi-word phrases (must run pre-tokenization)
 * 2. FilterPipeline - Word-level filtering with tokenization
 *
 * This architecture allows flexible pipeline composition while keeping
 * the orchestration logic simple and explicit.
 */
final class Profanity implements ExplainsProfanity, ProfanityContract
{
    /**
     * @internal Use builder() or fromRules().
     */
    public function __construct(
        private ProfanityPipelineContract $phrasePipeline,
        private ProfanityPipelineContract $filterPipeline,
        private ?RuleSnapshot $ruleSnapshot = null,
    ) {}

    public static function builder(): ProfanityBuilder
    {
        return new ProfanityBuilder;
    }

    /** @param iterable<mixed> $rules */
    public static function fromRules(iterable $rules = [], ?callable $onInvalid = null): self
    {
        return self::builder()->dictionary('ru', new RussianDictionary)->rules('rules', $rules, $onInvalid)->build();
    }

    public function filter(string $text): string
    {
        return $this->process(mb_scrub($text, 'UTF-8'), null);
    }

    public function contains(string $text): bool
    {
        $text = mb_scrub($text, 'UTF-8');

        // Removing a matched span always changes the text, even with an identity mask.
        return $this->process($text, null, static fn (string $original): string => '') !== $text;
    }

    public function explain(string $text): ProfanityReport
    {
        $sink = new HitCollector($text, $this->ruleSnapshot?->catalog() ?? new RuleCatalog(new ProfanityNormalizer));

        return $sink->report($this->process(mb_scrub($text, 'UTF-8'), $sink));
    }

    private function process(string $text, ?HitCollector $sink, ?Closure $mask = null): string
    {
        if ($text === '') {
            return $text;
        }

        if ($this->phrasePipeline instanceof ProfanityPhrasePipeline && $this->filterPipeline instanceof ProfanityFilterPipeline) {
            $tokenPipeline = $this->filterPipeline;

            return $this->phrasePipeline->process(
                $text,
                $mask,
                static fn (string $unmasked, int $position = 0): string => $tokenPipeline->process($unmasked, $mask, $sink, $position),
                $sink,
                $sink !== null ? $tokenPipeline->inspectMasked(...) : null,
            );
        }

        $text = $this->phrasePipeline->process($text);

        return $text === '' ? $text : $this->filterPipeline->process($text);
    }
}
