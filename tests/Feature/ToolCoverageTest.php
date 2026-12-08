<?php

namespace Tests\Feature;

use App\Services\Tools\ToolRegistry;
use Tests\TestCase;

/**
 * Инструмент без сценария приёмки недостижим и об этом молчит.
 *
 * Проверено живьём: инструмент был зарегистрирован, модель его видела,
 * а ни одна ветка разбора его не звала — вопрос уходил в общий отбор
 * и получал ответ про лидеров продаж вместо того, о чём спросили.
 * Ни один из шестисот тестов этого не замечал: код инструмента был
 * покрыт и зелен, недоставало маршрута к нему.
 *
 * Рубеж требует, чтобы у каждого зарегистрированного инструмента был
 * сценарий приёмки — то есть живой вопрос, который до него доходит.
 */
class ToolCoverageTest extends TestCase
{
    public function test_every_registered_tool_has_an_acceptance_scenario(): void
    {
        $registered = array_map(
            static fn ($tool): string => $tool->definition()->name,
            app(ToolRegistry::class)->all(),
        );

        $source = file_get_contents(base_path('app/Console/Commands/EvaluateAgentAnswers.php'));

        $this->assertIsString($source, 'не найден файл сценариев приёмки');

        preg_match_all("/'tool' => '([a-z_]+)'/", $source, $matches);

        $covered = array_unique($matches[1]);
        $uncovered = array_values(array_diff($registered, $covered));

        sort($uncovered);

        $this->assertSame(
            [],
            $uncovered,
            'Инструменты без сценария приёмки (добавь вопрос в EvaluateAgentAnswers): '
                .implode(', ', $uncovered),
        );
    }
}
