<?php

namespace ApiMedia\Profanity\Tests;

use ApiMedia\Profanity\Contracts\ProfanityContract;
use ApiMedia\Profanity\Contracts\ProfanityFilterContract;
use ApiMedia\Profanity\Contracts\ProfanityNormalizerContract;
use ApiMedia\Profanity\Dictionaries\ArrayDictionary;
use ApiMedia\Profanity\Dictionaries\RussianDictionary;
use ApiMedia\Profanity\Exceptions\InvalidProfanityRule;
use ApiMedia\Profanity\Exceptions\ProfanityBuildFailed;
use ApiMedia\Profanity\Exceptions\ProfanityException;
use ApiMedia\Profanity\Exceptions\ProfanityMatchFailed;
use ApiMedia\Profanity\Profanity;
use ApiMedia\Profanity\ProfanityNormalizer;
use ApiMedia\Profanity\ProfanityPatternType;
use ApiMedia\Profanity\RuleValidator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ProfanityBuilderTest extends TestCase
{
    #[Test]
    public function distinguishes_a_shared_dictionary_preparation_failure_from_a_text_match_failure(): void
    {
        $limit = ini_set('pcre.backtrack_limit', '0');
        $jit = ini_set('pcre.jit', '0');

        try {
            $this->expectException(ProfanityBuildFailed::class);
            $this->expectExceptionMessage('Collapsing repeated characters: Backtrack limit exhausted');
            Profanity::builder()->rules('site', [['pattern_type' => 'exact', 'pattern' => 'лотос']])->build();
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
            ini_set('pcre.jit', $jit);
        }
    }

    #[Test]
    public function omits_offsets_from_regex_compilation_messages(): void
    {
        foreach (['(', '(?x)а # comment'] as $pattern) {
            $reason = RuleValidator::validate(['pattern_type' => 'regex', 'pattern' => $pattern]);
            $this->assertStringContainsString('missing closing parenthesis', $reason ?? '');
            $this->assertStringNotContainsString('offset', $reason ?? '');
        }
    }

    #[Test]
    public function explains_how_to_fix_excessive_regex_backtracking(): void
    {
        $reason = RuleValidator::validate(['pattern_type' => 'regex', 'pattern' => '(а+)+в']);

        $this->assertStringContainsString('too complex', $reason ?? '');
        $this->assertStringContainsString('catastrophic backtracking', $reason ?? '');
        $this->assertStringContainsString('.{0,N} instead of .*', $reason ?? '');
    }

    #[Test]
    public function accepts_enum_rule_types_through_validation_and_both_builders(): void
    {
        $rows = [
            ['pattern_type' => ProfanityPatternType::Exact, 'pattern' => 'лотос'],
            ['pattern_type' => ProfanityPatternType::Wildcard, 'pattern' => '*лог*'],
            ['pattern_type' => ProfanityPatternType::Regex, 'pattern' => 'с[о0]ва'],
            ['pattern_type' => ProfanityPatternType::Wildcard, 'pattern' => 'блог*', 'effect' => 'allow'],
        ];

        foreach ($rows as $row) {
            $this->assertNull(RuleValidator::validate($row));
        }

        $text = 'лотос блоггер налог с0ва';
        $expected = '***** блоггер ***** ****';
        $this->assertSame($expected, Profanity::builder()->rules('site', $rows)->build()->filter($text));
        $this->assertSame($expected, Profanity::fromRules($rows)->filter($text));
    }

    #[Test]
    public function passes_the_original_enum_rule_to_the_invalid_handler(): void
    {
        $row = ['id' => 17, 'pattern_type' => ProfanityPatternType::Regex, 'pattern' => '('];
        $reported = [];
        Profanity::fromRules([$row], static function (array $entry, string $reason, string $key) use (&$reported): void {
            $reported[] = [$entry, $reason, $key];
        });

        $this->assertSame([[$row, RuleValidator::validate($row), 'rules']], $reported);
        $this->assertStringContainsString('Compilation failed', $reported[0][1]);
    }

    #[Test]
    public function limits_patterns_to_one_thousand_utf8_characters(): void
    {
        foreach (['exact', 'wildcard', 'regex'] as $type) {
            $pattern = str_repeat('а', 999).($type === 'wildcard' ? '*' : 'б');
            $this->assertNull(RuleValidator::validate(['pattern_type' => $type, 'pattern' => $pattern]));
            $this->assertSame(
                'pattern must not exceed 1000 UTF-8 characters.',
                RuleValidator::validate(['pattern_type' => $type, 'pattern' => $pattern.'б']),
            );
        }
    }

    #[Test]
    public function skips_an_oversized_phrase_and_keeps_other_sources(): void
    {
        $phrase = trim(str_repeat('а ', 9000));
        $row = ['id' => 17, 'pattern_type' => 'exact', 'pattern' => $phrase];
        $reported = [];
        $report = static function (array $entry, string $reason, string $key) use (&$reported): void {
            $reported[] = [$entry, $key];
        };

        $filter = Profanity::builder()
            ->rules('rules', [$row, ['pattern_type' => 'exact', 'pattern' => 'синий луг']], $report)
            ->dictionary('site', ArrayDictionary::fromArray(['phrases' => [$phrase, 'белый снег']]), $report)
            ->build();

        $this->assertSame([
            [$row, 'rules'],
            [['pattern_type' => 'exact', 'pattern' => $phrase, 'kind' => 'phrases'], 'site'],
        ], $reported);
        $this->assertSame('********* **********', $filter->filter('синий луг белый снег'));
    }

    #[Test]
    public function throws_the_invalid_rule_for_an_oversized_phrase_without_a_handler(): void
    {
        $row = ['id' => 17, 'pattern_type' => 'exact', 'pattern' => trim(str_repeat('а ', 9000))];

        try {
            Profanity::builder()->rules('site', [$row])->build();
            $this->fail('Expected an invalid rule.');
        } catch (InvalidProfanityRule $error) {
            $this->assertSame($row, $error->entry);
            $this->assertSame('site', $error->dictionaryKey);
        }
    }

    #[Test]
    #[DataProvider('invalidNormalizerMaps')]
    public function rejects_invalid_normalizer_maps(array $map, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new ProfanityNormalizer(extraCharMap: $map);
    }

    public static function invalidNormalizerMaps(): iterable
    {
        yield 'non-character key' => [['оо' => ['8']], 'one UTF-8 character'];
        yield 'scalar aliases' => [['о' => '8'], 'non-empty list'];
        yield 'empty list' => [['о' => []], 'non-empty list'];
        yield 'associative list' => [['о' => ['eight' => '8']], 'non-empty list'];
        yield 'non-string alias' => [['о' => [8]], 'non-empty UTF-8 string'];
        yield 'empty alias' => [['о' => ['']], 'non-empty UTF-8 string'];
        yield 'invalid UTF-8 alias' => [['о' => ["\xff"]], 'non-empty UTF-8 string'];
    }

    #[Test]
    public function marks_normalization_methods_internal(): void
    {
        foreach (['normalize', 'normalizeCharsWithMap', 'normalizeCharsOnly'] as $name) {
            $method = new \ReflectionMethod(ProfanityNormalizer::class, $name);
            $this->assertStringContainsString('@internal', $method->getDocComment() ?: '');
        }
    }

    #[Test]
    public function exposes_the_public_filter_contract_and_rule_type(): void
    {
        foreach ([ProfanityContract::class, ProfanityPatternType::class] as $type) {
            $this->assertStringNotContainsString('@internal', (new \ReflectionClass($type))->getDocComment() ?: '');
        }
    }

    #[Test]
    public function exposes_final_filter_and_builder_with_the_named_dictionary_argument(): void
    {
        $filter = Profanity::builder()->dictionary(key: 'ru', dictionary: new RussianDictionary)->build();
        $this->assertInstanceOf(ProfanityContract::class, $filter);
        $this->assertTrue((new \ReflectionClass($filter))->isFinal());
        $this->assertTrue((new \ReflectionClass(Profanity::builder()))->isFinal());
    }

    #[Test]
    public function exposes_a_common_exception_marker(): void
    {
        $this->assertInstanceOf(ProfanityException::class, new InvalidProfanityRule([], 'invalid', 'site'));
        $this->assertInstanceOf(ProfanityException::class, new ProfanityMatchFailed('test', 'invalid', PREG_INTERNAL_ERROR));
    }

    #[Test]
    public function replaces_and_removes_rules_and_dictionaries_in_the_same_key_space(): void
    {
        $word = static fn (string $pattern): array => ['pattern_type' => 'exact', 'pattern' => $pattern];
        $builder = Profanity::builder()
            ->dictionary('site', ArrayDictionary::fromArray(['words' => ['кофе']]))
            ->rules('site', [$word('пирог')])
            ->rules('outside', [$word('кисель')]);
        $this->assertSame('кофе ***** ******', $builder->build()->filter('кофе пирог кисель'));

        $builder->rules('site', [$word('чай')]);
        $this->assertSame('пирог ***', $builder->build()->filter('пирог чай'));

        $builder->dictionary('site', ArrayDictionary::fromArray(['words' => ['кофе']]));
        $this->assertSame('**** чай ******', $builder->build()->filter('кофе чай кисель'));

        $builder->withoutDictionary('outside')->withoutDictionary('site');
        $this->assertSame('кофе чай кисель', $builder->build()->filter('кофе чай кисель'));
    }

    #[Test]
    public function reports_invalid_rows_intact_with_their_registration_key(): void
    {
        $invalid = ['id' => 17, 'pattern_type' => 'regex', 'pattern' => 'лот(', 'details' => ['x' => true]];
        $valid = ['id' => 18, 'pattern_type' => 'exact', 'pattern' => 'синий луг', 'kind' => 'words'];
        $reported = [];
        $filter = Profanity::builder()->rules('database', (static function () use ($valid, $invalid): iterable {
            yield $invalid;
            yield $valid;
        })(), static function (array $row, string $reason, string $key) use (&$reported): void {
            $reported[] = [$row, $key];
        })->build();

        $this->assertSame([[$invalid, 'database']], $reported);
        $this->assertNull(RuleValidator::validate($valid));
        $this->assertSame('*********', $filter->filter('синий луг'));
    }

    #[Test]
    #[DataProvider('paddedRules')]
    public function trims_literal_rules_before_matching_and_excluding(string $type, string $pattern, string $input, string $kind, string $canonical): void
    {
        $row = ['pattern_type' => $type, 'pattern' => $pattern];
        $builder = Profanity::builder()->rules('site', [$row]);
        $this->assertSame('*****', $builder->build()->filter($input));
        $this->assertSame($input, $builder->except([$kind => [$canonical]])->build()->filter($input));
    }

    public static function paddedRules(): iterable
    {
        yield 'leading space' => ['exact', ' сироп', 'сироп', 'words', 'сироп'];
        yield 'trailing space' => ['exact', 'сироп ', 'сироп', 'words', 'сироп'];
        yield 'trailing newline' => ['exact', "сироп\n", 'сироп', 'words', 'сироп'];
        yield 'wildcard' => ['wildcard', " сир*п\n", 'сироп', 'patterns', 'сир*п'];
    }

    #[Test]
    public function rejects_literal_rules_that_cannot_match_and_preserves_regex_spaces(): void
    {
        $invalid = [
            ['pattern_type' => 'exact', 'pattern' => 'сироп-'],
            ['pattern_type' => 'wildcard', 'pattern' => 'сир* оп'],
        ];
        foreach ($invalid as $row) {
            $this->assertStringContainsString('never match', RuleValidator::validate($row) ?? '');
        }

        $regex = ['pattern_type' => 'regex', 'pattern' => ' сироп '];
        $this->assertNull(RuleValidator::validate($regex));
        $this->assertSame('сироп', Profanity::fromRules([$regex])->filter('сироп'));
    }

    #[Test]
    public function preserves_the_builtin_dictionary_when_adding_exact_words_and_hyphenated_phrases(): void
    {
        $filter = Profanity::fromRules([
            ['pattern_type' => 'exact', 'pattern' => 'casino'],
            ['pattern_type' => 'exact', 'pattern' => 'click-here'],
            ['pattern_type' => 'exact', 'pattern' => 'себя'],
        ]);
        $this->assertSame('****** ********** себя *** ******', $filter->filter('casino click-here себя х*й хуёвый'));
    }

    #[Test]
    public function builtin_dictionary_data_passes_the_same_validation_as_custom_dictionaries(): void
    {
        $builtin = new RussianDictionary;
        $custom = ArrayDictionary::fromArray([
            'words' => $builtin->getWords(),
            'roots' => $builtin->getRoots(),
            'patterns' => $builtin->getPatterns(),
            'phrases' => $builtin->getPhrases(),
            'exceptions' => $builtin->getExceptions(),
        ]);
        $sample = 'х*й хуй хуёвый бляха муха ребята';
        $this->assertSame(
            Profanity::fromRules()->filter($sample),
            Profanity::builder()->dictionary('mirror', $custom)->build()->filter($sample),
        );
    }

    #[Test]
    public function validates_custom_dictionaries_derived_from_the_builtin_dictionary(): void
    {
        $dictionary = new class extends RussianDictionary
        {
            public function getPatterns(): array
            {
                return ['лот('];
            }
        };

        $this->expectException(InvalidProfanityRule::class);
        Profanity::builder()->dictionary('custom', $dictionary)->build();
    }

    #[Test]
    public function masks_phrases_from_a_large_dictionary(): void
    {
        $phrases = [];
        for ($i = 0; $i < 5000; $i++) {
            $phrases[] = 'метка'.$i.' '.str_repeat('длинная', $i % 9 + 1);
        }

        $long = str_repeat('мак', 40).' сад';
        array_push($phrases, $long, 'сад дом', 'дом мост');

        $filter = Profanity::builder()
            ->dictionary('phrases', ArrayDictionary::fromArray(['phrases' => $phrases]))
            ->build();

        $sample = array_intersect_key($phrases, array_flip(range(0, 4999, 97)));
        $sample[] = $phrases[4999];
        $text = implode(', ', $sample);

        $this->assertSame(str_repeat('*', mb_strlen($long)).' ********', $filter->filter($long.' дом мост'));
        $this->assertTrue($filter->contains($text));
        $this->assertSame(
            implode(', ', array_map(static fn (string $phrase): string => str_repeat('*', mb_strlen($phrase)), $sample)),
            $filter->filter($text),
        );
    }

    #[Test]
    public function matches_patterns_and_roots_from_large_dictionaries(): void
    {
        $patterns = [];
        $roots = [];
        for ($i = 10000; $i < 15000; $i++) {
            $patterns[] = '^рисунок'.$i.'[ая]$';
            $roots[] = 'цвет'.implode('я', str_split((string) $i)).'к';
        }

        $filter = Profanity::builder()
            ->dictionary('large', ArrayDictionary::fromArray(['patterns' => $patterns, 'roots' => $roots]))
            ->build();

        $this->assertSame('************* ************* **************** нейтрально', $filter->filter('рисунок10000а рисунок14999я цвет1я4я9я9я9кит нейтрально'));
    }

    #[Test]
    public function rejects_a_bad_regex_before_it_can_disable_builtin_patterns(): void
    {
        $this->assertSame('***', Profanity::fromRules()->filter('х*й'));

        try {
            $filter = Profanity::fromRules([['pattern_type' => 'regex', 'pattern' => 'лот(']]);
            $actual = $filter->filter('х*й');
        } catch (InvalidProfanityRule) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Invalid rule was accepted and the built-in pattern now returns: '.$actual);
    }

    #[Test]
    #[DataProvider('invalidRules')]
    public function validates_rules_without_emitting_warnings(array $rule): void
    {
        set_error_handler(static fn (int $level, string $message) => throw new \ErrorException($message));

        try {
            $this->assertNotEmpty(RuleValidator::validate($rule));
        } finally {
            restore_error_handler();
        }
    }

    public static function invalidRules(): iterable
    {
        yield 'unclosed group' => [['pattern_type' => 'regex', 'pattern' => 'лот(']];
        yield 'delimiter' => [['pattern_type' => 'regex', 'pattern' => 'лот/о']];
        yield 'escapes its group' => [['pattern_type' => 'regex', 'pattern' => 'a)|(b']];
        yield 'valid alone but unclosed when wrapped' => [['pattern_type' => 'regex', 'pattern' => '(?x)а # comment']];
        foreach (['ы*', '(?:)', 'a?'] as $pattern) {
            yield "empty match $pattern" => [['pattern_type' => 'regex', 'pattern' => $pattern]];
        }
        yield 'invalid UTF-8 wildcard' => [['pattern_type' => 'wildcard', 'pattern' => "\xff*"]];
        foreach (['block', 'allow'] as $effect) {
            foreach (['*', '**', 'а*', '@а*'] as $pattern) {
                yield "$effect wildcard $pattern" => [['pattern_type' => 'wildcard', 'pattern' => $pattern, 'effect' => $effect]];
            }
        }
        yield 'blank' => [['pattern_type' => 'exact', 'pattern' => '  ']];
        yield 'unknown type' => [['pattern_type' => 'glob', 'pattern' => 'слово']];
        yield 'unknown effect' => [['pattern_type' => 'exact', 'pattern' => 'слово', 'effect' => null]];
        yield 'regex allow' => [['pattern_type' => 'regex', 'pattern' => 'сл[о0]во', 'effect' => 'allow']];
        yield 'phrase allow' => [['pattern_type' => 'exact', 'pattern' => "два\u{00a0}слова", 'effect' => 'allow']];
        yield 'wildcard in exact allow' => [['pattern_type' => 'exact', 'pattern' => 'слово*', 'effect' => 'allow']];
    }

    #[Test]
    #[DataProvider('pathologicalRegexes')]
    public function rejects_regexes_that_exhaust_fixed_limits_on_their_own_literals(string $pattern): void
    {
        $limit = ini_set('pcre.backtrack_limit', (string) PHP_INT_MAX);
        try {
            $rule = ['pattern_type' => 'regex', 'pattern' => $pattern];
            $this->assertStringStartsWith('Regex execution failed: ', RuleValidator::validate($rule) ?? '');
            $this->assertSame((string) PHP_INT_MAX, ini_get('pcre.backtrack_limit'));

            ini_set('pcre.backtrack_limit', '100');
            $this->expectException(InvalidProfanityRule::class);
            Profanity::fromRules([$rule]);
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    public static function pathologicalRegexes(): iterable
    {
        yield 'nested repetition' => ['(а+)+в'];
        yield 'ambiguous alternatives' => ['(?:а|аа)+в'];
        yield 'duplicate alternative' => ['(а|а)*в'];
        yield 'repeated pair' => ['((?:аб)+)+в'];
    }

    #[Test]
    public function validates_ordinary_regexes_independently_of_the_caller_limits(): void
    {
        $limit = ini_set('pcre.backtrack_limit', '1');
        try {
            foreach (['лот[о0]', 'ху(й|я)', '(?=чай)', '^(ж{2}|чай)$'] as $pattern) {
                $this->assertNull(RuleValidator::validate(['pattern_type' => 'regex', 'pattern' => $pattern]));
            }
            $this->assertSame('1', ini_get('pcre.backtrack_limit'));
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    #[Test]
    public function accepts_valid_rule_shapes(): void
    {
        $this->assertNull(RuleValidator::validate(['pattern_type' => 'regex', 'pattern' => 'а\/б']));
        $this->assertNull(RuleValidator::validate(['pattern_type' => 'exact', 'pattern' => 'слово', 'effect' => 'allow']));
        $this->assertNull(RuleValidator::validate(['pattern_type' => 'wildcard', 'pattern' => 'слово*', 'effect' => 'allow']));
        $this->assertNull(RuleValidator::validate(['pattern_type' => 'wildcard', 'pattern' => 'а*2', 'effect' => 'allow']));
    }

    #[Test]
    public function isolates_pattern_groups_and_alternatives(): void
    {
        $filter = Profanity::fromRules([
            ['pattern_type' => 'regex', 'pattern' => '^(мёд|чай)$'],
            ['pattern_type' => 'regex', 'pattern' => '^(ко)\1$'],
        ]);

        $this->assertSame('***** *** **** чайник', $filter->filter('***** чай коко чайник'));
    }

    #[Test]
    public function reports_backtrack_limit_errors_on_the_text(): void
    {
        $jit = ini_set('pcre.jit', '0');
        $limit = ini_get('pcre.backtrack_limit');

        try {
            $filter = Profanity::fromRules([['pattern_type' => 'regex', 'pattern' => '^аё(а+)+[вг]$']]);

            $this->expectException(ProfanityMatchFailed::class);
            $this->expectExceptionMessage('Matching token patterns: Backtrack limit exhausted');
            $this->expectExceptionCode(PREG_BACKTRACK_LIMIT_ERROR);
            ini_set('pcre.backtrack_limit', '1000');
            $filter->contains('аё'.str_repeat('а', 100));
        } finally {
            ini_set('pcre.jit', $jit);
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    #[Test]
    #[DataProvider('runtimeFailingFragments')]
    public function skips_only_the_failing_regex_for_each_token(string $fragment, string $sameToken): void
    {
        $word = 'аё'.str_repeat('а', 100);
        $rule = ['id' => 17, 'pattern_type' => 'regex', 'pattern' => $fragment];
        $errors = [];
        $filter = Profanity::builder()
            ->dictionary('ru', new RussianDictionary)
            ->rules('rules', [$rule, ['pattern_type' => 'regex', 'pattern' => $sameToken]])
            ->onMatchError(static function (ProfanityMatchFailed $error) use (&$errors): void {
                $errors[] = [$error->rule, $error->token, $error->reason];
            })
            ->build();

        $this->assertSame(str_repeat('*', mb_strlen($word)).' ***', $filter->filter($word.' хуй'));
        $this->assertSame([[$rule, $word, 'Backtrack limit exhausted']], $errors);
    }

    public static function runtimeFailingFragments(): iterable
    {
        yield 'isolated fragment' => ['^аё(а+)+[вг]$', '^аё(б?|а{100})$'];
        yield 'combined expression' => ['^аёа+а+а+а+а+а+а+а+[вг]$', '^аёа{100}$'];
    }

    #[Test]
    public function reports_the_original_dictionary_fragment_and_preserves_a_nonmatching_token(): void
    {
        $fragment = '^аё(а+)+[вг]$';
        $token = 'аё'.str_repeat('а', 100);
        $errors = [];
        $filter = Profanity::builder()
            ->dictionary('site', ArrayDictionary::fromArray(['patterns' => [$fragment]]))
            ->onMatchError(static function (ProfanityMatchFailed $error) use (&$errors): void {
                $errors[] = [$error->rule, $error->token, $error->reason, $error->dictionaryKey];
            })
            ->build();

        $this->assertSame($token, $filter->filter($token));
        $this->assertSame([[$fragment, $token, 'Backtrack limit exhausted', 'site']], $errors);
    }

    #[Test]
    public function reports_a_failed_fragment_once_and_disables_it_for_the_filter_lifetime(): void
    {
        $fragment = '^(?=а{100}$|ав$)(а+)+[вг]$';
        $rule = ['id' => 17, 'pattern_type' => 'regex', 'pattern' => $fragment, 'meta' => ['x' => 1]];
        $word = str_repeat('а', 100);
        $errors = [];
        $builder = Profanity::builder()
            ->dictionary('ru', new RussianDictionary)
            ->rules('site', [$rule])
            ->dictionary('duplicate', ArrayDictionary::fromArray(['patterns' => [$fragment]]))
            ->onMatchError(static function (ProfanityMatchFailed $error) use (&$errors): void {
                $errors[] = $error;
            });
        $filter = $builder->build();
        $text = str_repeat($word.' ', 30);

        $this->assertSame($text.'*** ав', $filter->filter($text.'хуй ав'));
        $this->assertFalse($filter->contains($word.' ав'));
        $this->assertCount(1, $errors);
        $error = $errors[0];
        $this->assertSame($rule, $error->rule);
        $this->assertSame('site', $error->dictionaryKey);
        $this->assertSame($word, $error->token);
        $this->assertSame('Matching token patterns', $error->operation);
        $this->assertSame('Backtrack limit exhausted', $error->reason);
        $this->assertSame(PREG_BACKTRACK_LIMIT_ERROR, $error->getCode());
        $this->assertSame(PREG_BACKTRACK_LIMIT_ERROR, $error->pcreCode);

        $this->assertTrue($builder->build()->contains('ав'));
    }

    #[Test]
    public function filters_the_text_after_scrubbing_invalid_utf8(): void
    {
        $this->assertSame('*** ?', Profanity::fromRules()->filter("хуй \xff"));
    }

    #[Test]
    public function contains_only_reports_profanity_in_the_scrubbed_text(): void
    {
        $filter = Profanity::fromRules();

        $this->assertTrue($filter->contains("хуй \xff"));
        $this->assertFalse($filter->contains("обычный \xff текст"));
    }

    #[Test]
    public function skips_pattern_matching_only_beyond_256_characters(): void
    {
        $filter = Profanity::fromRules([
            ['pattern_type' => 'regex', 'pattern' => '^я+$'],
            ['pattern_type' => 'exact', 'pattern' => str_repeat('м', 257)],
        ]);
        $atLimit = str_repeat('я', 256);
        $overLimit = $atLimit.'я';
        $longRoot = str_repeat('я', 257).'хуйн';

        $this->assertSame(
            str_repeat('*', 256).' '.$overLimit.' '.str_repeat('*', 261).' '.str_repeat('*', 257),
            $filter->filter($atLimit.' '.$overLimit.' '.$longRoot.' '.str_repeat('м', 257)),
        );
    }

    #[Test]
    public function builds_from_named_dictionaries_without_implicitly_loading_russian(): void
    {
        $site = ArrayDictionary::fromArray(['words' => ['лотос']]);
        $builder = Profanity::builder()->dictionary('site', $site);

        $this->assertSame('***** хуй', $builder->build()->filter('лотос хуй'));
        $this->assertSame('***** ***', $builder->dictionary('ru', new RussianDictionary)->build()->filter('лотос хуй'));
        $this->assertSame('лотос ***', $builder->withoutDictionary('site')->build()->filter('лотос хуй'));
        $this->assertSame('лотос хуй', $builder->withoutDictionary('ru')->build()->filter('лотос хуй'));
    }

    #[Test]
    public function supports_dictionary_files_and_rejects_unknown_dictionary_fields(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'profanity-');

        try {
            file_put_contents($path, "<?php return ['words' => ['лотос']];");
            $dictionary = ArrayDictionary::fromFile($path);
            $this->assertSame('*****', Profanity::builder()->dictionary('site', $dictionary)->build()->filter('лотос'));

            file_put_contents($path, "<?php return ['word' => ['лотос']];");
            $this->expectException(InvalidArgumentException::class);
            ArrayDictionary::fromFile($path);
        } finally {
            unlink($path);
        }
    }

    #[Test]
    public function normalizes_dictionary_roots_before_comparing_them_to_tokens(): void
    {
        $filter = Profanity::builder()->dictionary('site', ArrayDictionary::fromArray([
            'roots' => ['Пиар', 'мёдов'],
        ]))->build();

        $this->assertSame('******* *******', $filter->filter('пиарщик медовый'));
    }

    #[Test]
    #[DataProvider('invalidDictionaryEntries')]
    public function validates_dictionary_entries_according_to_their_kind(string $kind, string $pattern): void
    {
        $this->expectException(InvalidProfanityRule::class);
        Profanity::builder()->dictionary('site', ArrayDictionary::fromArray([$kind => [$pattern]]))->build();
    }

    public static function invalidDictionaryEntries(): iterable
    {
        yield 'word with space' => ['words', 'два слова'];
        yield 'word with hyphen' => ['words', 'два-слова'];
        yield 'phrase without separator' => ['phrases', 'слово'];
        yield 'phrase with only one word' => ['phrases', 'слово-'];
    }

    #[Test]
    public function subtracts_all_record_kinds_from_the_union_independent_of_registration_order(): void
    {
        $first = ArrayDictionary::fromArray([
            'words' => ['лотос', 'чиж'],
            'roots' => ['чай'],
            'patterns' => ['м[её]д'],
            'phrases' => ['тихий луг'],
            'exceptions' => ['чиж'],
        ]);
        $second = ArrayDictionary::fromArray(['words' => ['лотос', 'пирог'], 'exceptions' => ['чиж']]);

        $except = [
            'words' => ['лотос'],
            'roots' => ['чай'],
            'patterns' => ['м[её]д'],
            'phrases' => ['тихий луг'],
            'exceptions' => ['чиж'],
        ];
        $input = 'лотос чиж чайник мёд тихий луг пирог';
        $expected = 'лотос *** чайник мёд тихий луг *****';

        foreach ([['a' => $first, 'b' => $second], ['b' => $second, 'a' => $first]] as $dictionaries) {
            $builder = Profanity::builder()->except($except);

            foreach ($dictionaries as $key => $dictionary) {
                $builder->dictionary($key, $dictionary);
            }

            $this->assertSame($expected, $builder->build()->filter($input));
        }
    }

    #[Test]
    public function subtracts_words_roots_phrases_and_exceptions_without_regard_to_case(): void
    {
        $filter = Profanity::builder()
            ->dictionary('site', ArrayDictionary::fromArray([
                'words' => ['Клевер', 'чиж'],
                'roots' => ['чай'],
                'phrases' => ['Тихий луг'],
                'exceptions' => ['Чиж'],
            ]))
            ->rules('rules', [['pattern_type' => 'exact', 'pattern' => 'Лотос']])
            ->except([
                'words' => ['клевер', 'Лотос'],
                'roots' => ['ЧАЙ'],
                'phrases' => ['тихий луг'],
                'exceptions' => ['чиж'],
            ])
            ->build();

        $this->assertSame('лотос клевер чайник тихий луг ***', $filter->filter('лотос клевер чайник тихий луг чиж'));
    }

    #[Test]
    public function block_wildcards_with_three_to_seven_stars_match_without_pcre_backtracking(): void
    {
        $started = hrtime(true);

        foreach (range(3, 7) as $stars) {
            $filter = Profanity::builder()->rules('rules', [
                ['pattern_type' => 'wildcard', 'pattern' => 'х'.str_repeat('*у', $stars - 1).'*й'],
            ])->build();

            foreach ([100, 256] as $length) {
                $token = str_repeat('ху', intdiv($length, 2));
                $this->assertSame($token, $filter->filter($token));
            }

            $this->assertSame('суп ***************', $filter->filter('суп префиксхуУууууй'));
        }

        $this->assertLessThan(0.5, (hrtime(true) - $started) / 1e9);
    }

    #[Test]
    public function block_wildcards_match_substrings_and_allow_wildcards_match_entire_tokens(): void
    {
        $filter = Profanity::builder()
            ->rules('rules', [['pattern_type' => 'wildcard', 'pattern' => 'ко**т']])
            ->allow(['ко*т'])
            ->build();

        $this->assertSame('КОТ **** ****** кот', $filter->filter('КОТ скот котята кот'));
    }

    #[Test]
    public function literal_wildcard_prefilters_preserve_unicode_case_and_segment_order(): void
    {
        $filter = Profanity::fromRules([
            ['pattern_type' => 'wildcard', 'pattern' => '*KОД*'],
            ['pattern_type' => 'wildcard', 'pattern' => 'тихий*угол'],
            ['pattern_type' => 'wildcard', 'pattern' => 'луг*луговой'],
        ]);

        $this->assertSame('***** ********** уголтихий луговой **********', $filter->filter('xkодx тихийXугол уголтихий луговой луглуговой'));
    }

    #[Test]
    public function subtracts_wildcards_using_the_original_pattern(): void
    {
        $wildcard = ['pattern_type' => 'wildcard', 'pattern' => 'лот*'];
        $filter = Profanity::builder()->rules('rules', [$wildcard])->except(['patterns' => ['лот*']])->build();

        $this->assertSame('лотос', $filter->filter('лотос'));
    }

    #[Test]
    public function keeps_a_wildcard_when_except_removes_an_equivalent_regex(): void
    {
        $filter = Profanity::builder()->rules('rules', [
            ['pattern_type' => 'wildcard', 'pattern' => 'лот*'],
            ['pattern_type' => 'regex', 'pattern' => 'лот.*'],
        ])->except(['patterns' => ['лот.*']])->build();

        $this->assertSame('*****', $filter->filter('лотос'));
    }

    #[Test]
    public function applies_word_pattern_and_root_filters_with_the_default_mask(): void
    {
        $filter = Profanity::builder()->dictionary('site', ArrayDictionary::fromArray([
            'words' => ['лотос'],
            'patterns' => ['д[о0]м'],
            'roots' => ['чай'],
        ]))->build();

        $this->assertSame('***** *** ******', $filter->filter('лотос д0м чайник'));
    }

    #[Test]
    public function exposes_only_the_required_method_on_the_validator(): void
    {
        $validator = new \ReflectionClass(RuleValidator::class);
        $this->assertSame(['validate'], array_column($validator->getMethods(\ReflectionMethod::IS_PUBLIC), 'name'));
    }

    #[Test]
    public function exposes_only_the_required_methods_on_the_normalizer_contract(): void
    {
        $normalizer = new \ReflectionClass(ProfanityNormalizerContract::class);
        $this->assertFalse($normalizer->hasMethod('normalizeWithMap'));
    }

    #[Test]
    public function exposes_only_the_required_method_on_the_internal_filter_contract(): void
    {
        $filter = new \ReflectionClass(ProfanityFilterContract::class);
        $this->assertSame(['check'], array_column($filter->getMethods(), 'name'));
        $this->assertSame('string', (string) $filter->getMethod('check')->getParameters()[0]->getType());
    }

    #[Test]
    public function configures_the_maximum_pattern_token_length(): void
    {
        $filter = Profanity::builder()
            ->rules('rules', [['pattern_type' => 'regex', 'pattern' => '^я+$']])
            ->maxPatternTokenLength(3)
            ->build();

        $this->assertSame('*** яяяя', $filter->filter('яяя яяяя'));
    }

    #[Test]
    public function offers_skip_policy_in_from_rules_without_losing_valid_or_builtin_patterns(): void
    {
        $invalid = ['id' => 17, 'pattern_type' => 'regex', 'pattern' => 'лот('];
        $skipped = [];
        $filter = Profanity::fromRules(
            [$invalid, ['pattern_type' => 'regex', 'pattern' => 'лот[о0]']],
            onInvalid: static function (array $entry, string $reason, string $key) use (&$skipped): void {
                $skipped[] = [$entry, $reason, $key];
            },
        );

        $this->assertSame('*** ****', $filter->filter('х*й лот0'));
        $this->assertCount(1, $skipped);
        $this->assertSame($invalid, $skipped[0][0]);
        $this->assertNotEmpty($skipped[0][1]);
        $this->assertSame('rules', $skipped[0][2]);
    }

    #[Test]
    public function chooses_invalid_entry_policy_for_each_dictionary_and_rule_batch(): void
    {
        $invalid = ArrayDictionary::fromArray(['patterns' => ['лот('], 'words' => ['чай']]);
        $valid = new RussianDictionary;
        $skippedKeys = [];
        $skip = static function (array $entry, string $reason, string $key) use (&$skippedKeys): void {
            $skippedKeys[] = $key;
        };
        $builder = Profanity::builder()
            ->dictionary('ru', $valid)
            ->dictionary('database', $invalid, $skip)
            ->rules('rules', [['pattern_type' => 'exact', 'pattern' => ' ']], $skip);

        $this->assertSame('*** ***', $builder->build()->filter('чай х*й'));
        $this->assertSame(['database', 'rules'], $skippedKeys);

        $this->expectException(InvalidProfanityRule::class);
        $this->expectExceptionMessage('config');
        $builder->dictionary('config', $invalid)->build();
    }

    #[Test]
    public function applies_the_skip_policy_to_each_allow_batch(): void
    {
        $skipped = [];
        $filter = Profanity::builder()
            ->dictionary('site', ArrayDictionary::fromArray(['roots' => ['чай', 'пирог']]))
            ->allow(['а*', null, 'чай*'], onInvalid: static function (array $entry, string $reason, string $key) use (&$skipped): void {
                $skipped[] = [$entry['pattern'], $reason !== '', $key];
            })
            ->allow(['пирог'])
            ->build();

        $this->assertSame('чайник пирог *****', $filter->filter('чайник пирог кочай'));
        $this->assertSame([['а*', true, 'allow'], [null, true, 'allow']], $skipped);
    }

    #[Test]
    public function skips_malformed_iterable_records_with_a_diagnostic(): void
    {
        $skipped = [];
        $filter = Profanity::fromRules([null], onInvalid: static function (array $entry) use (&$skipped): void {
            $skipped[] = $entry;
        });

        $this->assertSame([['entry' => null]], $skipped);
        $this->assertSame('***', $filter->filter('х*й'));
    }

    #[Test]
    public function allow_beats_builtin_and_custom_token_blocks_without_removing_phrases(): void
    {
        $filter = Profanity::builder()
            ->dictionary('ru', new RussianDictionary)
            ->dictionary('custom', ArrayDictionary::fromArray([
                'words' => ['чайник', 'супница', 'мёд'],
                'patterns' => ['чай'],
                'phrases' => ['тихий луг'],
            ]))
            ->allow(['хуйня', 'х*й', 'чай*', 'тихий', 'луг'])
            ->rules('rules', [
                ['pattern_type' => 'exact', 'pattern' => 'мёд', 'effect' => 'allow'],
                ['pattern_type' => 'wildcard', 'pattern' => 'суп*', 'effect' => 'allow'],
            ])
            ->build();

        $this->assertSame(
            'хуйня х@й ЧАЙник ******* супница суп!хуй мёд *********',
            $filter->filter('хуйня х@й ЧАЙник кочайка супница суп!хуй мёд тихий луг'),
        );
    }

    #[Test]
    public function exact_allows_ignore_attached_token_symbols_and_normalize_case_and_yo(): void
    {
        $filter = Profanity::builder()
            ->dictionary('site', ArrayDictionary::fromArray(['roots' => ['хуй', 'мед']]))
            ->allow(['страхуй', 'мёд'])
            ->build();

        $input = 'Страхуй! страхуй страхуй!!! @#%$*МЁД! хуй';

        $this->assertSame('Страхуй! страхуй страхуй!!! @#%$*МЁД! ***', $filter->filter($input));
    }

    #[Test]
    public function matches_wildcard_allows_without_a_pcre_backtrack_limit(): void
    {
        $filter = Profanity::builder()
            ->dictionary('site', ArrayDictionary::fromArray(['roots' => ['аб', 'бв']]))
            ->allow(['а*б*в'])
            ->build();
        $longToken = str_repeat('аб', 1500);
        $input = 'АБВ а!б@в а**б***в '.$longToken.' бв';

        $this->assertSame('АБВ а!б@в а**б***в '.str_repeat('*', 3000).' **', $filter->filter($input));
    }

    #[Test]
    public function treats_dictionary_exceptions_as_token_allows_with_dictionary_validation(): void
    {
        $filter = Profanity::builder()->dictionary('site', ArrayDictionary::fromArray([
            'roots' => ['чай'],
            'exceptions' => ['чай*'],
        ]))->build();
        $this->assertSame('чайник *******', $filter->filter('чайник кочайка'));

        $this->expectException(InvalidProfanityRule::class);
        Profanity::builder()->dictionary('site', ArrayDictionary::fromArray([
            'exceptions' => ['тихий луг'],
        ]))->build();
    }

    #[Test]
    public function extends_the_builtin_normalizer_for_words_roots_phrases_and_exact_allows(): void
    {
        $filter = Profanity::builder()
            ->normalizer(new ProfanityNormalizer(extraCharMap: ['о' => ['8', 'oo']]))
            ->dictionary('site', ArrayDictionary::fromArray([
                'words' => ['лотос', 'мох'],
                'roots' => ['кофе'],
                'phrases' => ['тихий лотос'],
            ]))
            ->allow(['м8х'])
            ->build();

        $this->assertSame('***** ******** мох ************', $filter->filter('л8тос кофейник мох тихий лooтос'));
    }

    #[Test]
    public function can_replace_the_builtin_character_map_without_affecting_other_filters(): void
    {
        $dictionary = ArrayDictionary::fromArray(['words' => ['лотос']]);
        $custom = Profanity::builder()
            ->normalizer(new ProfanityNormalizer(extraCharMap: ['о' => ['8']], replaceBuiltInMap: true))
            ->dictionary('site', $dictionary)
            ->build();
        $default = Profanity::builder()->dictionary('site', $dictionary)->build();

        $this->assertSame('***** лот0с', $custom->filter('л8тос лот0с'));
        $this->assertSame('л8тос *****', $default->filter('л8тос лот0с'));
        $this->assertTrue((new \ReflectionClass(ProfanityNormalizer::class))->isFinal());
        $this->assertStringContainsString('@internal', (new \ReflectionClass(ProfanityNormalizerContract::class))->getDocComment() ?: '');
    }

    #[Test]
    public function replaces_an_existing_alias_when_the_custom_map_defines_it(): void
    {
        $filter = Profanity::builder()
            ->normalizer(new ProfanityNormalizer(extraCharMap: ['у' => ['0']]))
            ->dictionary('site', ArrayDictionary::fromArray(['words' => ['лук']]))
            ->build();

        $this->assertSame('*** лок', $filter->filter('л0к лок'));
    }

    #[Test]
    public function rejects_a_callable_name_as_a_mask(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Profanity::builder()->mask('strtoupper');
    }

    #[Test]
    public function masks_original_phrase_and_token_lengths_with_a_unicode_symbol(): void
    {
        $filter = Profanity::builder()->rules('rules', [
            ['pattern_type' => 'exact', 'pattern' => 'синий шалаш'],
            ['pattern_type' => 'exact', 'pattern' => 'лотос'],
        ])->mask('🟣')->build();

        $this->assertSame(
            '🌿 🟣🟣🟣🟣🟣🟣🟣🟣🟣🟣🟣🟣! 🟣🟣🟣🟣🟣.',
            $filter->filter('🌿 синий Shалаш! ЛОТОС.'),
        );
    }

    #[Test]
    public function gives_the_mask_callback_original_spans_and_never_filters_its_output(): void
    {
        $originals = [];
        $filter = Profanity::builder()->rules('rules', [
            ['pattern_type' => 'exact', 'pattern' => 'синий шалаш'],
            ['pattern_type' => 'exact', 'pattern' => 'лотос'],
        ])->mask(static function (string $original) use (&$originals): string {
            $originals[] = $original;

            return $original === 'ЛОТОС' ? '' : 'лотос';
        })->build();

        $this->assertSame('лотос! .', $filter->filter('синий Shалаш! ЛОТОС.'));
        $this->assertSame(['синий Shалаш', 'ЛОТОС'], $originals);
    }

    #[Test]
    public function contains_detects_matches_independently_of_the_mask_callback(): void
    {
        $calls = 0;
        $filter = Profanity::builder()
            ->rules('rules', [['pattern_type' => 'exact', 'pattern' => 'лотос']])
            ->mask(static function (string $original) use (&$calls): string {
                $calls++;

                return $original;
            })
            ->build();

        $this->assertTrue($filter->contains('лотос'));
        $this->assertSame(0, $calls);
        $this->assertSame('лотос', $filter->filter('лотос'));
        $this->assertSame(1, $calls);
    }

    #[Test]
    public function can_block_zero_as_text_or_as_a_token(): void
    {
        $filter = Profanity::fromRules([['pattern_type' => 'exact', 'pattern' => '0']]);

        $this->assertSame('*', $filter->filter('0'));
        $this->assertSame('мой *.', $filter->filter('мой 0.'));
    }

    #[Test]
    public function masks_an_exact_phrase_defined_with_unicode_whitespace(): void
    {
        $filter = Profanity::fromRules([['pattern_type' => 'exact', 'pattern' => "синий\u{00a0}луг"]]);

        $this->assertSame('*********', $filter->filter('синий луг'));
    }

    #[Test]
    public function accumulates_exclusions_by_value_across_calls(): void
    {
        $filter = Profanity::builder()
            ->dictionary('site', ArrayDictionary::fromArray(['words' => ['лотос', 'чай', 'пирог']]))
            ->except(['words' => ['selection' => 'лотос']])
            ->except(['words' => ['selection' => 'чай']])
            ->build();

        $this->assertSame('лотос чай *****', $filter->filter('лотос чай пирог'));
    }

    #[Test]
    #[DataProvider('memoizedRegexes')]
    public function validates_each_regex_once_per_process(string $pattern, bool $valid): void
    {
        $entry = ['pattern_type' => 'regex', 'pattern' => $pattern];
        $reason = RuleValidator::validate($entry);
        $this->assertSame($valid, $reason === null);

        preg_match('/./u', "\xff");
        $this->assertSame(PREG_BAD_UTF8_ERROR, preg_last_error());
        $this->assertSame($reason, RuleValidator::validate($entry + ['id' => 17]));
        $this->assertSame(PREG_BAD_UTF8_ERROR, preg_last_error());
    }

    public static function memoizedRegexes(): iterable
    {
        yield 'valid' => ['кофе[её]', true];
        yield 'invalid' => ['кисель(', false];
    }

    #[Test]
    public function validates_the_same_pattern_independently_for_each_type_and_effect(): void
    {
        $regex = ['pattern_type' => 'regex', 'pattern' => 'зелёный'];
        $this->assertNull(RuleValidator::validate($regex));
        $this->assertNotNull(RuleValidator::validate($regex + ['effect' => 'allow']));

        $this->assertNull(RuleValidator::validate(['pattern_type' => 'exact', 'pattern' => 'а*']));
        $this->assertNotNull(RuleValidator::validate(['pattern_type' => 'wildcard', 'pattern' => 'а*']));

        $word = ['pattern_type' => 'exact', 'pattern' => 'зелёный чай'];
        $this->assertNull(RuleValidator::validate($word));
        $this->assertNull(RuleValidator::validate($word + ['kind' => 'words']));
    }

    #[Test]
    public function limits_wildcard_allows_but_not_exact_allows_by_token_length(): void
    {
        $filter = Profanity::builder()
            ->dictionary('site', ArrayDictionary::fromArray(['roots' => ['чай']]))
            ->maxPatternTokenLength(3)
            ->allow(['ча*', 'чайница'])
            ->build();

        $this->assertSame('чай ******* чайница', $filter->filter('чай чайники чайница'));
    }

    #[Test]
    public function excludes_yo_variants_and_phrases_with_equivalent_separators(): void
    {
        $filter = Profanity::builder()
            ->dictionary('site', ArrayDictionary::fromArray([
                'words' => ['хуёвый'],
                'phrases' => ['Бляха-Муха'],
            ]))
            ->except(['words' => ['хуевый'], 'phrases' => ['бляха муха']])
            ->build();

        $this->assertSame('хуёвый бляха-муха', $filter->filter('хуёвый бляха-муха'));
    }

    #[Test]
    #[DataProvider('invalidMaskInputs')]
    public function rejects_a_non_string_mask_result(string $input): void
    {
        $filter = Profanity::builder()
            ->rules('rules', [['pattern_type' => 'exact', 'pattern' => $input]])
            ->mask(static fn (string $span): int => 123)
            ->build();

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The mask must return a string');
        $filter->filter($input);
    }

    public static function invalidMaskInputs(): iterable
    {
        yield 'word' => ['лотос'];
        yield 'phrase' => ['синий луг'];
    }

    #[Test]
    public function reports_a_regex_compilation_reason_without_the_php_function_prefix(): void
    {
        $reason = RuleValidator::validate(['pattern_type' => 'regex', 'pattern' => 'лот(']);

        $this->assertStringContainsString('Compilation failed', $reason ?? '');
        $this->assertStringNotContainsString('preg_match(): ', $reason ?? '');
    }

    #[Test]
    public function includes_the_operation_and_original_fragment_in_match_errors(): void
    {
        $fragment = '^аё(а+)+[вг]$';
        $row = ['id' => 17, 'pattern_type' => ProfanityPatternType::Regex, 'pattern' => $fragment];
        $filter = Profanity::fromRules([$row]);

        try {
            $filter->filter('аё'.str_repeat('а', 100));
            $this->fail('Expected a match error.');
        } catch (ProfanityMatchFailed $error) {
            $this->assertSame('Matching token patterns', $error->operation);
            $this->assertSame($row, $error->rule);
            $this->assertSame('Backtrack limit exhausted', $error->reason);
        }
    }

    #[Test]
    public function filters_matches_of_zero_width_regexes_that_require_nonempty_input(): void
    {
        $filter = Profanity::builder()->rules('rules', [
            ['pattern_type' => 'regex', 'pattern' => '(?=ж)'],
            ['pattern_type' => 'regex', 'pattern' => '(?=чай)'],
        ])->build();

        $this->assertSame('**** *** кофе', $filter->filter('ёжик чай кофе'));
    }

    #[Test]
    public function validates_compilation_separately_from_execution(): void
    {
        $entry = ['pattern_type' => 'regex', 'pattern' => '(?R)|чай'];

        $reason = RuleValidator::validate($entry);
        $this->assertStringStartsWith('Regex execution failed: ', $reason ?? '');

        $this->expectException(InvalidProfanityRule::class);
        $this->expectExceptionMessage($reason);
        Profanity::fromRules([$entry]);
    }
}
