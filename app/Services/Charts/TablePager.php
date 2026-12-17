<?php

declare(strict_types=1);

namespace App\Services\Charts;

use App\DTO\Analytics\PivotSpec;
use App\DTO\ToolCall;
use App\Models\User;
use App\Services\Authorization\AccessScope;
use App\Services\Data\ClickHouseService;
use App\Services\Tools\ToolRegistry;
use App\Support\Measures;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Страницы таблицы «Все показатели».
 *
 * Таблица в ответе — первые строки рейтинга: «топ-10 товаров» из 23 169. Остальные страницы клиент просит
 * у сервера, и строки приходят тем же запросом к витрине, что и первая страница, со сдвигом (OFFSET): ни языковая
 * модель, ни клиентский пересчёт к ним не прикасаются, а значит, и разойтись с базой им нечему.
 *
 * Запрос описан в подписанном ключе (шифрование приложения): клиент не может подставить свой отбор, колонки
 * или инструмент, а может только назвать номер страницы.
 */
final class TablePager
{
    private const TOOL = 'run_pivot_query';

    public function __construct(private readonly ToolRegistry $tools) {}

    /**
     * Описание страниц для таблицы или null, когда листать нечего или нельзя.
     *
     * Листаются только рейтинги одного разреза-колонки из сводной таблицы, оборванные на пределе строк. Всё прочее
     * (ряд по времени, доли целого, таблицы с подписями артикулов) остаётся одной страницей: сдвиг по такому
     * запросу дал бы строки другого рейтинга.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @param  array<string, mixed>  $chart
     * @param  list<string>  $columns  колонки таблицы, как их увидит клиент: подпись, затем показатели
     * @return array{token: string, size: int, total: int, page: int}|null
     */
    public static function describe(array $toolCalls, array $chart, array $columns, int $shownRows, ?int $pageSize = null): ?array
    {
        $callId = $chart['call_id'] ?? null;
        $call = null;

        foreach ($toolCalls as $candidate) {
            if ($candidate->id === $callId) {
                $call = $candidate;
            }
        }

        $data = $call?->result['data'] ?? null;

        if ($call === null || $call->name !== self::TOOL || ($call->result['success'] ?? false) !== true || ! is_array($data)) {
            return null;
        }

        $rows = $data['rows'] ?? null;
        $total = $data['rows_in_selection'] ?? null;
        $dimensions = $data['dimensions'] ?? null;
        $period = $data['period'] ?? null;

        if (($data['truncated'] ?? false) !== true || ! is_array($rows) || ! is_numeric($total)
            || ! is_array($dimensions) || count($dimensions) !== 1 || ! is_array($period)
            || ! is_string($period['start'] ?? null) || ! is_string($period['end'] ?? null)) {
            return null;
        }

        if (($chart['label_is_time'] ?? false) || ($chart['label_titles'] ?? []) !== []
            || ! empty($call->arguments['absent_in']) || ! empty($call->arguments['share_of_whole'])
            || count($rows) !== $shownRows || $shownRows < 1 || (int) $total <= $shownRows) {
            return null;
        }

        // Разрез по времени листать нельзя: его строки переупорядочиваются по дате, и сдвиг по рейтингу не совпал бы
        // со сдвигом по оси. Подпись таблицы обязана быть самим разрезом запроса.
        if (in_array($dimensions[0], self::timeDimensions(), true) || ($chart['label_field'] ?? null) !== $dimensions[0]) {
            return null;
        }

        if ($pageSize !== null) {
            $shownRows = max(1, min($pageSize, $shownRows));
        }
        $pages = (int) ceil(((int) $total) / $shownRows);

        if ($pages < 2 || ($pages - 1) * $shownRows > PivotSpec::MAX_OFFSET) {
            return null;
        }

        // Запрос повторяется с теми же аргументами, но период — явными датами из результата: именованный
        // («last_30_days») к завтрашнему дню сдвинулся бы, и страницы рейтинга были бы уже другими.
        $arguments = $call->arguments;
        unset($arguments['period'], $arguments['limit'], $arguments['offset']);
        $arguments['period_start'] = $period['start'];
        $arguments['period_end'] = $period['end'];

        return [
            'token' => Crypt::encryptString((string) json_encode([
                'tool' => self::TOOL,
                'arguments' => $arguments,
                'columns' => array_values($columns),
                'label' => $dimensions[0],
                'size' => $shownRows,
                'total' => (int) $total,
            ], JSON_UNESCAPED_UNICODE)),
            'size' => $shownRows,
            'total' => (int) $total,
            'page' => 1,
        ];
    }

    /**
     * Строки и итог одной страницы.
     *
     * @return array{rows: list<array<string, mixed>>, footer: array<string, mixed>, page: int, pages: int, size: int, total: int, from: int, to: int}
     *
     * @throws \InvalidArgumentException ключ не наш, страница вне диапазона или инструмент недоступен пользователю
     */
    public function page(string $token, int $page, ?User $user): array
    {
        try {
            $payload = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            throw new \InvalidArgumentException('Ключ таблицы не распознан. Задайте вопрос заново.');
        }

        if (! is_array($payload) || ($payload['tool'] ?? null) !== self::TOOL || ! is_array($payload['arguments'] ?? null)
            || ! is_array($payload['columns'] ?? null) || ! is_string($payload['label'] ?? null)
            || ! is_int($payload['size'] ?? null) || ! is_int($payload['total'] ?? null)) {
            throw new \InvalidArgumentException('Ключ таблицы не распознан. Задайте вопрос заново.');
        }

        $size = $payload['size'];
        $total = $payload['total'];
        $pages = (int) ceil($total / $size);

        if ($page < 1 || $page > $pages) {
            throw new \InvalidArgumentException(sprintf('Такой страницы нет: в таблице страниц — %d.', $pages));
        }

        $tool = $this->tools->get(self::TOOL);

        if ($tool === null || ! $tool->authorized($user)) {
            throw new \InvalidArgumentException('Нет доступа к этим данным.');
        }

        $arguments = $payload['arguments'];
        $arguments['limit'] = $size;
        $arguments['offset'] = ($page - 1) * $size;

        // Область листающего ставится явно: ключ мог быть выдан другому пользователю (разговор передан, ключ сохранён
        // в истории), а строки и их число обязаны быть по области того, кто листает.
        $result = ClickHouseService::withoutWrites(fn (): array => AccessScope::runFor($user, fn (): array => $tool->execute($arguments, $user)));
        $rows = $result['data']['rows'] ?? null;

        if (($result['success'] ?? false) !== true || ! is_array($rows)) {
            throw new \InvalidArgumentException('Страницу получить не удалось. Повторите попытку позже.');
        }

        // Число строк рейтинга — из этого же запроса, а не из ключа: у листающего с более узкой областью их меньше,
        // и число из чужого ключа открыло бы ему размер чужого рейтинга.
        $fresh = $result['data']['rows_in_selection'] ?? null;

        if (is_numeric($fresh)) {
            $total = max(0, (int) $fresh);
            $pages = max(1, (int) ceil($total / $size));

            if ($page > $pages) {
                throw new \InvalidArgumentException(sprintf('Такой страницы нет: в таблице страниц — %d.', $pages));
            }
        }

        $label = $payload['label'];
        $columns = array_values(array_filter(
            $payload['columns'],
            static fn (mixed $column): bool => is_string($column) && $column !== $label,
        ));

        // Как собирает таблицу первая страница: строка без единого числового показателя не показывается,
        // значения округляются до тысячных, итог — по складывающимся показателям.
        $pageRows = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $hasValue = false;

            foreach ($columns as $column) {
                $hasValue = $hasValue || is_numeric($row[$column] ?? null);
            }

            if (! $hasValue) {
                continue;
            }

            $entry = [$label => (string) ($row[$label] ?? '')];

            foreach ($columns as $column) {
                $entry[$column] = round((float) ($row[$column] ?? 0), 3);
            }

            $pageRows[] = $entry;
        }

        $footer = [];

        foreach ($columns as $column) {
            $footer[$column] = ! Measures::isAdditive($column)
                ? '—'
                : round(array_sum(array_column($pageRows, $column)), 2);
        }

        $from = ($page - 1) * $size + 1;

        return [
            'rows' => $pageRows,
            'footer' => $footer,
            'page' => $page,
            'pages' => $pages,
            'size' => $size,
            'total' => $total,
            'from' => $from,
            'to' => min($total, $from + count($pageRows) - 1),
        ];
    }

    /**
     * @return list<string>
     */
    private static function timeDimensions(): array
    {
        return ['day', 'week', 'month', 'quarter', 'year', 'date'];
    }
}
