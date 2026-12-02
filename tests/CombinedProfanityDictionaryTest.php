<?php

namespace ApiMedia\Profanity\Tests;

use ApiMedia\Profanity\CombinedProfanityDictionary;
use ApiMedia\Profanity\ProfanityDictionary;
use ApiMedia\Profanity\ProfanityPatternType;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CombinedProfanityDictionaryTest extends TestCase
{
    private function makeRule(string $pattern, ProfanityPatternType $type): array
    {
        return [
            'pattern' => $pattern,
            'pattern_type' => $type->value,
            'is_active' => true,
        ];
    }

    #[Test]
    public function exact_single_word_is_merged_into_words(): void
    {
        $dict = new CombinedProfanityDictionary([
            $this->makeRule('casino', ProfanityPatternType::Exact),
        ]);

        $this->assertContains('casino', $dict->getWords());
        $this->assertContains('хуй', $dict->getWords()); // hardcoded base still present
    }

    #[Test]
    public function exact_phrase_with_space_is_merged_into_phrases(): void
    {
        $dict = new CombinedProfanityDictionary([
            $this->makeRule('buy now', ProfanityPatternType::Exact),
        ]);

        $this->assertContains('buy now', $dict->getPhrases());
        $this->assertNotContains('buy now', $dict->getWords());
    }

    #[Test]
    public function exact_phrase_with_hyphen_is_merged_into_phrases(): void
    {
        $dict = new CombinedProfanityDictionary([
            $this->makeRule('click-here', ProfanityPatternType::Exact),
        ]);

        $this->assertContains('click-here', $dict->getPhrases());
    }

    #[Test]
    public function wildcard_is_converted_to_regex_and_merged_into_patterns(): void
    {
        $dict = new CombinedProfanityDictionary([
            $this->makeRule('*casino*', ProfanityPatternType::Wildcard),
        ]);

        $patterns = $dict->getPatterns();
        $this->assertNotEmpty($patterns);

        $combined = '/('.implode('|', $patterns).')/iu';
        $this->assertMatchesRegularExpression($combined, 'bestcasino99');
        $this->assertMatchesRegularExpression($combined, 'visit casino now');
    }

    #[Test]
    public function regex_is_added_directly_to_patterns(): void
    {
        $dict = new CombinedProfanityDictionary([
            $this->makeRule('cas[i1]no', ProfanityPatternType::Regex),
        ]);

        $this->assertContains('cas[i1]no', $dict->getPatterns());
    }

    #[Test]
    public function exceptions_and_roots_only_come_from_hardcoded_base(): void
    {
        $dict = new CombinedProfanityDictionary([
            $this->makeRule('себя', ProfanityPatternType::Exact),
        ]);

        $this->assertContains('себя', $dict->getWords());
        $this->assertContains('себя', $dict->getExceptions());
        $this->assertEquals((new ProfanityDictionary)->getRoots(), $dict->getRoots());
    }

    #[Test]
    public function empty_rules_array_returns_only_hardcoded_dictionary(): void
    {
        $base = new ProfanityDictionary;
        $dict = new CombinedProfanityDictionary([]);

        $this->assertEquals($base->getWords(), $dict->getWords());
        $this->assertEquals($base->getPhrases(), $dict->getPhrases());
        $this->assertEquals($base->getPatterns(), $dict->getPatterns());
    }
}
