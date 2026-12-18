<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Оповещение: {{ $rule?->name }}</title>
</head>
<body style="margin:0;padding:24px;background:#f4f6f4;font-family:Arial,Helvetica,sans-serif;color:#1d2a1f;">
    <div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:10px;padding:24px;">
        <p style="margin:0 0 4px;font-size:12px;letter-spacing:.04em;text-transform:uppercase;color:#5b6b5e;">Оповещение</p>
        <h1 style="margin:0 0 16px;font-size:20px;line-height:1.3;">{{ $rule?->name }}</h1>

        <p style="margin:0 0 16px;font-size:15px;line-height:1.5;">{{ $event->message }}</p>

        @if ($event->data_stale)
            <p style="margin:0 0 16px;padding:10px 12px;background:#fff7e0;border-radius:8px;font-size:14px;line-height:1.5;color:#7a5200;">
                Внимание: данные витрины могут быть устаревшими или неполными
                @if ($event->data_last_date)
                    (последние данные за {{ $event->data_last_date->format('d.m.Y') }})
                @endif
                . Значение стоит перепроверить.
            </p>
        @endif

        @if ($details !== [])
            <table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;font-size:14px;">
                @foreach ($details as $label => $value)
                    <tr>
                        <td style="padding:8px 0;border-top:1px solid #e3e8e3;color:#5b6b5e;width:40%;">{{ $label }}</td>
                        <td style="padding:8px 0;border-top:1px solid #e3e8e3;font-weight:bold;">{{ $value }}</td>
                    </tr>
                @endforeach
            </table>
        @endif

        <p style="margin:20px 0 0;font-size:13px;line-height:1.5;color:#5b6b5e;">
            Как получено: значение посчитано приложением по данным витрины под правами владельца правила, не языковой моделью.
        </p>
        <p style="margin:12px 0 0;font-size:13px;line-height:1.5;">
            <a href="{{ $url }}" style="color:#2b6e1f;">Открыть оповещения</a>
            — там можно отметить событие прочитанным, изменить порог или выключить правило.
        </p>
    </div>
</body>
</html>
