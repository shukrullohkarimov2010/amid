<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Отчёт: {{ $report?->name }}</title>
</head>
<body style="margin:0;padding:24px;background:#f4f6f4;font-family:Arial,Helvetica,sans-serif;color:#1d2a1f;">
    <div style="max-width:720px;margin:0 auto;background:#ffffff;border-radius:10px;padding:24px;">
        <p style="margin:0 0 4px;font-size:12px;letter-spacing:.04em;text-transform:uppercase;color:#5b6b5e;">Отчёт по расписанию</p>
        <h1 style="margin:0 0 4px;font-size:20px;line-height:1.3;">{{ $report?->name }}</h1>
        <p style="margin:0 0 16px;font-size:14px;color:#5b6b5e;">
            Период: {{ $result['period'] ?? '—' }}. Сформирован {{ $run->ran_at->copy()->timezone(\App\Services\Alerts\ScheduleSlots::timezone())->format('d.m.Y H:i') }}.
        </p>

        @if (($result['stale'] ?? false) === true)
            <p style="margin:0 0 16px;padding:10px 12px;background:#fff7e0;border-radius:8px;font-size:14px;line-height:1.5;color:#7a5200;">
                Внимание: данные витрины могут быть устаревшими или неполными. Подробности — ниже в пометках.
            </p>
        @endif

        @if ($run->status === \App\Models\ScheduledReportRun::STATUS_EMPTY)
            <p style="margin:0 0 16px;font-size:15px;line-height:1.5;">
                {{ $result['message'] ?? 'За период строк нет.' }}
            </p>
        @else
            <table cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;font-size:13px;">
                <thead>
                    <tr>
                        @foreach ($result['columns'] ?? [] as $column)
                            <th style="padding:8px 10px;border-bottom:2px solid #cfd8cf;text-align:{{ ($column['numeric'] ?? false) ? 'right' : 'left' }};">{{ $column['label'] }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($result['rows'] ?? [] as $row)
                        <tr>
                            @foreach ($row as $index => $cell)
                                <td style="padding:7px 10px;border-bottom:1px solid #e3e8e3;text-align:{{ (($result['columns'][$index]['numeric'] ?? false) ? 'right' : 'left') }};">{{ $cell }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
                @if (! empty($result['footer']) && count($result['rows'] ?? []) > 1)
                    <tfoot>
                        <tr>
                            @foreach ($result['footer'] as $index => $cell)
                                <td style="padding:8px 10px;font-weight:bold;text-align:{{ (($result['columns'][$index]['numeric'] ?? false) ? 'right' : 'left') }};">{{ $cell }}</td>
                            @endforeach
                        </tr>
                    </tfoot>
                @endif
            </table>

            @if (($result['truncated'] ?? false) === true)
                <p style="margin:10px 0 0;font-size:13px;color:#5b6b5e;">
                    Показаны первые {{ count($result['rows'] ?? []) }} строк из {{ $result['total_rows'] ?? '?' }}. Полный результат — в приложении.
                </p>
            @endif
        @endif

        @foreach ($result['notes'] ?? [] as $note)
            <p style="margin:12px 0 0;font-size:13px;line-height:1.5;color:#7a5200;">{{ $note }}</p>
        @endforeach

        @if (! empty($result['method']))
            <p style="margin:16px 0 0;font-size:13px;line-height:1.5;color:#5b6b5e;">{{ $result['method'] }}</p>
        @endif

        <p style="margin:12px 0 0;font-size:13px;line-height:1.5;">
            <a href="{{ $url }}" style="color:#2b6e1f;">Открыть отчёты в приложении</a>
        </p>
    </div>
</body>
</html>
