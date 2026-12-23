<?php

declare(strict_types=1);

namespace App\Services\Alerts;

/**
 * Доходят ли письма приложения до почтового ящика.
 *
 * Драйверы `log`, `array` и `null` письмо «отправляют» без ошибки, но в ящик оно не попадает: `log` пишет его в журнал,
 * остальные выбрасывают. Принять это за доставку — значит написать «письмо отправлено» там, где человек ничего не получит.
 */
final class MailDelivery
{
    public const NOT_CONFIGURED = 'Почта не настроена: письма пишутся в журнал приложения и никуда не отправляются. Администратору нужно указать почтовый сервер в настройках приложения.';

    /** Драйверы, после которых письма нет в ящике. */
    private const SILENT_TRANSPORTS = ['log', 'array', 'null'];

    public static function works(): bool
    {
        $default = (string) config('mail.default');
        $transport = (string) config('mail.mailers.'.$default.'.transport', $default);

        return ! in_array($transport, self::SILENT_TRANSPORTS, true);
    }
}
