<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\ScheduledReportRun;
use App\Services\Dashboards\DashboardExporter;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

/**
 * Письмо с отчётом по расписанию: таблица результата в теле письма и те же строки вложением CSV.
 *
 * Уходит только владельцу отчёта; в таблице то, что инструмент вернул по его правам. Пустой результат так и называется
 * («за период строк нет»), нулей вместо него не рисуется.
 */
final class ScheduledReportMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly ScheduledReportRun $run) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Отчёт: '.(string) ($this->run->report?->name ?? 'по расписанию'));
    }

    public function content(): Content
    {
        return new Content(
            view: 'alerts.mail.report',
            with: [
                'report' => $this->run->report,
                'run' => $this->run,
                'result' => (array) ($this->run->result ?? []),
                'url' => route('alerts.index'),
            ],
        );
    }

    /**
     * Таблица лежит прямо в теле письма, а те же строки числами — вложением CSV: его открывают в Excel и считают дальше.
     *
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        $table = ((array) ($this->run->result ?? []))['export'] ?? null;

        if (! is_array($table) || ! is_array($table['columns'] ?? null) || $table['columns'] === []) {
            return [];
        }

        $name = (Str::slug(mb_substr((string) ($this->run->report?->name ?? 'report'), 0, 60), '-', 'ru') ?: 'report').'-'.($this->run->ran_at?->format('Y-m-d') ?? now()->format('Y-m-d')).'.csv';

        return [
            Attachment::fromData(fn (): string => app(DashboardExporter::class)->csv($table), $name)->withMime('text/csv'),
        ];
    }
}
