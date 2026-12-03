<?php

namespace ApiMedia\Profanity\Tests;

use ApiMedia\Profanity\Profanity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ProfanityTest extends TestCase
{
    private Profanity $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = Profanity::fromRules();
    }

    #[Test]
    public function extends_the_builtin_dictionary_with_project_rules(): void
    {
        $rules = static function (): iterable {
            yield ['pattern_type' => 'exact', 'pattern' => 'сироп'];
            yield ['pattern_type' => 'exact', 'pattern' => 'синий луг'];
            yield ['pattern_type' => 'wildcard', 'pattern' => 'промокод*'];
            yield ['pattern_type' => 'regex', 'pattern' => 'лот[о0]'];
        };

        $filter = Profanity::fromRules($rules());
        $this->assertSame('мой *****.', $filter->filter('мой сироп.'));
        $this->assertSame('мой сироп!', $filter->filter('мой сироп!'));
        $this->assertTrue($filter->contains('синий луг'));
        $this->assertSame('**********', $filter->filter('промокод42'));
        $this->assertSame('****', $filter->filter('лот0'));
        $this->assertSame('***', $filter->filter('хуй'));
    }

    protected function assertPasses(string|array $text): void
    {
        foreach ((array) $text as $value) {
            $this->assertEquals($value, $this->service->filter($value));
            $this->assertSame($this->service->filter($value), $this->service->explain($value)->masked);
        }
    }

    protected function assertProhibited(string|array $text): void
    {
        foreach ((array) $text as $value) {
            $this->assertNotEquals($value, $this->service->filter($value));
            $this->assertSame($this->service->filter($value), $this->service->explain($value)->masked);
        }
    }

    #[Test]
    public function filter_replaces_profanity_with_asterisks(): void
    {
        $this->assertEquals('***', $this->service->filter('хуй'));
        $this->assertEquals('это *****', $this->service->filter('это хуйня'));
        $this->assertEquals('****** случился', $this->service->filter('пиздец случился'));
        $this->assertEquals('***** вас всех', $this->service->filter('ебать вас всех'));
        $this->assertEquals('*****, это так', $this->service->filter('блять, это так'));
    }

    #[Test]
    public function filter_does_not_replace_words_containing_profanity(): void
    {
        $this->assertEquals('застрахуй', $this->service->filter('застрахуй'));
        $this->assertEquals('застрахуйся', $this->service->filter('застрахуйся'));
    }

    #[Test]
    public function filter_does_not_replace_exceptions(): void
    {
        $this->assertEquals('себя', $this->service->filter('себя'));
        $this->assertEquals('себе', $this->service->filter('себе'));
        $this->assertEquals('тебя', $this->service->filter('тебя'));
        $this->assertEquals('тебе', $this->service->filter('тебе'));
        $this->assertEquals('ребенок', $this->service->filter('ребенок'));
        $this->assertEquals('ребята', $this->service->filter('ребята'));
    }

    #[Test]
    public function filter_normalizes_visual_homoglyphs(): void
    {
        $this->assertEquals('***', $this->service->filter('xyй'));
        $this->assertEquals('***', $this->service->filter('хyй'));
    }

    #[Test]
    public function contains_detects_profanity_in_text(): void
    {
        $this->assertTrue($this->service->contains('это хуйня'));
        $this->assertFalse($this->service->contains('застрахуй'));
        $this->assertFalse($this->service->contains('себя'));
    }

    #[Test]
    public function handles_empty_text(): void
    {
        $this->assertEquals('', $this->service->filter(''));
        $this->assertFalse($this->service->contains(''));
    }

    #[Test]
    public function handles_text_without_profanity(): void
    {
        $text = 'Это обычный текст без мата';
        $this->assertEquals($text, $this->service->filter($text));
        $this->assertFalse($this->service->contains($text));
    }

    #[Test]
    public function preserves_case_in_output(): void
    {
        $this->assertEquals('***', $this->service->filter('ХУЙ'));
        $this->assertEquals('***', $this->service->filter('Хуй'));
    }

    #[Test]
    public function handles_base_text()
    {
        $original = 'Я не понимаю, какого хуя происходит в этой системе. Вчера всё работало, а сегодня опять пиздит логика и выдаёт какие-то ебанутые ошибки. Мы уже заебались это чинить, потому что каждый раз вылезает новая хуйня. Этот модуль запиздился окончательно, и теперь всё блятское API просто лежит.';
        $expected = 'Я не понимаю, какого *** происходит в этой системе. Вчера всё работало, а сегодня опять ****** логика и выдаёт какие-то ******** ошибки. Мы уже ********* это чинить, потому что каждый раз вылезает новая *****. Этот модуль ********** окончательно, и теперь всё ******** API просто лежит.';

        $this->assertEquals($expected, $this->service->filter($original));
    }

    #[Test]
    public function handles_combined_text()
    {
        $original = 'Privet хуй, пизда, ДжиguRD4';
        $expected = 'Privet ***, *****, ДжиguRD4';

        $this->assertEquals($expected, $this->service->filter($original));
    }

    #[Test]
    public function handles_false_positives_correctly()
    {
        // хуй
        $this->assertPasses([
            'подстрахуйте',
            'страхуй',
            'страхуем',
            'страхует',
            'страхуешь',
            'страхую',
            'страхующий',
            'страхующая',
            'страхующие',
            'страхуясь',
            'страхуясь',
            'страхуйтесь',
            'страхующийся',
            'страхуемый',
            'перестрахуй',
            'перестрахуем',
            'перестрахует',
            'перестрахуешь',
            'перестрахую',
            'перестрахуйся',
            'перестрахуйтесь',
        ]);

        // пизд-/ пезд-
        $this->assertPasses([
            'пизанский',
            'пизанская',
            'пизанской',
            'пизанскую',
            'пизане',
            'Пиза',
            'пизанец',
            'пизанцы',
        ]);

        // бля-
        $this->assertPasses([
            'корабля',
            'корабле',
            'кораблей',
            'кораблю',
            'кораблям',
            'кораблями',
            'кораблях',

            'рубля',
            'рубле',
            'рублей',
            'рублю',
            'рублям',
            'рублями',
            'рублях',

            'сабля',
            'саблей',
            'саблю',
            'саблям',
            'саблями',
            'саблях',

            'грабля',
            'граблей',
            'граблям',
            'граблями',
            'граблях',
        ]);

        // еб- / ёб-
        $this->assertPasses([
            'учеба',
            'учебе',
            'учебой',
            'учебу',
            'учебы',

            'учебный',
            'учебная',
            'учебное',
            'учебные',
            'учебным',
            'учебными',
            'учебных',

            'учебник',
            'учебники',
            'учебников',
            'учебникам',
            'учебниками',
            'учебниках',

            'учебница',
            'учебницы',
            'учебницу',
            'учебницей',

            'требовать',
            'требует',
            'требую',
            'требуем',
            'требуешь',
            'требуете',
            'требовал',
            'требовала',
            'требовали',

            'востребовать',
            'истребовать',
            'истребление',

            'пренебречь',
            'пренебрегать',
            'пренебрежение',
        ]);
    }

    #[Test]
    public function handles_prohibited_words_correctly()
    {
        // хуй

        // пизд- / пезд-

        // бля-
        $this->assertProhibited([
            'бля',
            'блять',
            'блядь',
            'блят',
            // 'бляха', // само по себе не является матом

            'блядина',
            'бляди',
            'блядин',
            'блядину',
            'блядине',
            'блядиной',

            'блядун',
            'блядуны',
            'блядунья',

            'блядский',
            'блядская',
            'блядское',
            'блядские',
            'блядство',

            'блядовать',
            'блядую',
            'блядует',
            'блядовал',

            'блятский',
            'блятство',
        ]);

        // еб- / еб-
        $this->assertProhibited([
            'ебать',
            'ебал',
            'ебала',
            'ебали',
            'ебало',
            'ебаный',
            'ебаная',
            'ебаное',
            'ебаные',
            'ебаных',
            'ебаным',
            'ебаным',
            'ебаного',

            'ебнуть',
            'ебнул',
            'ебнула',
            'ебнули',
            'ебнуть',

            'ебется',
            'ебусь',
            'ебешь',
            'ебете',
            'ебут',

            'ебучий',
            'ебучая',
            'ебучее',
            'ебучие',
            'ебучих',

            'ебануть',
            'ебанул',
            'ебанула',
            'ебанули',

            'ебанутый',
            'ебанутая',
            'ебанутое',
            'ебанутые',

            'еблан',
            'ебланы',
            'ебланский',

            'ебырь',
            'ебыря',
            'ебырем',
        ]);
    }

    #[Test]
    public function handles_phrases_correctly(): void
    {
        $this->assertSame('**********', $this->service->filter('бляха-муха'));
        $this->assertSame('***********', $this->service->filter('blyaha-muha'));
    }

    #[Test]
    #[DataProvider('phraseMaskCases')]
    public function masks_the_original_phrase_after_unicode_normalization(string $input, string $expected): void
    {
        $this->service = Profanity::fromRules([['pattern_type' => 'exact', 'pattern' => 'синий шалаш']]);

        $filtered = $this->service->filter($input);

        $this->assertSame($expected, $filtered);
        $this->assertSame(mb_strlen($input), mb_strlen($filtered));
    }

    public static function phraseMaskCases(): array
    {
        return [
            'digraph before the phrase' => ['🌿 sh синий шалаш!', '🌿 sh ***********!'],
            'digraph within the phrase' => ['🌿 синий Shалаш!', '🌿 ************!'],
            'digraph at the end of the phrase' => ['🌿 синий шалаsh!', '🌿 ************!'],
            'lowercase expansion before the phrase' => ['🌿 İ синий шалаш!', '🌿 İ ***********!'],
            'letter after the digraph' => ['🌿 синий шалаshё!', '🌿 синий шалаshё!'],
        ];
    }
}
