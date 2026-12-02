<?php

namespace ApiMedia\Profanity\Contracts;

/**
 * @internal
 *
 * Contract for profanity processing pipelines.
 *
 * Pipelines process text through ordered stages, where output of one
 * stage becomes input to the next. This allows flexible composition
 * of filtering strategies.
 */
interface ProfanityPipelineContract
{
    /**
     * Process text through the pipeline.
     *
     * @return string The processed text
     */
    public function process(string $text): string;
}
