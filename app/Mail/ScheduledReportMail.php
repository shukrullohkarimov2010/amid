<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\ScheduledReportRun;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Письмо с отчётом по расписанию: таблица результата прямо в теле письма, без вложений.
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
     * Вложений в первой версии нет: таблица лежит прямо в теле письма.
     *
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [];
    }
}
