<?php

declare(strict_types=1);

namespace App\Services\Insights;

use Illuminate\Support\Facades\Cache;

/**
 * Кэш результата движка причин.
 *
 * Ключ включает три вещи, и ни одной нельзя убрать: что спрашивали (вопрос), чьими глазами (отпечаток области
 * доступа) и по каким данным (водяной знак витрины: последняя дата и число загруженных строк). Без второго результат
 * одного пользователя отдавался бы другому, у которого меньше прав; без третьего — прошлые данные после новой выгрузки.
 *
 * Перестраховка поверх ключа: в самом значении лежит отпечаток области, и при чтении он сверяется с действующим.
 * Не совпал — это промах кэша, а не чужой результат: он не возвращается ни при каких обстоятельствах.
 */
final class InsightCache
{
    private const PREFIX = 'insight:result:v1:';

    public function key(InsightRequest $request, string $scopeHash, string $watermark): string
    {
        return self::PREFIX.sha1(json_encode($request->fingerprint(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)).':'.$scopeHash.':'.sha1($watermark);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $key, string $scopeHash): ?array
    {
        $cached = Cache::get($key);

        if (! is_array($cached) || ($cached['scope']['access_hash'] ?? null) !== $scopeHash) {
            return null;
        }

        return $cached;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function put(string $key, array $result, int $ttlSeconds): void
    {
        if ($ttlSeconds > 0) {
            Cache::put($key, $result, $ttlSeconds);
        }
    }
}
