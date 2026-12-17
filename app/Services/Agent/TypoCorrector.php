<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Contracts\KnowsTheAssortment;
use App\Exceptions\DataSourceUnavailableException;
use App\Support\EditDistance;

/**
 * Опечатки в служебных словах вопроса: месяцах, поставщиках, магазинах, категориях, остатках.
 *
 * Живые случаи: «Амид4 за нобярь» молча считался за последние 90 дней, «топ 10 крупных посташиков» отвечался
 * товарами со словом «крупный», «в магазене» становилось отбором по названию товара. Разбор вопроса знает слова,
 * а не их искажения, поэтому слово исправляется до разбора, и ответ говорит, как оно понято.
 *
 * Исправление идёт только по закрытому словарю и только когда оно однозначно: слово от пяти букв, не из словаря
 * и не из списка настоящих слов, первая буква совпадает, кандидат из одной группы, и с этого слова не начинаются
 * названия товаров. Показатели («прябили», «вырутка») разбирает QueryPlanner, здесь их нет.
 */
final class TypoCorrector
{
    private const MIN_LENGTH = 5;

    /** С такой длины допускаются две правки — только в группах из TWO_EDITS. */
    private const TWO_EDITS_FROM = 9;

    /** @var list<string> группы, где две правки не задевают настоящих слов */
    private const TWO_EDITS = ['supplier'];

    /**
     * Все формы слова: настоящая форма не должна «исправляться» в соседнюю.
     *
     * Март, май, июнь и июль не взяты: они коротки и совпадают с обычными словами и друг с другом.
     *
     * @var array<string, string>
     */
    private const LEXICON = [
        'separately' => 'отдельно раздельно',
        'january' => 'январь января январю январем январём январе',
        'february' => 'февраль февраля февралю февралем февралём феврале',
        'april' => 'апрель апреля апрелю апрелем апреле',
        'august' => 'август августа августу августом августе',
        'september' => 'сентябрь сентября сентябрю сентябрем сентябрём сентябре',
        'october' => 'октябрь октября октябрю октябрем октябрём октябре',
        'november' => 'ноябрь ноября ноябрю ноябрем ноябрём ноябре',
        'december' => 'декабрь декабря декабрю декабрем декабрём декабре',
        'supplier' => 'поставщик поставщика поставщику поставщиком поставщике поставщики поставщиков поставщикам поставщиками поставщиках',
        'store' => 'магазин магазина магазину магазином магазине магазины магазинов магазинам магазинами магазинах магазинный магазинные магазинных',
        'category' => 'категория категории категорию категорией категорий категориям категориями категориях',
        'return' => 'возврат возврата возврату возвратом возврате возвраты возвратов возвратам возвратами возвратах',
        'writeoff' => 'списание списания списанию списанием списании списаний списаниям списаниями списаниях списанный списанные списанных списано списаны',
        'purchase' => 'закупка закупки закупке закупку закупкой закупок закупкам закупками закупках',
        'stock' => 'остаток остатка остатку остатком остатке остатки остатков остаткам остатками остатках',
        'week' => 'неделя недели неделе неделю неделей недель неделям неделями неделях',
        'month' => 'месяц месяца месяцу месяцем месяце месяцы месяцев месяцам месяцами месяцах',
        'quarter' => 'квартал квартала кварталу кварталом квартале кварталы кварталов',
        // Названия показателей: слово «продаж» с опечаткой («подаж», «проодаж») читалось названием товара. Короткие и
        // совпадающие с обычными словами («маржа» — «марка») сюда не взяты.
        'sales' => 'продажа продажи продаже продажу продажей продаж продажам продажами продажах',
        'revenue' => 'выручка выручки выручке выручку выручкой',
        'cost' => 'себестоимость себестоимости себестоимостью',
        'profit' => 'прибыль прибыли прибылью',
    ];

    /** @var list<string> настоящие слова, отстоящие от словарных на одну-две правки */
    private const REAL_WORDS = [
        'поставка', 'поставки', 'поставке', 'поставку', 'поставкой', 'поставок', 'поставкам', 'поставками', 'поставках',
        'описание', 'описания', 'закуска', 'закуски', 'закусок', 'закускам', 'надели', 'надеюсь', 'остался', 'остались',
        // Глагол «продать» стоит в одной правке от «продажи»: исправлять его нельзя.
        'продан', 'продал', 'продам', 'продали', 'продало', 'продаст', 'продаю', 'продают', 'продаём', 'продаем', 'продать', 'продаваться',
    ];

    public function __construct(private readonly KnowsTheAssortment $assortment) {}

    /**
     * @return array{text: string, corrections: list<array{from: string, to: string}>}
     */
    public function correct(string $question): array
    {
        // Сокращения («ср.чек», «выр-ка», «кол-во») и денежные слова раскрываются раньше, чем идёт поиск опечаток.
        $expanded = QuestionLexicon::expand($question);
        $question = $expanded['text'];
        $corrections = $expanded['replacements'];

        // Слова в кавычках — названия товаров и брендов: они приводятся так, как написаны.
        $parts = preg_split('/(«[^»]*»|"[^"]*")/u', $question, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$question];

        foreach ($parts as $index => $part) {
            if ($index % 2 === 1) {
                continue;
            }

            $parts[$index] = (string) preg_replace_callback(
                '/(?<![\p{L}\d\-])[а-яё]+(?![\p{L}\d\-])/iu',
                function (array $match) use (&$corrections): string {
                    $word = $match[0];
                    $meant = $this->meaningOf(mb_strtolower($word));

                    if ($meant === null) {
                        return $word;
                    }

                    $corrections[] = ['from' => $word, 'to' => $meant];

                    return $this->withCaseOf($word, $meant);
                },
                $part,
            );
        }

        return ['text' => implode('', $parts), 'corrections' => $corrections];
    }

    /**
     * Строка перед ответом о том, как поняты слова; пустая, когда исправлять было нечего.
     *
     * @param  list<array{from: string, to: string}>  $corrections
     */
    public static function note(array $corrections): string
    {
        $pairs = [];

        foreach ($corrections as $correction) {
            $pairs[$correction['from']] = sprintf('«%s» как «%s»', $correction['from'], $correction['to']);
        }

        return $pairs === [] ? '' : 'Понял '.implode(', ', $pairs).'.';
    }

    private function meaningOf(string $word): ?string
    {
        $length = mb_strlen($word);

        if ($length < self::MIN_LENGTH || in_array($word, self::REAL_WORDS, true)) {
            return null;
        }

        $best = null;
        $bestDistance = PHP_INT_MAX;
        $groups = [];

        foreach (self::LEXICON as $group => $forms) {
            $allowed = $length >= self::TWO_EDITS_FROM && in_array($group, self::TWO_EDITS, true) ? 2 : 1;

            foreach (explode(' ', $forms) as $form) {
                if ($form === $word) {
                    return null;
                }

                if (mb_substr($form, 0, 1) !== mb_substr($word, 0, 1) || abs(mb_strlen($form) - $length) > $allowed) {
                    continue;
                }

                $distance = EditDistance::between($word, $form);

                if ($distance > $allowed || $distance > $bestDistance) {
                    continue;
                }

                if ($distance < $bestDistance) {
                    $groups = [];
                    $best = $form;
                    $bestDistance = $distance;
                } elseif ($this->closeness($word, $form) > $this->closeness($word, $best)) {
                    $best = $form;
                }

                $groups[$group] = true;
            }
        }

        if ($best === null || count($groups) !== 1 || $this->startsProductNames($word)) {
            return null;
        }

        return $best;
    }

    /**
     * Какая из равноудалённых форм вероятнее: сначала та, где буквы только переставлены («закупик» — «закупки»),
     * затем та, что кончается так же.
     */
    private function closeness(string $word, string $form): int
    {
        $letters = static function (string $text): array {
            $split = mb_str_split($text);
            sort($split);

            return $split;
        };

        return ($letters($word) === $letters($form) ? 2 : 0) + (mb_substr($word, -1) === mb_substr($form, -1) ? 1 : 0);
    }

    /**
     * Витрина не ответила — считается, что слово товарное: без проверки оно остаётся как написано.
     */
    private function startsProductNames(string $word): bool
    {
        try {
            return ($this->assortment->countInProductNames([$word])[$word] ?? 0) > 0;
        } catch (DataSourceUnavailableException) {
            return true;
        }
    }

    private function withCaseOf(string $written, string $corrected): string
    {
        $first = mb_substr($written, 0, 1);

        return $first === mb_strtolower($first)
            ? $corrected
            : mb_strtoupper(mb_substr($corrected, 0, 1)).mb_substr($corrected, 1);
    }
}
