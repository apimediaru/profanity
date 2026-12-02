<?php

namespace ApiMedia\Profanity;

use ApiMedia\Profanity\Contracts\ProfanityContract;
use ApiMedia\Profanity\Contracts\ProfanityPipelineContract;
use ApiMedia\Profanity\Pipelines\ProfanityFilterPipeline;
use ApiMedia\Profanity\Pipelines\ProfanityPhrasePipeline;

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
class Profanity implements ProfanityContract
{
    public function __construct(
        private ProfanityPipelineContract $phrasePipeline,
        private ProfanityPipelineContract $filterPipeline,
    ) {}

    /** @param iterable<array{pattern: string, pattern_type: string}> $rules */
    public static function fromRules(iterable $rules = []): self
    {
        $dictionary = new CombinedProfanityDictionary($rules);
        $normalizer = new ProfanityNormalizer;

        return new self(
            new ProfanityPhrasePipeline($normalizer, $dictionary),
            new ProfanityFilterPipeline($normalizer, $dictionary),
        );
    }

    public function filter(string $text): string
    {
        if (empty($text)) {
            return $text;
        }

        // Chain pipelines: output of one is input to the next
        $text = $this->phrasePipeline->process($text);

        if (empty($text)) {
            return $text;
        }

        return $this->filterPipeline->process($text);
    }

    public function contains(string $text): bool
    {
        $filtered = $this->filter($text);

        return $filtered !== $text;
    }
}
