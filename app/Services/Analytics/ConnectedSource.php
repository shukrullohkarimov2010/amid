<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Models\OneCSetting;
use App\Models\User;
use App\Support\DateLabel;
use Throwable;

/**
 * Что подключено к чату: какая база и какой она природы, — для показа человеку.
 *
 * Отвечает на два разных вопроса и не смешивает их. «Подключено» — то, что
 * задано на странице настроек. «Витрина выгружена из» — то, чем витрина
 * наполнена на самом деле (MartOrigin). Они расходятся, когда адрес сменили,
 * а выгрузку ещё не делали, и тогда чат отвечает числами прежней базы; это
 * и нужно показать читателю, а не оставлять на сноске в конце ответа.
 *
 * Пароль и логин сюда не попадают никогда. Адрес сервера видит только
 * администратор: имя и тип базы нужны всем, устройство сети — нет.
 */
final class ConnectedSource
{
    public function __construct(
        private readonly MartOrigin $origin,
        private readonly MartSync $sync,
    ) {}

    /**
     * @return array{
     *     configured: bool,
     *     label: string,
     *     connections: list<array{kind: string, type: string, name: string, server: ?string}>,
     *     mart: array{type: string, name: string, server: ?string, exported_at: string}|null,
     *     mismatched: bool,
     *     sync: array{state: string, source?: string, stage?: string, sales_rows?: int, message?: string, finished_at?: string, verified?: bool, summary?: string}|null,
     *     can_sync: bool
     * }
     */
    public function describe(?User $viewer): array
    {
        $showServer = $viewer?->hasRole('admin') === true;
        $settings = $this->settings();
        $connections = [];

        if ($settings?->hasMysqlConnection()) {
            $driver = $settings->sqlDriver();

            $connections[] = [
                'kind' => 'sql',
                'type' => OneCSetting::SQL_DRIVERS[$driver] ?? 'SQL',
                'name' => (string) $settings->mysql_database,
                'server' => $showServer ? $settings->mysql_host.':'.$settings->sqlPort() : null,
            ];
        }

        $httpUrl = $settings?->base_url ?? config('services.one_c.base_url');

        if (is_string($httpUrl) && $httpUrl !== '') {
            $connections[] = [
                'kind' => 'http',
                'type' => '1С',
                'name' => $this->hostAndPath($httpUrl),
                'server' => null,
            ];
        }

        $recorded = $this->origin->recorded();

        return [
            'configured' => $connections !== [],
            'label' => $connections === []
                ? 'База не подключена'
                : $connections[0]['type'].' · '.$connections[0]['name'],
            'connections' => $connections,
            'mart' => ($recorded === null || $recorded['base_url'] === '') ? null : $this->martFrom($recorded, $showServer),
            'mismatched' => $this->origin->mismatched(),
            'sync' => $this->syncStatus($showServer),
            // Автообновление: включено ли и когда в последний раз подтянуло свежее.
            'refresh' => [
                'enabled' => (bool) config('one-c.auto_refresh', true),
                'last' => $this->refreshOutcome($showServer),
            ],
            // Запустить загрузку вправе тот, кто вправе менять подключение.
            'can_sync' => $showServer && $connections !== [],
        ];
    }

    /**
     * Ход загрузки данных в витрину; служебные поля наружу не выходят.
     *
     * @return array{state: string, source?: string, stage?: string, sales_rows?: int, message?: string, finished_at?: string}|null
     */
    private function syncStatus(bool $technical): ?array
    {
        $status = $this->sync->status();

        if ($status === null) {
            return null;
        }

        if ($status['state'] === 'running' && ! $this->sync->isRunning()) {
            return [
                'state' => 'failed',
                'message' => sprintf(
                    'Загрузка остановилась: процесс не подаёт признаков жизни больше %d минут. Запустите её ещё раз — она продолжится с того места, где оборвалась.',
                    intdiv(MartSync::STALE_SECONDS, 60),
                ),
            ];
        }

        $shown = array_intersect_key($status, array_flip(['state', 'source', 'stage', 'sales_rows', 'message', 'finished_at']));

        // Текст неудачи — это сообщение исключения: пути сервера, коды СУБД, имена таблиц. Его видит тот,
        // кому открыта страница «1С» (администратор); остальным — короткая фраза без подробностей.
        if (! $technical) {
            if (($shown['state'] ?? null) === 'failed') {
                $shown['message'] = MartOrigin::FAILED_PUBLIC_MESSAGE;
            } else {
                unset($shown['message']);
            }

            // Итог сверки со счётчиками строк источника — тоже для администратора; обычному пользователю достаточно «сверено».
            if (is_array($status['report'] ?? null)) {
                $shown['verified'] = (bool) ($status['report']['verified'] ?? false);
            }

            return $shown;
        }

        // Итог сверки: чтобы «загружено» означало «загружено и совпало с источником», а не «процесс закончился».
        if (is_array($status['report'] ?? null)) {
            $shown['verified'] = (bool) ($status['report']['verified'] ?? false);
            $shown['summary'] = (string) ($status['report']['summary'] ?? '');
        }

        return $shown;
    }

    /**
     * Итог последнего автообновления; текст неудачи — только администратору.
     *
     * @return array<string, mixed>|null
     */
    private function refreshOutcome(bool $technical): ?array
    {
        $last = MartRefresher::last();

        if ($last === null || $technical) {
            return $last;
        }

        $last['message'] = ($last['state'] ?? null) === 'failed' ? MartOrigin::FAILED_PUBLIC_MESSAGE : '';

        return $last;
    }

    private function settings(): ?OneCSetting
    {
        try {
            return OneCSetting::getActive();
        } catch (Throwable) {
            // Таблицы настроек может не быть: чат от этого не должен падать.
            return null;
        }
    }

    /**
     * @param  array{finished_at: string, base_url: string, sales_rows: int}  $recorded
     * @return array{type: string, name: string, server: ?string, exported_at: string}
     */
    private function martFrom(array $recorded, bool $showServer): array
    {
        $parts = parse_url($recorded['base_url']);
        $scheme = is_array($parts) ? (string) ($parts['scheme'] ?? '') : '';

        $isSql = in_array($scheme, ['mysql', 'pgsql', 'sqlsrv'], true);

        return [
            'type' => $isSql ? (OneCSetting::SQL_DRIVERS[$scheme] ?? 'SQL') : '1С',
            'name' => $isSql
                ? ltrim((string) ($parts['path'] ?? ''), '/')
                : $this->hostAndPath($recorded['base_url']),
            'server' => $isSql && $showServer
                ? ($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '')
                : null,
            'exported_at' => DateLabel::stored($recorded['finished_at'])->format('d.m.Y H:i'),
        ];
    }

    /**
     * Адрес без схемы, логина и пароля: «host/путь».
     */
    private function hostAndPath(string $url): string
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['host'])) {
            // Логин и пароль в разобранный адрес не попадают и в неразобранный тоже.
            return (string) preg_replace('#//[^@/]*@#', '//', $url);
        }

        return $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? '');
    }
}
