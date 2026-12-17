<?php

declare(strict_types=1);

namespace App\Services\Insights\Steps;

use App\Services\Insights\AnalysisContext;

/**
 * Шаг анализа причин. Шаги независимы и ходят в контекст: один выбирает базу сравнения, другой проверяет данные,
 * третий спускается по иерархии, четвёртый раскладывает изменение на цену, объём и структуру.
 *
 * Шаг не бросает наружу исчерпание бюджета: он записывает, что осталось непроверенным
 * (`AnalysisContext::notChecked`), и возвращает то, что успел.
 */
interface InsightStep
{
    /** Идентификатор шага для журнала и покрытия. */
    public function id(): string;

    public function run(AnalysisContext $context): void;
}
