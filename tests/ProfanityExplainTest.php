<?php

namespace ApiMedia\Profanity\Tests;

use ApiMedia\Profanity\Contracts\ExplainsProfanity;
use ApiMedia\Profanity\Dictionaries\ArrayDictionary;
use ApiMedia\Profanity\Exceptions\ProfanityMatchFailed;
use ApiMedia\Profanity\Profanity;
use ApiMedia\Profanity\ProfanityEffect;
use ApiMedia\Profanity\ProfanityPatternType;
use ApiMedia\Profanity\ProfanityStage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

final class ProfanityExplainTest extends TestCase
{
    #[Test]
    public function round_trips_filters_with_string_masks_and_original_rule_rows(): void
    {
        $row = [
            'id' => 17,
            'pattern_type' => ProfanityPatternType::Exact,
            'pattern' => 'лотос',
            'meta' => (object) ['label' => 'сад'],
        ];
        $default = Profanity::fromRules([$row]);
        $restoredDefault = unserialize(serialize($default));
        self::assertEquals($default->explain('лотос'), $restoredDefault->explain('лотос'));

        $filter = Profanity::builder()
            ->rules('site', [
                $row,
                ['pattern_type' => 'exact', 'pattern' => 'мак'],
                ['pattern_type' => 'regex', 'pattern' => 'д[у]б'],
                ['pattern_type' => 'exact', 'pattern' => 'тихий сад'],
            ])
            ->allow(['Дуб'])
            ->except(['words' => ['МАК']])
            ->mask('•')
            ->build();
        $restored = unserialize(serialize($filter));
        $text = 'лотос мак дуб тихий сад';

        self::assertSame('••••• мак дуб •••••••••', $restored->filter($text));
        self::assertSame($filter->filter($text), $restored->filter($text));
        self::assertSame($filter->contains($text), $restored->contains($text));
        self::assertEquals($filter->explain($text), $restored->explain($text));
        self::assertEquals($row, $restored->explain($text)->hits[0]->rule->original);
    }

    #[Test]
    public function a_closure_mask_remains_unserializable(): void
    {
        $filter = Profanity::builder()->mask(static fn (string $span): string => $span)->build();

        $this->expectExceptionMessage("Serialization of 'Closure' is not allowed");
        serialize($filter);
    }

    #[Test]
    public function keeps_the_effect_of_block_rules_overridden_by_an_allow(): void
    {
        $filter = Profanity::builder()
            ->dictionary('garden', ArrayDictionary::fromArray(['words' => ['лотос'], 'roots' => ['лот']]))
            ->rules('site', [['pattern_type' => 'regex', 'pattern' => 'ло\Kтос']])
            ->allow(['лот*'])
            ->build();
        $report = $filter->explain('лотос');

        self::assertSame('лотос', $report->masked);
        self::assertSame(['allow', 'garden', 'site', 'garden'], array_column($report->hits, 'dictionaryKey'));
        self::assertSame([true, false, false, false], array_column($report->hits, 'decisive'));
        self::assertSame(['allow', 'block', 'block', 'block'], array_map(fn ($hit) => $hit->effect->value, $report->hits));
    }

    #[Test]
    public function maps_phrases_and_tokens_to_the_original_unicode_text(): void
    {
        $filter = Profanity::builder()->rules('site', [
            ['id' => 1, 'pattern_type' => 'exact', 'pattern' => 'синий шалаш'],
            ['id' => 2, 'pattern_type' => 'exact', 'pattern' => 'сироп'],
        ])->mask(fn (string $span): string => '['.mb_strlen($span).']')->build();
        $text = '🌿 İ синий  Shалаш, Cиpoп! сироп';
        self::assertInstanceOf(ExplainsProfanity::class, $filter);
        $report = $filter->explain($text);

        self::assertSame($text, $report->original);
        self::assertSame('🌿 İ [13], Cиpoп! [5]', $report->masked);
        self::assertSame([
            [4, 13, 'синий  Shалаш', 'синий  шалаш', ProfanityStage::Phrase],
            [26, 5, 'сироп', 'сироп', ProfanityStage::Word],
        ], array_map(fn ($hit) => [$hit->position, $hit->length, $hit->original, $hit->normalized, $hit->stage], $report->hits));
    }

    #[Test]
    public function reports_all_rules_including_duplicates_and_overlapping_phrases(): void
    {
        $row = ['id' => 5, 'pattern_type' => 'exact', 'pattern' => ' Лотос '];
        $filter = Profanity::builder()
            ->dictionary('garden', ArrayDictionary::fromArray([
                'words' => ['лотос'], 'roots' => ['лот'], 'patterns' => ['лот[о0]'],
                'phrases' => ['лотос растёт', 'растёт в саду'],
            ]))
            ->rules('site', [$row, ['id' => 6, 'pattern_type' => 'wildcard', 'pattern' => 'лот*']])
            ->build();
        $report = $filter->explain('лотос! лотос. лотос растёт в саду');

        self::assertSame('****** *****. ************ в саду', $report->masked);
        $standalone = array_values(array_filter($report->hits, fn ($hit) => $hit->position === 7));
        self::assertCount(5, $standalone);
        self::assertSame(['garden', 'site', 'garden', 'site', 'garden'], array_column($standalone, 'dictionaryKey'));
        self::assertSame([true, false, false, false, false], array_column($standalone, 'decisive'));
        self::assertSame($row, $standalone[1]->rule->original);
        $phrases = array_values(array_filter($report->hits, fn ($hit) => $hit->stage === ProfanityStage::Phrase));
        self::assertSame(['лотос растёт', 'растёт в саду'], array_column($phrases, 'original'));
        self::assertSame([true, false], array_column($phrases, 'decisive'));
        self::assertSame(['block', 'block'], array_map(fn ($hit) => $hit->effect->value, $phrases));
        self::assertSame(['garden' => 5, 'site' => 2], $report->dictionarySizes);
    }

    #[Test]
    public function preserves_serializable_and_live_metadata_in_original_rows(): void
    {
        $label = 'исходная';
        $plain = ['id' => 1, 'pattern_type' => ProfanityPatternType::Exact, 'pattern' => 'лотос', 'meta' => ['note' => "a\0b"]];
        $live = ['id' => 2, 'pattern_type' => 'exact', 'pattern' => 'мак', 'meta' => ['label' => &$label, 'action' => static fn () => null]];
        $wildcard = ['id' => 3, 'pattern_type' => 'wildcard', 'pattern' => 'дуб*', 'meta' => (object) ['size' => 42]];
        $filter = Profanity::builder()->rules('site', [$wildcard, $plain, $live])->build();
        $label = 'обновлённая';

        $hits = $filter->explain('мак дубы лотос')->hits;

        self::assertSame($live, $hits[0]->rule->original);
        self::assertSame($wildcard, $hits[1]->rule->original);
        self::assertSame($plain, $hits[2]->rule->original);
    }

    #[Test]
    public function keeps_row_shape_nulls_and_live_fields_across_matches(): void
    {
        $label = 'before';
        $rows = [
            ['id' => 1, 'pattern_type' => 'exact', 'pattern' => 'мак', 'note' => 'a'],
            ['id' => 2, 'pattern_type' => 'exact', 'pattern' => ' ДУБ ', 'note' => null],
            ['id' => 3, 'pattern_type' => 'exact', 'pattern' => 'сад', 'note' => &$label],
            ['pattern' => 'лес', 'id' => 4, 'pattern_type' => 'exact'],
        ];
        $filter = Profanity::builder()->rules('site', $rows)->build();
        $label = 'after';

        $hits = $filter->explain('мак дуб сад лес')->hits;
        self::assertSame($rows, array_map(fn ($hit) => $hit->rule->original, $hits));
    }

    #[Test]
    public function attributes_a_combined_regex_to_the_rule_at_the_first_matching_offset(): void
    {
        $filter = Profanity::builder()->rules('site', [
            ['id' => 1, 'pattern_type' => 'regex', 'pattern' => 'а[б]'],
            ['id' => 2, 'pattern_type' => 'regex', 'pattern' => 'я[з]'],
        ])->build();
        $hits = $filter->explain('язаб')->hits;

        self::assertCount(2, $hits);
        self::assertSame([2], array_map(fn ($hit) => $hit->rule->original['id'], array_values(array_filter($hits, fn ($hit) => $hit->decisive))));
    }

    #[Test]
    public function explains_token_allows_and_subtracted_rules(): void
    {
        $allow = ['id' => 7, 'pattern_type' => 'wildcard', 'pattern' => 'лот*', 'effect' => 'allow'];
        $filter = Profanity::builder()
            ->dictionary('garden', ArrayDictionary::fromArray(['words' => ['лотос', 'мак', 'дуб'], 'exceptions' => ['дуб']]))
            ->rules('site', [$allow])
            ->except(['words' => ['МАК']])
            ->build();
        $report = $filter->explain('лотос мак дуб');

        self::assertSame('лотос мак дуб', $report->masked);
        $allowed = array_values(array_filter($report->hits, fn ($hit) => $hit->decisive));
        self::assertSame(['site', 'except', 'garden'], array_column($allowed, 'dictionaryKey'));
        self::assertSame(array_fill(0, 3, ProfanityEffect::Allow), array_column($allowed, 'effect'));
        self::assertSame($allow, $allowed[0]->rule->original);
        self::assertSame('МАК', $allowed[1]->rule->pattern);
    }

    #[Test]
    public function keeps_the_allow_effect_even_when_another_rule_masks(): void
    {
        $filter = Profanity::builder()
            ->dictionary('garden', ArrayDictionary::fromArray(['words' => ['лотос'], 'phrases' => ['мак и дуб']]))
            ->rules('site', [['pattern_type' => 'regex', 'pattern' => '(?:ло)+тос']])
            ->except(['words' => ['ЛОТОС']])
            ->allow(['дуб'])
            ->build();
        $report = $filter->explain('лотос мак и дуб');

        self::assertSame('***** *********', $report->masked);
        self::assertSame(['site', 'except', 'garden', 'allow'], array_column($report->hits, 'dictionaryKey'));
        self::assertSame([true, false, true, false], array_column($report->hits, 'decisive'));
        self::assertSame([
            ProfanityEffect::Block, ProfanityEffect::Allow, ProfanityEffect::Block, ProfanityEffect::Allow,
        ], array_column($report->hits, 'effect'));
    }

    #[Test]
    public function reports_the_runtime_pcre_failure_with_the_original_rule_and_token(): void
    {
        $row = ['id' => 17, 'pattern_type' => 'regex', 'pattern' => '^аё(а+)+[вг]$'];
        $token = 'аё'.str_repeat('а', 100);
        $observed = [];
        $filter = Profanity::builder()->rules('site', [$row])->onMatchError(
            static function (ProfanityMatchFailed $error) use (&$observed): void {
                $observed[] = $error;
            },
        )->build();
        $report = $filter->explain($token);

        self::assertSame($token, $report->masked);
        self::assertCount(1, $observed);
        self::assertCount(1, $report->pcreEvents);
        $event = $report->pcreEvents[0];
        self::assertSame($row, $event->rule->original);
        self::assertSame('site', $event->dictionaryKey);
        self::assertSame($token, $event->token);
        self::assertSame(PREG_BACKTRACK_LIMIT_ERROR, $event->pcreCode);
        self::assertTrue($event->disabled);
        self::assertSame([], $filter->explain($token)->pcreEvents);
    }

    #[Test]
    public function explains_only_tokens_split_at_the_phrase_boundary(): void
    {
        $filter = Profanity::builder()->rules('site', [
            ['id' => 1, 'pattern_type' => 'exact', 'pattern' => 'синий шалаш'],
            ['id' => 2, 'pattern_type' => 'regex', 'pattern' => '^лот!синийшалаш!мак$'],
            ['id' => 3, 'pattern_type' => 'regex', 'pattern' => '^лот!$'],
            ['id' => 4, 'pattern_type' => 'regex', 'pattern' => '^!мак$'],
        ])->build();
        $report = $filter->explain('ღ лот!синийшалаш!мак');

        self::assertSame('ღ ******************', $report->masked);
        self::assertSame(['лот!', 'синийшалаш', '!мак'], array_column($report->hits, 'original'));
        self::assertSame([true, true, true], array_column($report->hits, 'decisive'));
    }

    #[Test]
    public function leaves_skipped_regex_checks_without_runtime_side_effects(): void
    {
        $text = str_repeat('а', 100);
        $filter = Profanity::builder()->rules('site', [
            ['pattern_type' => 'exact', 'pattern' => $text],
            ['pattern_type' => 'regex', 'pattern' => '^(?=а{100}$|ав$)(а+)+[вг]$'],
        ])->build();

        $events = $filter->explain($text)->pcreEvents;
        self::assertCount(1, $events);
        self::assertSame('site', $events[0]->dictionaryKey);
        self::assertSame($text, $events[0]->token);
        self::assertSame(PREG_BACKTRACK_LIMIT_ERROR, $events[0]->pcreCode);
        self::assertFalse($events[0]->disabled);
        self::assertTrue($filter->contains('ав'));
    }

    #[Test]
    public function reports_pcre_errors_when_inspecting_excluded_patterns(): void
    {
        $pattern = '^аё(а+)+[вг]$';
        $token = 'аё'.str_repeat('а', 100);
        $filter = Profanity::builder()
            ->rules('site', [['pattern_type' => 'regex', 'pattern' => $pattern]])
            ->except(['patterns' => [$pattern]])
            ->build();
        $report = $filter->explain($token);

        self::assertSame($token, $report->masked);
        self::assertCount(1, $report->pcreEvents);
        self::assertSame('except', $report->pcreEvents[0]->dictionaryKey);
        self::assertSame($pattern, $report->pcreEvents[0]->rule->original);
        self::assertSame(PREG_BACKTRACK_LIMIT_ERROR, $report->pcreEvents[0]->pcreCode);
    }

    #[Test]
    public function reports_pcre_errors_when_inspecting_excluded_phrases(): void
    {
        $text = str_repeat('а ', 100).'а б';
        $phrase = str_repeat('а ', 30).'а б';
        $exclusion = mb_strtoupper($phrase);
        $filter = Profanity::builder()
            ->rules('site', [['pattern_type' => 'exact', 'pattern' => $phrase]])
            ->except(['phrases' => [$exclusion]])
            ->build();
        $jit = ini_set('pcre.jit', '0');
        $backtrack = ini_set('pcre.backtrack_limit', '4');

        try {
            $report = $filter->explain($text);
        } finally {
            ini_set('pcre.backtrack_limit', $backtrack);
            ini_set('pcre.jit', $jit);
        }

        self::assertSame($text, $report->masked);
        self::assertSame([], $report->hits);
        self::assertCount(1, $report->pcreEvents);
        $event = $report->pcreEvents[0];
        self::assertSame('except', $event->dictionaryKey);
        self::assertSame($exclusion, $event->rule->original);
        self::assertSame($text, $event->token);
        self::assertSame(PREG_BACKTRACK_LIMIT_ERROR, $event->pcreCode);
        self::assertFalse($event->disabled);
    }

    #[Test]
    public function maps_a_hit_after_invalid_utf8_to_the_source_text(): void
    {
        $filter = Profanity::builder()->rules('site', [['pattern_type' => 'exact', 'pattern' => 'лотос']])->build();
        $report = $filter->explain("🌿 \xe2\x82Лотос");

        self::assertSame("🌿 \xe2\x82Лотос", $report->original);
        self::assertSame('🌿 ?*****', $report->masked);
        self::assertSame(3, $report->hits[0]->position);
        self::assertSame('Лотос', $report->hits[0]->original);
    }

    #[Test]
    public function explains_removals_for_roots_wildcards_regexes_and_phrases(): void
    {
        $filter = Profanity::builder()
            ->dictionary('garden', ArrayDictionary::fromArray([
                'roots' => ['лот'], 'patterns' => ['м[её]д'], 'phrases' => ['тихий луг'],
            ]))
            ->rules('site', [['pattern_type' => 'wildcard', 'pattern' => 'промо*код']])
            ->except(['roots' => ['ЛОТ'], 'patterns' => ['промо*код', 'м[её]д'], 'phrases' => ['Тихий-Луг']])
            ->build();
        $text = 'лотос промо42код мёд тихийлуг';
        $report = $filter->explain($text);

        self::assertSame($text, $report->masked);
        self::assertSame(['ЛОТ', 'промо*код', 'м[её]д', 'Тихий-Луг'], array_map(fn ($hit) => $hit->rule->pattern, $report->hits));
        self::assertSame([true, true, true, true], array_column($report->hits, 'decisive'));
        self::assertSame('except', $report->hits[0]->dictionaryKey);
    }

    #[Test]
    public function credits_the_token_rule_when_it_masks_a_removed_phrase(): void
    {
        $filter = Profanity::builder()->rules('site', [
            ['pattern_type' => 'exact', 'pattern' => 'тихий луг'],
            ['pattern_type' => 'exact', 'pattern' => 'тихийлуг'],
        ])->except(['phrases' => ['тихий луг']])->build();
        $report = $filter->explain('тихийлуг');

        self::assertSame('********', $report->masked);
        self::assertSame(['site', 'except'], array_column($report->hits, 'dictionaryKey'));
        self::assertSame([true, false], array_column($report->hits, 'decisive'));
        self::assertSame([ProfanityEffect::Block, ProfanityEffect::Allow], array_column($report->hits, 'effect'));
    }

    #[Test]
    public function reports_one_exclusion_for_word_variants_with_the_same_normalization(): void
    {
        $filter = Profanity::builder()
            ->dictionary('garden', ArrayDictionary::fromArray(['words' => ['мёд', 'мед']]))
            ->except(['words' => ['мёд']])
            ->build();
        $report = $filter->explain('мёд мед');

        self::assertSame('мёд мед', $report->masked);
        self::assertSame([0, 4], array_column($report->hits, 'position'));
        self::assertSame(['except', 'except'], array_column($report->hits, 'dictionaryKey'));
        self::assertSame([true, true], array_column($report->hits, 'decisive'));
    }

    #[Test]
    public function explains_removed_exact_and_wildcard_exceptions_without_crediting_them(): void
    {
        $filter = Profanity::builder()
            ->dictionary('garden', ArrayDictionary::fromArray(['words' => ['лотос'], 'exceptions' => ['лотос']]))
            ->rules('site', [
                ['pattern_type' => 'exact', 'pattern' => 'мак'],
                ['pattern_type' => 'wildcard', 'pattern' => 'мак*', 'effect' => 'allow'],
                ['pattern_type' => 'wildcard', 'pattern' => 'дуб', 'effect' => 'allow'],
            ])
            ->except(['exceptions' => ['ЛОТОС', 'МАК*', 'ДУБ']])
            ->build();
        $report = $filter->explain('лотос мак макет дуб дубы');

        self::assertSame('***** *** макет дуб дубы', $report->masked);
        self::assertSame(['garden', 'except', 'site', 'except', 'except', 'except'], array_column($report->hits, 'dictionaryKey'));
        self::assertSame([true, false, true, false, false, false], array_column($report->hits, 'decisive'));
        $removed = array_values(array_filter($report->hits, fn ($hit) => $hit->dictionaryKey === 'except'));
        self::assertSame(['ЛОТОС', 'МАК*', 'МАК*', 'ДУБ'], array_map(fn ($hit) => $hit->rule->pattern, $removed));
        self::assertSame(array_fill(0, 4, ProfanityEffect::Allow), array_column($removed, 'effect'));
    }

    #[Test]
    public function keeps_filter_and_explain_in_sync_on_seeded_mixed_text(): void
    {
        $filter = Profanity::builder()
            ->dictionary('garden', ArrayDictionary::fromArray([
                'words' => ['сироп', 'корица'], 'roots' => ['чай'], 'phrases' => ['синий шалаш'],
            ]))
            ->rules('site', [
                ['pattern_type' => 'wildcard', 'pattern' => 'промо*код'],
                ['pattern_type' => 'regex', 'pattern' => 'лот[о0]'],
            ])
            ->allow(['чай*'])->except(['words' => ['корица']])->mask('●')->build();
        $random = new Randomizer(new Mt19937(20261203));
        $parts = ['🙂', 'İ', 'Cиpoп', 'сироп', 'синий Shалаш', 'СИНИЙшалаш', 'лот0', 'промо1код', 'чайник', 'корица', '*****', 'мёд', ''];
        $separators = [' ', '  ', '-', '/', "\t", '.', ''];

        for ($case = 0; $case < 400; $case++) {
            $text = '';
            for ($hunk = 0, $count = $random->getInt(1, 15); $hunk < $count; $hunk++) {
                $text .= $parts[$random->getInt(0, count($parts) - 1)].$separators[$random->getInt(0, count($separators) - 1)];
            }
            $report = $filter->explain($text);
            self::assertSame($filter->filter($text), $report->masked, $text);
            foreach ($report->hits as $hit) {
                self::assertSame($hit->original, mb_substr($text, $hit->position, $hit->length, 'UTF-8'));
            }
        }
    }
}
