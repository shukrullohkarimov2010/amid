<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\AlertEvent;
use App\Services\Alerts\AlertEvaluator;
use App\Services\Alerts\ScheduleSlots;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Dashboards\ResultTable;
use App\Services\Dashboards\WidgetSpec;
use App\Support\Measures;
use App\Support\NumberFormat;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Письмо «сработало правило оповещения»: что случилось, значение, условие, период и пометки об устаревших данных.
 *
 * Уходит только владельцу правила и содержит ровно то, что уже есть в результате расчёта по его правам. Без вложений.
 */
final class AlertTriggeredMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly AlertEvent $event) {}

    public function envelope(): Envelope
    {
        $name = (string) ($this->event->rule?->name ?? 'правило');

        return new Envelope(subject: ($this->event->data_stale ? 'Оповещение (данные устарели): ' : 'Оповещение: ').$name);
    }

    public function content(): Content
    {
        $rule = $this->event->rule;
        $details = [];

        if ($rule !== null) {
            $arguments = (array) ($rule->spec['arguments'] ?? []);
            $table = (string) ($arguments['table'] ?? AnalyticsSchema::TABLE_SALES);

            try {
                $label = (string) app(AnalyticsSchema::class)->measure($table, $rule->measure)['label'];
            } catch (\Throwable) {
                $label = Measures::TITLES[$rule->measure] ?? $rule->measure;
            }

            // Время — по поясу компании, как на страницах и в расписании, а не по UTC приложения.
            $checkedAt = $this->event->triggered_at->copy()->timezone(ScheduleSlots::timezone());

            $details = [
                'Показатель' => $label,
                'Значение' => $this->event->value === null ? '—' : ResultTable::formatValue($rule->measure, $this->event->value),
                'Условие' => AlertEvaluator::conditionText($rule),
                'Период' => WidgetSpec::periodLabel($arguments),
                'Проверено' => NumberFormat::date($checkedAt->format('Y-m-d')).' '.$checkedAt->format('H:i'),
            ];
        }

        return new Content(
            view: 'alerts.mail.triggered',
            with: [
                'rule' => $rule,
                'event' => $this->event,
                'details' => $details,
                'url' => route('alerts.index'),
            ],
        );
    }

    /**
     * Вложений в первой версии нет: таблица лежит прямо в теле письма.
     *
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [];
    }
}
