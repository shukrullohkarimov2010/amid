<?php

declare(strict_types=1);

namespace App\Services\Agent;

use DateTimeImmutable;

/**
 * Сдвиг периода в продолжении диалога: «а за предыдущие 7?», «и за неделю назад?», «год назад», «год к году».
 *
 * Окно считается от периода прошлого ответа, а не от сегодняшнего дня: «предыдущие 7» после «за последние 7 дней» — это
 * 7 дней перед ними, «неделю назад» после «за вчера» — тот же день неделей раньше. Слова и числа берутся из словаря
 * (`period_shifts` в `lang/<язык>/lexicon.php`), здесь — только арифметика дат.
 */
final class PeriodShift
{
    /** Окно из N единиц, кончающееся накануне начала прошлого окна. */
    public const BEFORE = 'before';

    /** Прошлое окно целиком, сдвинутое на N единиц назад. */
    public const BACK = 'back';

    private const NUMBER_WORDS = [
        'один' => 1, 'одну' => 1, 'одним' => 1, 'одной' => 1, 'два' => 2, 'две' => 2, 'двумя' => 2,
        'три' => 3, 'тремя' => 3, 'четыре' => 4, 'четырьмя' => 4,
    ];

    public function __construct(
        public readonly string $mode,
        public readonly ?int $count,
        public readonly string $unit,
        public readonly string $matched,
    ) {}

    /**
     * Сдвиг, названный в реплике; null — не назван.
     */
    public static function in(string $text): ?self
    {
        $lower = mb_strtolower($text);

        foreach (QuestionLexicon::periodShifts() as $rule) {
            if (preg_match('/'.$rule['pattern'].'/iu', $lower, $match) !== 1) {
                continue;
            }

            $count = self::countOf($match['n'] ?? ($rule['n'] ?? ''));
            $unit = self::unitOf($match['unit'] ?? ($rule['unit'] ?? ''));

            // «Предыдущие 7» без единицы — дни; «неделю назад» без числа — одна единица.
            if ($rule['mode'] === self::BACK && $count === null) {
                $count = 1;
            }

            return new self($rule['mode'], $count, $unit ?? 'day', $match[0]);
        }

        return null;
    }

    /**
     * Текст реплики без оборота сдвига: остальное разбирается как обычно, и «назад» не становится названием товара.
     */
    public function without(string $text): string
    {
        $position = mb_stripos($text, $this->matched);

        if ($position === false) {
            return $text;
        }

        return trim(mb_substr($text, 0, $position).' '.mb_substr($text, $position + mb_strlen($this->matched)));
    }

    /**
     * Новое окно по окну прошлого ответа.
     *
     * @param  array{start: string, end: string}  $window  границы прошлого окна, `Y-m-d`
     * @return array{start: string, end: string}
     */
    public function applyTo(array $window): array
    {
        $start = new DateTimeImmutable($window['start']);
        $end = new DateTimeImmutable($window['end']);
        $wholeMonths = $start->format('d') === '01' && $end->format('Y-m-d') === $end->modify('last day of this month')->format('Y-m-d');

        if ($this->mode === self::BACK) {
            $count = $this->count ?? 1;

            return match ($this->unit) {
                'month' => $this->monthShift($start, $end, $count, $wholeMonths),
                'year' => $this->monthShift($start, $end, 12 * $count, $wholeMonths),
                default => $this->daysShift($start, $end, $this->unit === 'week' ? 7 * $count : $count),
            };
        }

        // BEFORE: окно длины N единиц (или той же длины, что прошлое, если число не названо) перед прошлым окном.
        $newEnd = $start->modify('-1 day');

        if ($this->count === null) {
            if ($wholeMonths) {
                $months = ((int) $end->format('Y') - (int) $start->format('Y')) * 12 + (int) $end->format('n') - (int) $start->format('n') + 1;

                return $this->monthShift($start, $end, $months, true);
            }

            $length = (int) $start->diff($end)->days + 1;

            return ['start' => $newEnd->modify('-'.($length - 1).' days')->format('Y-m-d'), 'end' => $newEnd->format('Y-m-d')];
        }

        return match ($this->unit) {
            'month' => ['start' => $newEnd->modify('+1 day')->modify('-'.$this->count.' months')->format('Y-m-d'), 'end' => $newEnd->format('Y-m-d')],
            'year' => ['start' => $newEnd->modify('+1 day')->modify('-'.$this->count.' years')->format('Y-m-d'), 'end' => $newEnd->format('Y-m-d')],
            default => ['start' => $newEnd->modify('-'.(($this->unit === 'week' ? 7 * $this->count : $this->count) - 1).' days')->format('Y-m-d'), 'end' => $newEnd->format('Y-m-d')],
        };
    }

    /**
     * @return array{start: string, end: string}
     */
    private function daysShift(DateTimeImmutable $start, DateTimeImmutable $end, int $days): array
    {
        return ['start' => $start->modify('-'.$days.' days')->format('Y-m-d'), 'end' => $end->modify('-'.$days.' days')->format('Y-m-d')];
    }

    /**
     * Сдвиг на месяцы: окно из целых месяцев остаётся целыми месяцами, прочее сдвигается по календарю без переполнения
     * («31 марта минус месяц» — 28 или 29 февраля, а не 3 марта).
     *
     * @return array{start: string, end: string}
     */
    private function monthShift(DateTimeImmutable $start, DateTimeImmutable $end, int $months, bool $wholeMonths): array
    {
        $shift = static function (DateTimeImmutable $date) use ($months): DateTimeImmutable {
            $first = $date->modify('first day of this month')->modify('-'.$months.' months');
            $day = min((int) $date->format('j'), (int) $first->format('t'));

            return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), $day);
        };

        $newStart = $shift($start);
        $newEnd = $wholeMonths ? $shift($end)->modify('last day of this month') : $shift($end);

        return ['start' => $newStart->format('Y-m-d'), 'end' => $newEnd->format('Y-m-d')];
    }

    private static function countOf(string $text): ?int
    {
        $text = mb_strtolower(trim($text));

        if ($text === '') {
            return null;
        }

        return ctype_digit($text) ? max(1, (int) $text) : (self::NUMBER_WORDS[$text] ?? null);
    }

    private static function unitOf(string $text): ?string
    {
        $text = mb_strtolower(trim($text));

        return match (true) {
            $text === '' => null,
            str_starts_with($text, 'дн'), $text === 'день', str_starts_with($text, 'сут') => 'day',
            str_starts_with($text, 'недел') => 'week',
            str_starts_with($text, 'месяц') => 'month',
            str_starts_with($text, 'год'), $text === 'лет' => 'year',
            default => null,
        };
    }
}
