<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Заголовки безопасности для каждого ответа приложения.
 *
 * Nginx из docker/nginx их тоже ставит, но приложение запускают и без него (php artisan serve,
 * Apache, OSPanel), и тогда страница уходит без защиты от встраивания в чужой кадр и подмены типа файла.
 * Заголовки, уже выставленные выше по цепочке, не перезаписываются.
 *
 * Микрофон разрешён только самому сайту: он нужен голосовому вводу чата. Камера и геолокация закрыты совсем.
 *
 * Content-Security-Policy здесь намеренно нет: страница чата несёт скрипты прямо в разметке, и политика
 * без 'unsafe-inline' её сломает. Политика остаётся на уровне nginx, где её видно и можно настроить.
 */
final class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'geolocation=(), microphone=(self), camera=()',
        ];

        // HSTS только по защищённому соединению: по http он ничего не значит, а на локальной
        // машине закрепил бы браузеру https для localhost.
        if ($request->isSecure() && app()->environment('production')) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }
}
