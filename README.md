# apimediaru/profanity

Фильтр русского текста для PHP 8.4+ с расширением mbstring. Маскирует совпадения звёздочками по длине исходного текста. Встроенный словарь включает слова, фразы, корни, шаблоны и исключения.

## Установка из GitHub

```sh
composer config repositories.profanity vcs https://github.com/apimediaru/profanity
composer require apimediaru/profanity:dev-dev
```

## Использование

```php
use ApiMedia\Profanity\Profanity;

$filter = Profanity::fromRules([
    ['pattern_type' => 'exact', 'pattern' => 'сироп'],
    ['pattern_type' => 'exact', 'pattern' => 'синий луг'],
    ['pattern_type' => 'wildcard', 'pattern' => 'промокод*'],
    ['pattern_type' => 'regex', 'pattern' => 'лот[о0]'],
]);

$filter->filter('мой сироп.');   // 'мой *****.'
$filter->contains('синий луг');  // true
```

Вызов `Profanity::fromRules()` использует встроенный словарь. Для дополнительных правил можно передать массив или генератор. Фабрика читает его один раз. После изменения правил создайте новый фильтр.

Точное правило с пробелом или дефисом обрабатывается как фраза. Для wildcard звёздочка означает произвольную часть токена. Regex задаётся фрагментом PCRE без внешних разделителей, совместимым с объединением через `|` и модификаторами `iu`. Совпадение шаблона маскирует весь токен. Некоторые символы, включая `!`, входят в токен для распознавания обфускации.

Передавайте обычный текст. Для HTML приложение определяет видимые текстовые узлы и сохраняет разметку при применении результата. В Laravel фильтр для текущего набора правил можно собрать в scoped-биндинге. Пакету для работы достаточно Composer-автозагрузчика.

## Разработка

```sh
composer install
composer test
composer lint
composer analyse
```

Лицензия [MIT](LICENSE).
