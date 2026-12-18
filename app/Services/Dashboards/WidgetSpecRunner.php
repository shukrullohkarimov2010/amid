<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Exceptions\DataSourceUnavailableException;
use App\Models\User;
use App\Services\Authorization\AccessScope;
use App\Services\Data\ClickHouseService;
use App\Services\Tools\ToolRegistry;
use App\Support\NumberFormat;
use Illuminate\Support\Facades\Log;

/**
 * Выполнение спецификации тем же инструментом, что отвечает в чате, под правами названного пользователя.
 *
 * Права ставятся явно и целиком: роль (`authorized()` инструмента) и область по категориям и магазинам
 * (`AccessScope`). Для дашборда это ВСЕГДА смотрящий, а не владелец; для оповещений и отчётов — владелец правила.
 * Своих условий в SQL здесь нет: ограничения ставит сам инструмент, а запись в витрину на время расчёта закрыта наглухо.
 *
 * Отказ и сбой различаются строго (см. SpecOutcome): данные не открыты, источник не ответил, спецификация устарела,
 * строк нет — и нигде результат не превращается в ноль.
 */
final class WidgetSpecRunner
{
    /** Коды отказа инструмента по правам: данные есть, но смотрящему не открыты. */
    private const FORBIDDEN_CODES = ['category_scope', 'no_categories', 'forbidden'];

    /** Коды отказа по самой спецификации: показателя или значения отбора нет. */
    private const INVALID_CODES = ['invalid_query', 'invalid_arguments', 'not_defined', 'empty_ranking'];

    public function __construct(private readonly ToolRegistry $tools) {}

    /**
     * @param  array<string, mixed>  $spec  {tool, arguments, ...} — нормализованная спецификация
     */
    public function run(array $spec, ?User $user): SpecOutcome
    {
        if ($user === null) {
            return new SpecOutcome(SpecOutcome::FORBIDDEN, 'Данные открыты только вошедшим пользователям.', reason: 'guest');
        }

        $tool = $this->tools->get((string) ($spec['tool'] ?? ''));

        if ($tool === null) {
            return new SpecOutcome(SpecOutcome::UNVERIFIED, 'Инструмент расчёта сейчас недоступен, поэтому проверить не удалось.', reason: 'tool_missing');
        }

        if (! $tool->authorized($user)) {
            return new SpecOutcome(
                SpecOutcome::FORBIDDEN,
                'Эти данные вам не открыты: роль не даёт доступа к аналитике продаж. Это не значит, что продаж нет.',
                reason: 'role',
            );
        }

        $arguments = is_array($spec['arguments'] ?? null) ? $spec['arguments'] : [];

        try {
            // Запись в витрину закрыта на время расчёта, а область смотрящего ставится явно: тот же приём, что у страниц таблицы.
            $result = ClickHouseService::withoutWrites(
                fn (): array => AccessScope::runFor($user, fn (): array => $tool->execute($arguments, $user)),
            );
        } catch (DataSourceUnavailableException $e) {
            Log::warning('Spec runner: data source unavailable', ['reason' => $e->reason(), 'user_id' => $user->getKey()]);

            return $this->unverified('source');
        } catch (\Throwable $e) {
            Log::error('Spec runner: tool failed', ['error' => $e->getMessage(), 'user_id' => $user->getKey()]);

            return $this->unverified('tool_failed');
        }

        return $this->classify($result);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function classify(array $result): SpecOutcome
    {
        if (($result['success'] ?? false) !== true) {
            $code = is_string($result['code'] ?? null) ? $result['code'] : null;
            $text = is_string($result['error'] ?? null) ? $result['error'] : '';

            if ($code !== null && in_array($code, self::FORBIDDEN_CODES, true)) {
                return new SpecOutcome(SpecOutcome::FORBIDDEN, $text !== '' ? $text : 'Эти данные вам не открыты.', reason: $code);
            }

            if ($code !== null && in_array($code, self::INVALID_CODES, true)) {
                return new SpecOutcome(SpecOutcome::INVALID, $text !== '' ? $text : 'Запрос больше не подходит к данным.', reason: $code);
            }

            // Всё остальное — отсутствие ответа, а не его содержание: текст ошибки источника пользователю не показывается.
            return $this->unverified($code ?? 'tool_failed');
        }

        $data = is_array($result['data'] ?? null) ? $result['data'] : [];

        // Название отбора не нашлось в данных: расчёт не выполнялся, и нулей в результате нет. Для сохранённого запроса
        // это значит, что он больше не соответствует данным (магазин переименован, категория исчезла).
        if (! empty($data['filter_value_not_found'])) {
            return new SpecOutcome(
                SpecOutcome::INVALID,
                'Значение отбора не найдено в данных (название изменилось или такого нет). Расчёт не выполнялся: проверьте название.',
                $result,
                'filter_value_not_found',
            );
        }

        if (($data['status'] ?? null) === 'insufficient_data') {
            return new SpecOutcome(SpecOutcome::UNVERIFIED, 'Строки есть, но показатель вычислить нельзя: не хватает исходных значений.', $result, 'insufficient_data');
        }

        $rows = $data['rows'] ?? null;

        // Период целиком за пределами загруженных данных: инструмент не отдаёт ни строк, ни итогов (ноль был бы подменой),
        // а приписывает расчёт за другое окно. Здесь это окно не берётся: сравнивать с порогом число за чужой период нельзя.
        if (! empty($data['no_data_for_period'])) {
            $last = is_string($data['data_last_available_date'] ?? null) ? substr($data['data_last_available_date'], 0, 10) : '';

            return new SpecOutcome(
                SpecOutcome::EMPTY,
                'За этот период данных в витрине нет'.($last !== '' ? ': выгрузка доведена до '.NumberFormat::date($last) : '').'. Это не ноль продаж: данных ещё нет.',
                ['success' => true, 'data' => array_diff_key($data, ['latest_loaded_period' => true])] + $result,
                'no_data_for_period',
            );
        }

        if (! is_array($rows)) {
            return $this->unverified('no_rows_field');
        }

        if ($rows === []) {
            return new SpecOutcome(SpecOutcome::EMPTY, 'За этот период строк нет. Это ответ витрины, а не ноль продаж.', $result, 'empty');
        }

        return new SpecOutcome(SpecOutcome::OK, '', $result);
    }

    private function unverified(string $reason): SpecOutcome
    {
        return new SpecOutcome(
            SpecOutcome::UNVERIFIED,
            'Проверить не удалось: источник данных не ответил или запрос не выполнился. Это не значит, что данных нет — попробуйте позже.',
            reason: $reason,
        );
    }
}
