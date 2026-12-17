<?php

declare(strict_types=1);

namespace App\Services\Analytics;

use App\Exceptions\DataSourceUnavailableException;

/**
 * Помнит, что чтение витрины упало во время текущего вопроса.
 *
 * Поиск товара, категории и магазина глотает отказ источника и продолжает как «такой сущности нет»:
 * вопрос, который источник не смог проверить, превращался в «не понял» или «уточните». Один и тот же
 * вопрос получал разный смысл в зависимости от того, успел ли ответить ClickHouse. Здесь отказ
 * фиксируется в одном месте, чтобы итоговый ответ мог назвать настоящую причину.
 */
final class SourceHealth
{
    /** Сколько повторов чтения разрешено на один вопрос: хватает на случайный сбой, не растягивает ответ при упавшем источнике. */
    private const MAX_RETRIES_PER_QUESTION = 3;

    /** @var list<string> причины отказов за текущий вопрос */
    private array $reasons = [];

    private int $retries = 0;

    /**
     * Начать новый вопрос: отказы прошлого вопроса к нему не относятся.
     */
    public function begin(): void
    {
        $this->reasons = [];
        $this->retries = 0;
    }

    /**
     * Стоит ли повторять чтение после случайного отказа. Если в этом вопросе источник уже отказал окончательно,
     * он лежит, а не моргнул: паузы перед каждым следующим чтением только растянули бы ответ.
     */
    public function mayRetry(): bool
    {
        return $this->reasons === [] && $this->retries < self::MAX_RETRIES_PER_QUESTION;
    }

    public function retryStarted(): void
    {
        $this->retries++;
    }

    public function note(DataSourceUnavailableException $failure): void
    {
        $this->reasons[] = $failure->reason();
    }

    public function hadFailure(): bool
    {
        return $this->reasons !== [];
    }

    /**
     * Все отказы — таймауты: источник жив, не уложился тяжёлый запрос. Совет у таких отказов другой.
     */
    public function onlyTimeouts(): bool
    {
        return $this->reasons !== [] && array_diff($this->reasons, [DataSourceUnavailableException::REASON_TIMEOUT]) === [];
    }

    /**
     * Отказы, которые не говорят о смысле вопроса: сеть, память, лимиты, таймаут. Ошибка запроса и отсутствие
     * таблицы — дефект кода или пробел в данных, и под «повторите позже» их скрывать нельзя.
     */
    public function hadTransientFailure(): bool
    {
        return array_intersect($this->reasons, [
            DataSourceUnavailableException::REASON_NETWORK,
            DataSourceUnavailableException::REASON_MEMORY,
            DataSourceUnavailableException::REASON_LIMIT_EXCEEDED,
            DataSourceUnavailableException::REASON_TIMEOUT,
        ]) !== [];
    }
}
