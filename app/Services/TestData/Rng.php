<?php

declare(strict_types=1);

namespace App\Services\TestData;

/**
 * Детерминированный генератор псевдослучайных чисел (xorshift64*).
 *
 * Отдельный класс, а не mt_rand(), по двум причинам.
 *
 * 1. Состояние живёт в объекте, а не глобально. Данные генерируются
 *    в нескольких независимых потоках (каталог, остатки, продажи за каждый
 *    день), и глобальный seed означал бы, что порядок вызовов влияет
 *    на результат.
 * 2. Одинаковый seed обязан давать одинаковые данные в любом процессе:
 *    mock-сервер 1С и загрузчик в ClickHouse — разные процессы, но витрина
 *    и «источник» должны совпадать до копейки, иначе сверка чисел
 *    в интерфейсе будет ловить расхождения, которых нет в реальной жизни.
 */
final class Rng
{
    private int $state;

    public function __construct(int $seed)
    {
        // Нулевое состояние для xorshift — поглощающее: генератор навсегда
        // остаётся в нуле, поэтому подменяем его константой.
        $state = ($seed ^ 0x2545F4914F6CDD1D) & PHP_INT_MAX;

        $this->state = $state !== 0 ? $state : 0x9E3779B97F4A7C1;
    }

    /**
     * Создать генератор от текстового ключа.
     *
     * Ключ — это описание того, что генерируется: «sales|2025-03-14|S03».
     * Так поток для конкретного дня и магазина воспроизводится
     * без пересчёта всех предыдущих дней.
     */
    public static function forKey(int $seed, string $key): self
    {
        // 8 байт md5 дают 63-битное значение без коллизий на наших объёмах;
        // crc32 (32 бита) начал бы сталкиваться уже на десятках тысяч ключей.
        $hash = substr(md5($key), 0, 15);

        return new self(((int) hexdec($hash)) ^ $seed);
    }

    /**
     * Следующее число в [0, PHP_INT_MAX].
     *
     * Классический xorshift64* завершается умножением на большую константу,
     * но в PHP это переполняет знаковый int и молча даёт float — вместе
     * с потерей младших разрядов, то есть ровно тех, откуда берётся случайность.
     * Поэтому финальное перемешивание сделано сдвигами: они не переполняются
     * и сохраняют результат целым.
     */
    public function next(): int
    {
        $x = $this->state;
        $x ^= ($x >> 12);
        $x ^= ($x << 25) & PHP_INT_MAX;
        $x ^= ($x >> 27);
        $this->state = $x & PHP_INT_MAX;

        $z = $this->state;
        $z ^= ($z >> 33);
        $z ^= ($z >> 17);

        return $z & PHP_INT_MAX;
    }

    /**
     * Равномерное число в [0, 1).
     */
    public function float(): float
    {
        return $this->next() / (PHP_INT_MAX + 1.0);
    }

    /**
     * Равномерное целое в [$min, $max] включительно.
     */
    public function int(int $min, int $max): int
    {
        if ($max <= $min) {
            return $min;
        }

        return $min + (int) ($this->float() * ($max - $min + 1));
    }

    /**
     * Равномерное вещественное в [$min, $max).
     */
    public function between(float $min, float $max): float
    {
        return $min + $this->float() * ($max - $min);
    }

    /**
     * Логнормально распределённое число в диапазоне.
     *
     * Цены и объёмы продаж в магазине распределены не равномерно, а с
     * длинным правым хвостом: дешёвых позиций много, дорогих мало. Равномерное
     * распределение дало бы одинаковое количество товаров по 50 и по 5000
     * рублей, и ABC-анализ на таких данных выглядел бы неправдоподобно.
     */
    public function logUniform(float $min, float $max): float
    {
        $logMin = log(max($min, 0.01));
        $logMax = log(max($max, $min + 0.01));

        return exp($this->between($logMin, $logMax));
    }

    /**
     * Нормальное распределение (метод Бокса — Мюллера), обрезанное по краям.
     */
    public function normal(float $mean, float $stdDev, float $min = -INF, float $max = INF): float
    {
        $u1 = max($this->float(), 1e-12);
        $u2 = $this->float();

        $value = $mean + $stdDev * sqrt(-2 * log($u1)) * cos(2 * M_PI * $u2);

        return max($min, min($max, $value));
    }

    /**
     * Случайный элемент списка.
     *
     * @template T
     *
     * @param  list<T>  $items
     * @return T
     */
    public function pick(array $items): mixed
    {
        return $items[$this->int(0, count($items) - 1)];
    }

    /**
     * Наступило ли событие с вероятностью $probability.
     */
    public function chance(float $probability): bool
    {
        return $this->float() < $probability;
    }
}
