<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Services\Charts\RequestedChartType;

/**
 * Текст ответа не должен говорить о графике то, чего нет в виджетах.
 *
 * Найдено сквозной проверкой в браузере: на «долю категорий круговой диаграммой» ответ писал
 * «показана на круговой диаграмме», а виджет был горизонтальными столбцами; на «форматы магазинов
 * круговой» модель вставила блок ```mermaid pie, который клиент показал сырым кодом.
 * Приложение строит график само, поэтому:
 *  - диаграммы, нарисованные кодом в тексте, убираются: график — это виджет рядом с ответом;
 *  - название типа графика в тексте, не совпадающее с настоящим виджетом, заменяется нейтральным «диаграмме»;
 *  - если названный в вопросе тип не нарисован, ответ прямо говорит, какой выбран и почему.
 * Цифр этот шаг не касается: он работает после проверки происхождения чисел.
 */
final class ChartClaimGuard
{
    private const CLAIM_FAMILIES = [
        'кругов' => 'pie',
        'кольцев' => 'doughnut',
        'линейн' => 'line',
        'столбчат' => 'bar',
        'столбиков' => 'bar',
        'полярн' => 'polar-area',
    ];

    /**
     * @param  array<int, array<string, mixed>>  $widgets
     */
    public function reconcile(string $content, array $widgets, ?string $question): string
    {
        $content = $this->withoutPseudoDiagrams($content);
        $main = $this->mainChart($widgets);
        $actual = $main['type'] ?? null;

        $content = (string) preg_replace_callback(
            '/(кругов|кольцев|линейн|столбчат|столбиков|полярн)\p{L}*\s+((?:диаграмм|график)\p{L}*)/iu',
            static function (array $match) use ($actual): string {
                $family = self::CLAIM_FAMILIES[mb_strtolower($match[1])] ?? null;

                if ($family !== null && $actual !== null && RequestedChartType::satisfies($family, $actual)) {
                    return $match[0];
                }

                return $match[2];
            },
            $content,
        );

        $requested = RequestedChartType::fromQuestion($question);

        if ($requested === null || ($actual !== null && RequestedChartType::satisfies($requested, $actual))) {
            return $content;
        }

        return rtrim($content)."\n\n".$this->note($requested, $main);
    }

    /**
     * Убрать диаграммы, нарисованные кодом: mermaid и «рисунки» из блочных символов.
     */
    public function withoutPseudoDiagrams(string $content): string
    {
        $stripped = (string) preg_replace_callback(
            '/```[ \t]*([a-zA-Z]*)[^\n]*\n(.*?)```/su',
            static function (array $match): string {
                $language = mb_strtolower($match[1]);
                $drawn = preg_match('/[█▓▒░■▇▆▅▄▃▂▁●○◔◑◕]/u', $match[2]) === 1;

                if (in_array($language, ['mermaid', 'chart', 'ascii', 'plantuml', 'dot', 'graphviz'], true) || $drawn) {
                    return '';
                }

                return $match[0];
            },
            $content,
        );

        return $stripped === $content ? $content : trim((string) preg_replace("/\n{3,}/", "\n\n", $stripped));
    }

    /**
     * @param  array<int, array<string, mixed>>  $widgets
     * @return array<string, mixed>|null
     */
    private function mainChart(array $widgets): ?array
    {
        foreach ($widgets as $widget) {
            if (RequestedChartType::isChart((string) ($widget['type'] ?? ''))) {
                return $widget;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $main
     */
    private function note(string $requested, ?array $main): string
    {
        $asked = RequestedChartType::nameOf($requested);

        if ($main === null) {
            return "*График:* вы просили: {$asked}, но для этих данных график не строится.";
        }

        $reason = RequestedChartType::unfitReason(
            $requested,
            array_values((array) ($main['labels'] ?? [])),
            array_values((array) ($main['datasets'] ?? [])),
            ($main['label_is_time'] ?? false) === true,
        ) ?? 'для этих данных такой тип не подходит';

        return sprintf('*График:* вы просили: %s; показан другой тип — %s: %s.', $asked, RequestedChartType::nameOf((string) $main['type']), $reason);
    }
}
