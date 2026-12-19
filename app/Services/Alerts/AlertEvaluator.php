<?php

declare(strict_types=1);

namespace App\Services\Alerts;

use App\Mail\AlertTriggeredMail;
use App\Models\AlertEvent;
use App\Models\AlertRule;
use App\Services\Dashboards\ResultNotes;
use App\Services\Dashboards\ResultTable;
use App\Services\Dashboards\SpecOutcome;
use App\Services\Dashboards\WidgetSpec;
use App\Services\Dashboards\WidgetSpecRunner;
use App\Support\Measures;
use App\Support\NumberFormat;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Проверка одного правила: посчитать, сравнить с порогом, записать состояние и (если нужно) событие.
 *
 * Считает тот же код, что отвечает в чате, под правами ВЛАДЕЛЬЦА правила. Три исхода строго раздельны:
 *  - ok         — значение получено и условие не выполнено;
 *  - triggered  — значение получено и условие выполнено;
 *  - unverified — значения нет: источник недоступен, данные владельцу не открыты, строк за период нет, запрос устарел.
 * «Не проверено» никогда не превращается ни в «ок», ни в «сработало»: по пустым данным не делается ни тот, ни другой вывод.
 *
 * Повторы: сработавшее правило не плодит событий, пока состояние не вернулось в норму или не прошло `cooldown_minutes`.
 * Сбой источника посреди эпизода эпизод не прерывает (`last_known_state` хранит последнее достоверное состояние).
 */
final class AlertEvaluator
{
    private const MESSAGE_LIMIT = 500;

    /** @var array<string, string> */
    private const OPERATOR_WORDS = [
        '<' => 'меньше',
        '<=' => 'не больше',
        '>' => 'больше',
        '>=' => 'не меньше',
        '=' => 'равно',
        '!=' => 'не равно',
    ];

    public function __construct(private readonly WidgetSpecRunner $runner) {}

    /**
     * Проверить правило. Возвращает созданное событие или null, если событие не нужно (ок или повтор в пределах cooldown).
     */
    public function check(AlertRule $rule, ?CarbonInterface $now = null): ?AlertEvent
    {
        $now ??= now();
        $outcome = $this->runner->run((array) $rule->spec, $rule->owner);

        $value = null;
        $problem = null;
        $data = $outcome->data();

        if (! $outcome->isOk()) {
            $problem = $this->problemOf($outcome);
        } elseif (($data['period']['shifted'] ?? false) === true) {
            // Инструмент не нашёл данных за названный период и посчитал ближайшее загруженное окно («вчера» → последний
            // загруженный день). Порог относится к названному периоду, и сравнивать его с числом за другой день нельзя:
            // получился бы «ок» или «сработало» по чужим данным.
            $problem = $this->shiftedPeriodProblem($data);
        } elseif (($dimensions = (array) ($data['dimensions'] ?? [])) !== []) {
            $problem = 'правило должно сравнивать одно число, а запрос вернул разрез по '.implode(', ', array_map('strval', $dimensions));
        } else {
            $value = $this->valueOf($data, $rule->measure);

            if ($value === null) {
                $problem = 'показатель не удалось вычислить: нет исходных значений';
            }
        }

        $state = $problem !== null
            ? AlertRule::STATE_UNVERIFIED
            : ($this->compare((float) $value, $rule->operator, (float) $rule->threshold) ? AlertRule::STATE_TRIGGERED : AlertRule::STATE_OK);

        $previousState = $rule->last_state;
        $previousKnown = $rule->last_known_state;
        $previousEventAt = $rule->last_event_at;

        $rule->forceFill([
            'last_checked_at' => $now,
            'last_state' => $state,
            'last_value' => $state === AlertRule::STATE_UNVERIFIED ? null : $value,
            'last_error' => $problem !== null ? mb_substr($problem, 0, 500) : null,
        ]);

        if ($state !== AlertRule::STATE_UNVERIFIED) {
            $rule->last_known_state = $state;
        }

        $event = null;

        if ($state === AlertRule::STATE_TRIGGERED) {
            $newEpisode = $previousKnown !== AlertRule::STATE_TRIGGERED;
            $cooldownOver = $previousEventAt === null || $previousEventAt->copy()->addMinutes((int) $rule->cooldown_minutes)->lessThanOrEqualTo($now);

            if ($newEpisode || $cooldownOver) {
                $event = $this->recordTriggered($rule, (float) $value, $data, $now);
                $rule->last_event_at = $now;
            }
        } elseif ($state === AlertRule::STATE_UNVERIFIED && $previousState !== AlertRule::STATE_UNVERIFIED) {
            $event = $this->recordUnverified($rule, (string) $problem, $now);
        }

        $rule->save();

        if ($event !== null && $state === AlertRule::STATE_TRIGGERED) {
            $this->deliver($rule, $event);
        }

        return $event;
    }

    /**
     * Условие «значение — оператор — порог».
     */
    public function compare(float $value, string $operator, float $threshold): bool
    {
        // Порог хранится с четырьмя знаками: сравнение на равенство идёт на той же точности.
        $left = round($value, 4);
        $right = round($threshold, 4);

        return match ($operator) {
            '<' => $left < $right,
            '<=' => $left <= $right,
            '>' => $left > $right,
            '>=' => $left >= $right,
            '=' => $left === $right,
            '!=' => $left !== $right,
            default => false,
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function valueOf(array $data, string $measure): ?float
    {
        $row = $data['rows'][0] ?? null;

        if (! is_array($row) || ! isset($row[$measure]) || ! is_numeric($row[$measure])) {
            return null;
        }

        return (float) $row[$measure];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function shiftedPeriodProblem(array $data): string
    {
        $requested = is_string($data['period']['requested_label'] ?? null) ? $data['period']['requested_label'] : 'названный период';
        $last = is_string($data['data_last_available_date'] ?? null) ? substr($data['data_last_available_date'], 0, 10) : '';

        return sprintf(
            'данные за период «%s» ещё не загружены%s: сравнивать порог с числом за другой период нельзя',
            $requested,
            $last !== '' ? ', витрина доходит до '.NumberFormat::date($last) : '',
        );
    }

    private function problemOf(SpecOutcome $outcome): string
    {
        return match ($outcome->status) {
            SpecOutcome::FORBIDDEN => 'владельцу правила эти данные больше не открыты ('.$this->shorten($outcome->message).')',
            SpecOutcome::EMPTY => 'за период данных в витрине нет, сравнить с порогом нечего',
            SpecOutcome::INVALID => 'запрос правила больше не подходит к данным ('.$this->shorten($outcome->message).')',
            default => 'источник данных недоступен или не ответил вовремя',
        };
    }

    private function shorten(string $text): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return mb_strlen($text) > 200 ? mb_substr($text, 0, 197).'…' : rtrim($text, '.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function recordTriggered(AlertRule $rule, float $value, array $data, CarbonInterface $now): AlertEvent
    {
        $meta = is_array($data['measures'][$rule->measure] ?? null) ? $data['measures'][$rule->measure] : [];
        $label = is_string($meta['label'] ?? null) ? $meta['label'] : (Measures::TITLES[$rule->measure] ?? $rule->measure);
        $unit = is_string($meta['unit'] ?? null) ? $meta['unit'] : null;
        $period = is_array($data['period'] ?? null) && is_string($data['period']['label'] ?? null)
            ? ' за '.WidgetSpec::afterFor($data['period']['label'])
            : (isset($rule->spec['arguments']['period']) ? ' за '.WidgetSpec::afterFor(WidgetSpec::periodLabel((array) $rule->spec['arguments'])) : ' на текущий момент');
        $notes = ResultNotes::describe($data);

        $message = sprintf(
            '%s%s — %s. Сработало условие «%s %s».',
            $this->upperFirst($label),
            $period,
            ResultTable::formatValue($rule->measure, $value, $unit),
            self::OPERATOR_WORDS[$rule->operator] ?? $rule->operator,
            ResultTable::formatValue($rule->measure, (float) $rule->threshold, $unit),
        );

        if ($notes['notes'] !== []) {
            $message .= ' '.implode(' ', $notes['notes']);
        }

        return AlertEvent::query()->create([
            'rule_id' => $rule->getKey(),
            'state' => 'triggered',
            'value' => $value,
            'message' => $message,
            'data_stale' => $notes['stale'],
            'data_last_date' => $notes['last_date'],
            'triggered_at' => $now,
            // Правило без канала «в приложении» событие хранит как журнал, но колокольчик им не беспокоит.
            'read_at' => $rule->showsInApp() ? null : $now,
        ]);
    }

    private function recordUnverified(AlertRule $rule, string $problem, CarbonInterface $now): AlertEvent
    {
        return AlertEvent::query()->create([
            'rule_id' => $rule->getKey(),
            'state' => 'unverified',
            'value' => null,
            'message' => mb_substr('Правило «'.$rule->name.'» проверить не удалось: '.$problem.'. Это не значит ни что условие выполнено, ни что оно не выполнено — состояние неизвестно.', 0, self::MESSAGE_LIMIT * 2),
            'data_stale' => false,
            'data_last_date' => null,
            'triggered_at' => $now,
            'read_at' => $rule->showsInApp() ? null : $now,
        ]);
    }

    /**
     * Письмо владельцу. Сбой отправки не роняет проверку: он пишется в `mail_error`, а событие в приложении остаётся.
     */
    private function deliver(AlertRule $rule, AlertEvent $event): void
    {
        if (! $rule->sendsMail()) {
            return;
        }

        $owner = $rule->owner;

        if ($owner === null || trim((string) $owner->email) === '') {
            $event->forceFill(['mail_error' => 'У владельца правила не указана почта.'])->save();

            return;
        }

        try {
            $event->setRelation('rule', $rule);
            Mail::to($owner)->send(new AlertTriggeredMail($event));
            // Письмо ушло из приложения; дошло ли оно до ящика — зависит от драйвера: «log» ничего не доставляет.
            $event->forceFill(MailDelivery::works() ? ['mail_sent_at' => now(), 'mail_error' => null] : ['mail_error' => MailDelivery::NOT_CONFIGURED])->save();
        } catch (\Throwable $e) {
            Log::warning('Alert mail was not sent', ['rule_id' => $rule->getKey(), 'error' => $e->getMessage()]);
            $event->forceFill(['mail_error' => mb_substr($e->getMessage() !== '' ? $e->getMessage() : $e::class, 0, 500)])->save();
        }
    }

    private function upperFirst(string $text): string
    {
        return mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1);
    }

    /**
     * Условие словами: «меньше 1 000 сомони».
     */
    public static function conditionText(AlertRule $rule): string
    {
        return (self::OPERATOR_WORDS[$rule->operator] ?? $rule->operator).' '.ResultTable::formatValue($rule->measure, (float) $rule->threshold);
    }
}
