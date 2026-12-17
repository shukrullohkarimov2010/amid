<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\DTO\ToolCall;

/**
 * Рейтинг в ответе обязан называть меру, по которой он упорядочен.
 *
 * Живой случай: на «какой товар больше продаётся» чат отвечал перечнем без слова о мере — читатель считал, что это штуки,
 * а строки шли по выручке (в топ-5 по штукам и по деньгам совпала одна позиция из пяти). Указание модели называть меру
 * в первой строке выполняется не всегда, поэтому приложение проверяет это само и дописывает строку:
 *  - нет названия меры в начале ответа — добавляется «Рейтинг по <мера> за период …:» (после предупреждения о загрузке);
 *  - мера выбрана по умолчанию (в вопросе не названа) — в конец добавляется «Если нужна выручка — скажите.».
 * Числа не затрагиваются: работает после проверки происхождения чисел.
 */
final class RankingMeasureGuard
{
    private const NAMES = [
        'quantity' => 'количеству проданных единиц',
        'revenue' => 'выручке',
        'margin' => 'марже',
    ];

    private const HINTS = [
        'quantity' => '/по\s+количеству|по\s+числу\s+проданн|по\s+штукам|проданных\s+единиц/ui',
        'revenue' => '/по\s+выручке/ui',
        'margin' => '/по\s+марже/ui',
    ];

    private const TIME_DIMENSIONS = ['date', 'day', 'week', 'month', 'quarter', 'year', 'weekday'];

    /**
     * @param  array<int, ToolCall>  $toolCalls
     */
    public function ensure(string $content, array $toolCalls, bool $measureWasAssumed): string
    {
        $call = $this->rankingCall($toolCalls);

        if ($call === null) {
            return $content;
        }

        $measure = (string) $call->arguments['order_by'];
        [$banner, $body] = $this->splitBanner($content);
        // Подпись периода из результата модель переписывает как есть: «за с 2026-11-01 по 2026-11-30».
        $body = (string) preg_replace(
            '/за\s+(?:период\s+)?(?:с\s+)?(\d{4})-(\d{2})-(\d{2})\s*(?:по|–|—|-)\s*(\d{4})-(\d{2})-(\d{2})/u',
            'за $3.$2.$1–$6.$5.$4',
            $body,
        );

        if (preg_match(self::HINTS[$measure], mb_substr($body, 0, 400)) !== 1) {
            $ascending = ($call->arguments['order_direction'] ?? 'desc') === 'asc';
            $label = $call->result['data']['period']['label'] ?? null;
            $line = ($ascending ? 'Антирейтинг (наименьшие значения) по ' : 'Рейтинг по ').self::NAMES[$measure]
                .(is_string($label) && $label !== '' ? ' за период '.preg_replace('/(\d{4})-(\d{2})-(\d{2})/', '$3.$2.$1', $label) : '').':';
            $body = $line."\n\n".ltrim($body);
        }

        if ($measure === 'quantity' && $measureWasAssumed && ! str_contains($body, 'Если нужна выручка')) {
            $body = $this->withNoteBeforeFooter($body, 'Мера в вопросе не названа, поэтому взято количество проданных единиц. Если нужна выручка — скажите.');
        }

        return $banner.$body;
    }

    /**
     * Последний успешный сводный запрос с рейтингом по разрезу, не по времени.
     *
     * @param  array<int, ToolCall>  $toolCalls
     */
    private function rankingCall(array $toolCalls): ?ToolCall
    {
        $call = $toolCalls === [] ? null : $toolCalls[array_key_last($toolCalls)];

        if ($call === null || $call->name !== 'run_pivot_query' || ! is_array($call->result) || ($call->result['success'] ?? false) !== true) {
            return null;
        }

        $arguments = $call->arguments;
        $dimension = (string) ($arguments['dimensions'][0] ?? '');

        if (! isset(self::NAMES[(string) ($arguments['order_by'] ?? '')]) || $dimension === '' || in_array($dimension, self::TIME_DIMENSIONS, true)) {
            return null;
        }

        if (($arguments['table'] ?? 'sales') !== 'sales') {
            return null;
        }

        foreach ($arguments['filters'] ?? [] as $filter) {
            if (($filter['column'] ?? null) === $dimension && ($filter['operator'] ?? 'eq') === 'eq'
                && count($arguments['dimensions']) === 1) {
                return null;
            }
        }

        return $call;
    }

    /**
     * Предупреждение о загрузке данных стоит в самом начале ответа и остаётся там.
     *
     * @return array{0: string, 1: string}
     */
    private function splitBanner(string $content): array
    {
        if (! str_starts_with($content, '⚠')) {
            return ['', $content];
        }

        $at = strpos($content, "\n\n");

        return $at === false ? ['', $content] : [substr($content, 0, $at + 2), substr($content, $at + 2)];
    }

    private function withNoteBeforeFooter(string $body, string $note): string
    {
        $footer = strpos($body, "\n\n---\n");

        if ($footer === false) {
            return rtrim($body)."\n\n".$note;
        }

        return rtrim(substr($body, 0, $footer))."\n\n".$note.substr($body, $footer);
    }
}
