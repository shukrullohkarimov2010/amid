<?php

declare(strict_types=1);

namespace App\Services\Agent;

/**
 * Что реплика-продолжение делает с прошлым ответом и на что в нём ссылается.
 *
 * Ссылка («он», «они», «их», «те же») привязывается не к словам прошлого вопроса, а к полям прошлого результата:
 * «он» — показатель и окно, «они» — строки прошлого рейтинга. Просьба поверх ответа («на сколько он изменился»,
 * «какую долю они дают») — отдельное действие над этими полями, а не новый вопрос. Слова лежат в словаре
 * (`lang/<язык>/lexicon.php`, группы `followup_ref_*`, `followup_op_*`, `followup_base_marker`); здесь только сверка.
 * В записях словаря `*` на конце — любое окончание слова.
 */
final class ReplyReferences
{
    /** Сравнить два периода: «на сколько процентов он изменился», «как выросла разница». */
    public const COMPARE = 'compare';

    /** Доля в целом: «какую долю от всей выручки они дают». */
    public const SHARE = 'share';

    /**
     * Просьба поверх прошлого ответа; null — реплика такой просьбы не содержит.
     *
     * Сравнение сильнее доли: «на сколько процентов» содержит слово «процентов», но спрашивает об изменении.
     */
    public static function operationIn(string $lower): ?string
    {
        if (self::mentions($lower, 'followup_op_compare')) {
            return self::COMPARE;
        }

        return self::mentions($lower, 'followup_op_share') ? self::SHARE : null;
    }

    /**
     * Реплика ссылается на прошлый результат: «он», «они», «те же», «вместе».
     */
    public static function refersBack(string $lower): bool
    {
        return self::mentions($lower, 'followup_ref_one') || self::mentions($lower, 'followup_ref_many');
    }

    /**
     * Реплика ссылается на строки прошлого рейтинга («они», «их», «эти», «те же», «вместе»), а не на единственное значение.
     */
    public static function refersToRows(string $lower): bool
    {
        return self::mentions($lower, 'followup_ref_many');
    }

    /**
     * Просят сложить строки прошлого результата в одно число: «вместе», «в сумме», «суммарно».
     */
    public static function asksForTotal(string $lower): bool
    {
        return self::mentions($lower, 'followup_together');
    }

    /**
     * Названный в реплике период — точка отсчёта («по сравнению с октябрём»), а не новый предмет разговора.
     */
    public static function namesTheBase(string $lower): bool
    {
        return self::mentions($lower, 'followup_base_marker');
    }

    /**
     * Есть ли в реплике слово или оборот группы словаря.
     */
    private static function mentions(string $lower, string $group): bool
    {
        foreach (QuestionLexicon::group($group) as $phrase) {
            $pattern = preg_quote(rtrim($phrase, '*'), '/').(str_ends_with($phrase, '*') ? '\p{L}*' : '');

            if (preg_match('/(?<![\p{L}\d])'.$pattern.'(?![\p{L}\d])/u', $lower) === 1) {
                return true;
            }
        }

        return false;
    }
}
