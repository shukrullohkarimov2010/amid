<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Состояние выгрузки подключённой базы в витрину.
 *
 * Выгрузка идёт в отдельном процессе, минуты или десятки минут, и пока она идёт,
 * чат обязан об этом знать и говорить. Состояние лежит в кэше, общем для веб-
 * процесса и процесса выгрузки.
 *
 * Одновременно идёт не больше одной выгрузки: две, пишущие в одни таблицы,
 * удвоили бы продажи.
 *
 * Живой процесс отмечается пульсом. Прежде «идёт загрузка» держалась шесть часов
 * после смерти процесса — единственным признаком жизни был срок замка, и упавшая
 * выгрузка выглядела работающей полдня, блокируя новую. Теперь процесс, не
 * подавший сигнала десять минут, считается остановленным, а его замок снимается
 * следующей выгрузкой.
 *
 * Контрольная точка хранит, до какого дня продажи уже загружены и сверены,
 * чтобы оборвавшуюся выгрузку продолжить, а не начинать заново.
 */
final class MartSync
{
    private const STATUS_KEY = 'mart-sync:status';

    private const LOCK_KEY = 'mart-sync:lock';

    private const CHECKPOINT_KEY = 'mart-sync:checkpoint';

    private const REPORT_KEY = 'mart-sync:report';

    /** Замок живёт дольше самой долгой мыслимой выгрузки и сам отпускается по сроку. */
    private const LOCK_SECONDS = 6 * 3600;

    private const STATUS_TTL_SECONDS = 7 * 86400;

    /** Сколько живёт контрольная точка: дальше витрина-«наполовину» устарела бы, и докачка теряет смысл. */
    private const CHECKPOINT_TTL_SECONDS = 3 * 86400;

    /** Сколько без пульса процесс ещё считается живым. */
    public const STALE_SECONDS = 600;

    private ?Lock $lock = null;

    /**
     * Занять выгрузку. false — другая уже идёт.
     */
    public function begin(string $source): bool
    {
        $lock = Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS);

        if (! $lock->get()) {
            // Замок держит процесс, который давно не подаёт признаков жизни, —
            // он не отпустит его никогда. Снимаем и берём заново.
            if ($this->status() !== null && ! $this->isRunning()) {
                $lock->forceRelease();
                $lock = Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS);

                if (! $lock->get()) {
                    return false;
                }
            } else {
                return false;
            }
        }

        $this->lock = $lock;

        $this->put([
            'state' => 'running',
            'source' => $source,
            'started_at' => now()->toIso8601String(),
            'heartbeat_at' => now()->toIso8601String(),
            'stage' => 'подготовка',
        ]);

        return true;
    }

    /**
     * Занять выгрузку «тихо»: тот же замок, но без состояния «идёт загрузка».
     *
     * Автообновление витрины идёт каждые несколько минут и касается последних
     * дней. Занимай оно замок обычным begin(), чат каждые пять минут писал бы
     * «сейчас идёт загрузка, цифры могут быть неполными» — а они полны. Замок
     * при этом общий: полная загрузка не начнётся поверх обновления, и
     * обновление не начнётся поверх полной загрузки.
     */
    public function beginQuiet(int $seconds = 1800): bool
    {
        // Полная загрузка пишет состояние «идёт» вместе с замком: если оно живо —
        // обновлять нечего, витрина наполняется целиком.
        if ($this->isRunning()) {
            return false;
        }

        $lock = Cache::lock(self::LOCK_KEY, $seconds);

        if (! $lock->get()) {
            return false;
        }

        $this->lock = $lock;

        return true;
    }

    /** Отпустить замок, занятый beginQuiet(). */
    public function releaseQuiet(): void
    {
        $this->release();
    }

    /**
     * Сбросить кэши, не потеряв состояние загрузки.
     *
     * Кэши инструментов хранят ответы прежней витрины, и после дозагрузки их
     * надо сбросить. Но общий сброс стирает и ход загрузки, и итог сверки, и
     * контрольную точку — а они лежат в том же кэше и нужны странице «Источник
     * данных». Поэтому они читаются до сброса и возвращаются после него.
     */
    public function flushCaches(): void
    {
        $keep = [
            self::STATUS_KEY => [Cache::get(self::STATUS_KEY), self::STATUS_TTL_SECONDS],
            self::REPORT_KEY => [Cache::get(self::REPORT_KEY), self::STATUS_TTL_SECONDS],
            self::CHECKPOINT_KEY => [Cache::get(self::CHECKPOINT_KEY), self::CHECKPOINT_TTL_SECONDS],
        ];

        Cache::flush();

        foreach ($keep as $key => [$value, $ttl]) {
            if ($value !== null) {
                Cache::put($key, $value, $ttl);
            }
        }
    }

    /**
     * Стадия работы; заодно и пульс.
     */
    public function progress(string $stage, ?int $done = null, ?int $total = null): void
    {
        $status = $this->status();

        if (($status['state'] ?? null) !== 'running') {
            return;
        }

        $next = [...$status, 'stage' => $stage, 'heartbeat_at' => now()->toIso8601String()];

        // Счётная часть этапа («продажи: 120 из 730 дней») запоминает первую точку замера: темп
        // считается между первой и последней, а не от начала всей выгрузки, где справочники
        // и остатки идут совсем с другой скоростью. Этап без чисел сбрасывает замер.
        if ($done !== null && $total !== null && $total > 0) {
            $first = is_array($status['units'] ?? null) ? $status['units'] : null;

            $next['units'] = [
                'done' => $done,
                'total' => $total,
                'first_done' => $first['first_done'] ?? $done,
                'first_at' => $first['first_at'] ?? now()->toIso8601String(),
            ];
        } else {
            unset($next['units']);
        }

        $this->put($next);
    }

    /**
     * Сколько минут осталось, по темпу счётной части загрузки; null — оценить пока не по чему.
     *
     * Нужны две точки замера: до первой пачки дней темп неизвестен, и называть число значило
     * бы выдумывать. Округление вверх: «осталось 0 минут» при идущей загрузке читается как сбой.
     * 0 означает «меньше минуты».
     */
    public function estimateMinutes(): ?int
    {
        $units = $this->status()['units'] ?? null;

        if (! is_array($units)) {
            return null;
        }

        $done = (int) ($units['done'] ?? 0);
        $total = (int) ($units['total'] ?? 0);
        $first = (int) ($units['first_done'] ?? $done);
        $startedAt = is_string($units['first_at'] ?? null) ? strtotime($units['first_at']) : false;

        if ($total <= 0 || $startedAt === false || $done <= $first) {
            return null;
        }

        $elapsed = max(1, now()->getTimestamp() - $startedAt);
        $seconds = ($total - $done) / (($done - $first) / $elapsed);

        return $seconds <= 60 ? 0 : (int) ceil($seconds / 60);
    }

    /**
     * Только пульс: «процесс жив», без смены стадии.
     */
    public function heartbeat(): void
    {
        $status = $this->status();

        if (($status['state'] ?? null) !== 'running') {
            return;
        }

        $this->put([...$status, 'heartbeat_at' => now()->toIso8601String()]);
    }

    /**
     * @param  array<string, mixed>|null  $report  итог сверки: что загружено и совпало ли с источником
     */
    public function finish(int $salesRows, ?string $source = null, ?array $report = null): void
    {
        $status = $this->status() ?? [];

        $this->put([
            'state' => 'done',
            'source' => $source ?? $status['source'] ?? '',
            'started_at' => $status['started_at'] ?? null,
            'finished_at' => now()->toIso8601String(),
            'sales_rows' => $salesRows,
            'report' => $report,
        ]);

        $this->clearCheckpoint();
        $this->release();

        // Отметка происхождения кэшируется на пять минут. Без сброса предупреждение
        // «витрина заполняется» висело бы ещё пять минут после окончания загрузки.
        MartOrigin::forgetCache();
    }

    /**
     * Неудача: контрольная точка остаётся — выгрузку можно продолжить.
     */
    public function fail(string $message): void
    {
        $status = $this->status() ?? [];

        // Полный текст — в журнал: в чат и в ответы пользователям он не идёт (MartOrigin, ConnectedSource).
        Log::warning('Загрузка витрины завершилась ошибкой', [
            'source' => $status['source'] ?? '',
            'stage' => $status['stage'] ?? null,
            'error' => $message,
        ]);

        $this->put([
            'state' => 'failed',
            'source' => $status['source'] ?? '',
            'started_at' => $status['started_at'] ?? null,
            'finished_at' => now()->toIso8601String(),
            'message' => mb_substr($message, 0, 500),
        ]);

        $this->release();
    }

    /**
     * @return array{state: string, source?: string, started_at?: ?string, heartbeat_at?: string, finished_at?: string, stage?: string, sales_rows?: int, message?: string, report?: array<string, mixed>|null}|null
     */
    public function status(): ?array
    {
        $status = Cache::get(self::STATUS_KEY);

        return is_array($status) ? $status : null;
    }

    public function isRunning(): bool
    {
        $status = $this->status();

        if (($status['state'] ?? null) !== 'running') {
            return false;
        }

        $seen = $status['heartbeat_at'] ?? $status['started_at'] ?? null;
        $at = is_string($seen) ? strtotime($seen) : false;

        return $at === false || (now()->getTimestamp() - $at) < self::STALE_SECONDS;
    }

    /**
     * Состояние «идёт», но пульса давно нет: процесс погиб, не сообщив об этом.
     */
    public function isStalled(): bool
    {
        return ($this->status()['state'] ?? null) === 'running' && ! $this->isRunning();
    }

    /**
     * @param  array<string, mixed>  $checkpoint
     */
    public function saveCheckpoint(array $checkpoint): void
    {
        Cache::put(self::CHECKPOINT_KEY, $checkpoint, self::CHECKPOINT_TTL_SECONDS);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function checkpoint(): ?array
    {
        $checkpoint = Cache::get(self::CHECKPOINT_KEY);

        return is_array($checkpoint) ? $checkpoint : null;
    }

    public function clearCheckpoint(): void
    {
        Cache::forget(self::CHECKPOINT_KEY);
    }

    /**
     * Итог сверки последней выгрузки: сохраняется отдельно от состояния, потому что
     * состояние перезаписывается на каждой стадии, а отчёт нужен в конце.
     *
     * @param  array<string, mixed>  $report
     */
    public function saveReport(array $report): void
    {
        Cache::put(self::REPORT_KEY, $report, self::STATUS_TTL_SECONDS);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function report(): ?array
    {
        $report = Cache::get(self::REPORT_KEY);

        return is_array($report) ? $report : null;
    }

    /**
     * @param  array<string, mixed>  $status
     */
    private function put(array $status): void
    {
        Cache::put(self::STATUS_KEY, $status, self::STATUS_TTL_SECONDS);
    }

    private function release(): void
    {
        $this->lock?->release();
        $this->lock = null;
    }
}
