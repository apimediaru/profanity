# apimediaru/profanity

Фильтр русского текста для PHP 8.4+ с расширением mbstring. По умолчанию маскирует совпадения звёздочками по длине исходного текста. Встроенный словарь включает слова, фразы, корни, шаблоны и исключения.

## Установка

```sh
composer require apimediaru/profanity:^0.1
```

## Использование

```php
use ApiMedia\Profanity\Profanity;
use ApiMedia\Profanity\ProfanityPatternType;

$filter = Profanity::fromRules([
    ['pattern_type' => ProfanityPatternType::Exact, 'pattern' => 'сироп'],
    ['pattern_type' => 'exact', 'pattern' => 'синий луг'],
    ['pattern_type' => 'wildcard', 'pattern' => 'промокод*'],
    ['pattern_type' => 'regex', 'pattern' => 'лот[о0]'],
]);

$filter->filter('мой сироп.');   // 'мой *****.'
$filter->contains('синий луг');  // true
```

Вызов `Profanity::fromRules()` использует встроенный словарь. Для дополнительных правил можно передать массив или генератор. Фабрика подключает встроенный словарь под ключом `ru`, а дополнительные строки передаёт в `rules('rules', ...)`. Генератор читается один раз при регистрации. После изменения правил создайте новый фильтр.

Поле `pattern_type` принимает строки `exact`, `wildcard`, `regex` и соответствующие значения `ProfanityPatternType`. У exact и wildcard удаляются пробельные символы по краям через `trim()`. Точное правило с пробелом или дефисом внутри обрабатывается как фраза. Фраза должна содержать хотя бы два слова, а wildcard должен помещаться в один токен. Для wildcard звёздочка означает произвольную часть токена. Запрещающий wildcard ищет подстроку без учёта регистра. Regex задаётся фрагментом PCRE без внешних разделителей. При сопоставлении используются модификаторы `iu`. Совпадение шаблона маскирует весь токен. Некоторые символы, включая `!`, входят в токен для распознавания обфускации.

Передавайте обычный текст. Для HTML приложение определяет видимые текстовые узлы и сохраняет разметку при применении результата. В Laravel фильтр для текущего набора правил можно собрать в scoped-биндинге для `ApiMedia\Profanity\Contracts\ProfanityContract`. Пакету для работы достаточно Composer-автозагрузчика.

## Сборка фильтра и словари

`Profanity::builder()` начинает с пустого словаря. Метод `dictionary()` регистрирует словарь по ключу. Через него же можно подключить встроенный `RussianDictionary`. Метод `rules(string $key, iterable $rows, ?callable $onInvalid = null)` регистрирует набор строк в том же пространстве ключей. Повторный `dictionary()` или `rules()` под одним ключом заменяет прежнюю запись, а `withoutDictionary($key)` снимает любой источник. Builder изменяемый. Каждый вызов настройки меняет его для последующих сборок.

```php
use ApiMedia\Profanity\Dictionaries\ArrayDictionary;
use ApiMedia\Profanity\Dictionaries\RussianDictionary;
use ApiMedia\Profanity\Profanity;

$builder = Profanity::builder()
    ->dictionary('ru', new RussianDictionary)
    ->dictionary('site', ArrayDictionary::fromArray([
        'words' => ['сироп'],
        'roots' => ['пиар'],
        'patterns' => ['лот[о0]'],
        'phrases' => ['синий луг'],
    ]))
    ->except(['words' => ['сироп']])
    ->allow(['пиар*'])
    ->rules('catalog', [['pattern_type' => 'exact', 'pattern' => 'промокод']])
    ->mask('•')
    ->maxPatternTokenLength(256);

$builder->build()->filter('сироп пиарщик лот0.'); // 'сироп пиарщик ••••.'
```

Можно передать экземпляр любого класса с `ProfanityDictionaryContract`, массив через `ArrayDictionary::fromArray()` или доверенный PHP-файл через `ArrayDictionary::fromFile($path)`. Файл выполняется и должен вернуть массив. Допустимые ключи массива — `words` (точные слова), `roots` (литералы, которые нормализуются так же, как слова), `patterns` (фрагменты PCRE), `phrases` (многословные фразы) и `exceptions` (разрешённые токены). Каждый ключ содержит массив строк. Записи в `words` задаются без пробелов и дефисов, записи в `phrases` должны содержать как минимум два слова. Неизвестный ключ вызывает `InvalidArgumentException`.

`except()` удаляет записи из объединения всех словарей и наборов `rules()`. Для `words`, `roots`, `phrases` и `exceptions` регистр игнорируется, а `ё` эквивалентна `е`. Разделители фраз приводятся к одиночным пробелам, поэтому `бляха муха` и `бляха-муха` удаляют одну и ту же запись. Для `patterns` укажите исходный фрагмент regex или исходный wildcard с тем же регистром. Например, правило wildcard `лот*` удаляется через `except(['patterns' => ['лот*']])`. Порядок регистрации словарей с разными ключами не влияет на результат.

`allow()` добавляет исключения поверх объединённого словаря. Для исключений из словарей и `allow()` звёздочка обозначает wildcard. В строке `rules()` поле `effect` по умолчанию равно `block`. С `effect => 'allow'` допустимы только `exact` для одного слова и `wildcard` для одного токена. Точные исключения используют нормализатор после удаления символов `!@#%$*` с краёв. Wildcard-исключения сопоставляются со всем исходным токеном без учёта регистра. Хвостовая звёздочка разрешает весь остаток токена, включая слова после приклеенной пунктуации. Например, `суп*` разрешает `суп!хуй`. Исключения имеют приоритет над словами, корнями и шаблонами любых словарей. Фразы обрабатываются до токенизации и в v1 маскируются даже при наличии исключений для их слов. Чтобы убрать фразу из словаря, используйте `except(['phrases' => [...]])`.

`normalizer(ProfanityNormalizer $normalizer)` задаёт карту нормализации для точных слов, точных исключений, корней и фраз. Ключ `extraCharMap` содержит один символ UTF-8 после приведения к нижнему регистру. Значение представляет собой непустой список непустых строк UTF-8. Некорректная карта вызывает `InvalidArgumentException` в конструкторе. Дополнительные псевдонимы имеют приоритет над встроенными. Параметр `replaceBuiltInMap: true` использует только переданную карту.

По умолчанию латинские буквы и сочетания в словах и корнях транслитерируются. Например, корень `ass` совпадает с подстрокой слова `класс`. Проверяйте такие правила на обычных словах вашего языка.

```php
use ApiMedia\Profanity\Profanity;
use ApiMedia\Profanity\ProfanityNormalizer;

$filter = Profanity::builder()
    ->normalizer(new ProfanityNormalizer(extraCharMap: ['о' => ['8']]))
    ->rules('site', [['pattern_type' => 'exact', 'pattern' => 'лотос']])
    ->build();

$filter->filter('л8тос'); // '*****'
```

Токены длиннее 256 символов по умолчанию пропускают проверку по regex и wildcard в обоих направлениях. `maxPatternTokenLength()` меняет этот предел, а значение `0` отключает эти проверки. Слова, корни, фразы и точные разрешения работают при любой длине токена.

`mask()` принимает один символ UTF-8 или `Closure` с сигнатурой `(string $original): string`. Символ повторяется по числу исходных символов. Замыкание получает исходный токен или фразу целиком, с исходным регистром и разделителями внутри фразы. Если замыкание вернёт значение другого типа, `filter()` бросит `UnexpectedValueException`. `contains()` проверяет совпадения независимо от маски.

```php
use ApiMedia\Profanity\Profanity;

$filter = Profanity::builder()
    ->rules('phrases', [['pattern_type' => 'exact', 'pattern' => 'синий луг']])
    ->mask(static fn (string $original): string => '[скрыто: '.mb_strlen($original, 'UTF-8').']')
    ->build();

$filter->filter('синий луг!'); // '[скрыто: 9]!'
```

При обновлении с 0.1.0 пересоберите сохранённые через `serialize()` экземпляры фильтра. Формат сериализации зависит от версии пакета.

## Разбор текста

`Profanity` реализует `ApiMedia\Profanity\Contracts\ExplainsProfanity` с методом `explain(string $text): ProfanityReport`. Разбор использует словари, исключения и маску текущего фильтра. Поле `masked` содержит результат `filter()` для того же текста при одинаковом состоянии отключённых regex на входе. Сторонние реализации `ProfanityContract` могут поддержать разбор через отдельный интерфейс.

```php
use ApiMedia\Profanity\Contracts\ExplainsProfanity;
use ApiMedia\Profanity\Profanity;

$filter = Profanity::builder()->rules('catalog', [
    ['id' => 17, 'pattern_type' => 'exact', 'pattern' => 'сироп'],
])->build();

if ($filter instanceof ExplainsProfanity) {
    $report = $filter->explain('🍒 сироп');
    $hit = $report->hits[0];

    echo $report->masked;          // 🍒 *****
    echo $hit->position;           // 2
    echo $hit->effect->value;      // block
    var_dump($hit->decisive);      // bool(true)
    echo $hit->rule->original['id']; // 17
}
```

В `ProfanityReport` доступны `original`, `masked`, `hits`, `stages`, `dictionarySizes` и `pcreEvents`. `stages` перечисляет ступени в порядке применения. `dictionarySizes` считает валидные записи каждого подключённого словаря после `except()`, включая разрешения и повторяющиеся записи.

Каждое `ProfanityHit` содержит позицию `position` с нуля, `length` и `original` из исходного текста. Позиция и длина измеряются в кодовых точках Unicode. При некорректном UTF-8 каждый заменяемый `mb_scrub()` фрагмент считается одной позицией, а `original` сохраняет исходные байты. Поле `normalized` содержит представление, по которому проверялось правило. Для regex это сам токен, для wildcard — токен после приведения регистра, для остальных ступеней — результат соответствующей нормализации.

`stage` представлен перечислением `ProfanityStage`. `effect` представлен перечислением `ProfanityEffect` и описывает действие правила: `block` у запрещающего правила, `allow` у разрешающего. Эффект решающего срабатывания (`decisive: true`) определяет результат места: `block` означает маскировку, `allow` — разрешение. Запрещающее правило сохраняет `block`, когда токен разрешило другое правило или конвейер выбрал перекрывающуюся фразу.

Точные разрешения попадают в ступень `word`, wildcard-разрешения — в `pattern`. Удалённые через `except(['exceptions' => ...])` разрешения имеют эффект `allow` и всегда нерешающие. Токены по обе стороны от замаскированной фразы совпадают с токенами, которые обрабатывает `filter()`. Внутри такой фразы разбор ищет дополнительные совпадения только в её собственном диапазоне. Они всегда нерешающие.

Срабатывания упорядочены по позиции, при одинаковой позиции решающие идут первыми. `dictionaryKey` указывает на словарь, а `rule` — объект `ProfanityRuleReference` с полями `type`, `pattern` и `original`. Для строк из `rules()` в `original` доступна полная строка со всеми полями, в том числе `id`. Для записей словаря там исходная строка. У разрешений из `allow()` ключ `allow`. Срабатывания `except()` имеют ключ `except` и показывают значение из `except()`, включая его регистр и разделители.

Событие `pcreEvents` содержит `rule`, `token`, `dictionaryKey`, `pcreCode`, `reason` и `disabled`. При сбое в боевой проверке настроенный `onMatchError()` позволяет продолжить обработку, и отчёт получает событие с `disabled: true`. По умолчанию такой сбой прерывает вызов исключением `ProfanityMatchFailed`. Сбой в дополнительной проверке для разбора даёт событие с `disabled: false`, сохраняя правило активным и не вызывая `onMatchError()`. При проверке фразы `token` содержит исходный текст. Если совпало составное regex-выражение, а его правило определить не удалось, событие содержит `null` в полях `rule` и `dictionaryKey`.

## Ошибки

`RuleValidator::validate($entry)` возвращает `null` для валидного правила или строку с причиной ошибки. Этот же валидатор используется при сборке. Предел для любого типа правила составляет 1000 символов UTF-8 в исходном `pattern`, включая пробелы по краям. Предел ограничивает размер выражений, которые сборка генерирует из правил. PCRE может отклонить и более короткое выражение.

Wildcard для запрета или исключения должен содержать минимум две буквенные или цифровые позиции помимо `*`. Regex компилируется отдельно и внутри группы с модификаторами `iu`. Совпадение на пустой строке делает правило невалидным. Для выражений с группами или квантификаторами валидатор запускает дополнительные пробы, в том числе повторы литералов из самого шаблона, с фиксированными лимитами PCRE. При исчерпании лимита перебора сообщение предлагает ограничить повторы, например заменить `.*` на `.{0,N}` с подходящим числом вместо `N`. Условное совпадение нулевой ширины на непустом токене, например `(?=ж)`, маскирует весь токен.

По умолчанию невалидная запись вызывает `ApiMedia\Profanity\Exceptions\InvalidProfanityRule` при `build()` или `fromRules()`. Для каждого вызова `dictionary()`, `rules()` и `allow()` можно передать обработчик `onInvalid(array $entry, string $reason, string $dictionaryKey)`. При таком обработчике сборка сообщает об ошибке, пропускает запись и продолжает. `fromRules()` использует ключ `rules`, а `allow()` использует ключ `allow`. Для записи словаря передаётся её ключ регистрации, а в записи дополнительно указывается `kind`, например `patterns`. Строки `rules()` передаются целиком, включая поля вроде `id` и исходное значение `pattern_type`.

Если при сборке общее выражение не компилируется, пакет делит его на части. Ошибка отдельной записи обрабатывается через `onInvalid` её источника или вызывает `InvalidProfanityRule` без обработчика. Для сбоя подготовки словаря без конкретной записи пакет бросает `ApiMedia\Profanity\Exceptions\ProfanityBuildFailed`. Причина доступна в свойстве `reason`.

```php
use ApiMedia\Profanity\Profanity;

$filter = Profanity::fromRules(
    [
        ['id' => 17, 'pattern_type' => 'regex', 'pattern' => 'лот('],
        ['pattern_type' => 'regex', 'pattern' => 'лот[о0]'],
    ],
    onInvalid: static function (array $entry, string $reason, string $dictionaryKey): void {
        error_log(sprintf('%s #%s: %s', $dictionaryKey, $entry['id'] ?? '?', $reason));
    },
);

$filter->filter('лот0'); // '****'
```

Перед фильтрацией `filter()` и `contains()` заменяют некорректные последовательности UTF-8 через `mb_scrub()`. Если общее выражение regex возвращает ошибку PCRE для токена, фильтр повторно проверяет этот токен по отдельным фрагментам.

При сбое отдельного фрагмента фильтр отключает его до конца жизни экземпляра. По умолчанию первый сбой сопоставления с текстом вызывает `ApiMedia\Profanity\Exceptions\ProfanityMatchFailed`. С `onMatchError(callable $handler)` фильтр передаёт это исключение обработчику и продолжает проверку оставшихся правил, если обработчик вернулся. Для одинаковых regex из нескольких источников один вызов сообщает о первой зарегистрированной записи.

У исключения есть readonly-свойства `operation`, `reason`, `pcreCode`, `rule`, `dictionaryKey` и `token`. `rule` содержит исходную строку правила со всеми полями или строку словаря. Код PCRE также доступен через `getCode()`. Для ошибок служебных выражений без отдельного фрагмента поля `rule`, `dictionaryKey` и `token` равны `null`. Все три исключения пакета реализуют `ApiMedia\Profanity\Exceptions\ProfanityException`.

```php
use ApiMedia\Profanity\Dictionaries\RussianDictionary;
use ApiMedia\Profanity\Exceptions\ProfanityMatchFailed;
use ApiMedia\Profanity\Profanity;

$filter = Profanity::builder()
    ->dictionary('ru', new RussianDictionary)
    ->onMatchError(static function (ProfanityMatchFailed $error): void {
        error_log(sprintf('%s: %s', $error->dictionaryKey, $error->reason));
    })
    ->build();

$filter->filter('х*й'); // '***'
```

## Разработка

```sh
composer install
composer test
composer lint
composer analyse
```

Лицензия [MIT](LICENSE).
