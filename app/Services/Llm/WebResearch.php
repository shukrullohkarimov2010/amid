<?php

declare(strict_types=1);

namespace App\Services\Llm;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Поиск в интернете встроенным инструментом OpenAI (API Responses, web_search).
 *
 * Наружу уходит только то, что собрал код: общая формулировка темы розничного рынка. Вопрос пользователя, числа из
 * базы, названия магазинов, товаров и клиентов в запрос не попадают — поисковая модель получает один заранее
 * составленный абзац и ничего другого не видит, поэтому утечь через её поисковые запросы нечему. Перед отправкой
 * абзац ещё раз проверяется (`isSafe`): отказ вместо отправки, если в нём есть цифры, кроме года, или название магазина.
 *
 * Ссылки в ответ берутся из аннотаций самого OpenAI (url_citation), а не из текста модели: придумать адрес, которого
 * не возвращал поиск, она не может. Выполненные поисковые запросы возвращаются вместе с ответом — их можно показать
 * пользователю и проверить по журналу.
 */
final class WebResearch
{
    /** Предел длины абзаца, который уходит наружу. */
    private const MAX_BRIEF_LENGTH = 900;

    public function __construct(private readonly ?\Closure $storeNames = null) {}

    /**
     * Проверка абзаца перед отправкой: только слова темы и год.
     *
     * @param  list<string>  $forbidden  названия, которых в абзаце быть не может (магазины, клиенты)
     */
    public function isSafe(string $brief, array $forbidden = []): bool
    {
        if ($brief === '' || mb_strlen($brief) > self::MAX_BRIEF_LENGTH) {
            return false;
        }

        $years = [(string) now()->year, (string) (now()->year - 1)];

        if (preg_match_all('/\d+/u', $brief, $numbers) > 0) {
            foreach ($numbers[0] as $number) {
                if (! in_array($number, $years, true)) {
                    return false;
                }
            }
        }

        $lowered = mb_strtolower($brief);

        foreach ($forbidden as $name) {
            if ($name !== '' && mb_strpos($lowered, mb_strtolower($name)) !== false) {
                return false;
            }
        }

        return true;
    }

    /**
     * Найти в интернете сведения по общей формулировке.
     *
     * @param  list<string>  $forbidden  названия, которых в абзаце быть не может
     * @return array{text: string, sources: list<array{title: string, url: string}>, queries: list<string>, model: string}|null
     *                                                                                                                          null — поиск не удался или абзац не прошёл проверку
     */
    public function search(string $brief, string $model, array $forbidden = []): ?array
    {
        $apiKey = (string) config('services.openai.api_key', '');

        if ($apiKey === '') {
            return null;
        }

        if (! $this->isSafe($brief, [...$forbidden, ...($this->storeNames ? ($this->storeNames)() : [])])) {
            Log::warning('Web research refused: the brief did not pass the outbound check');

            return null;
        }

        $response = null;

        // Поисковый запрос у провайдера нередко отвечает 503 — до трёх попыток с растущей паузой.
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                $response = Http::withToken($apiKey)
                    ->timeout((int) config('services.openai.web_timeout', 120))
                    ->post(rtrim((string) config('services.openai.base_url', 'https://api.openai.com/v1'), '/').'/responses', [
                        'model' => $model,
                        'input' => $brief,
                        'tools' => [['type' => 'web_search']],
                        'store' => false,
                        'max_output_tokens' => 2500,
                    ]);
            } catch (\Throwable $e) {
                Log::warning('Web research: connection failed', ['error' => $e->getMessage(), 'attempt' => $attempt]);
                $response = null;
            }

            if ($response !== null && ($response->successful() || ! in_array($response->status(), [408, 409, 429, 500, 502, 503, 504], true))) {
                break;
            }

            if ($attempt < 3) {
                usleep($attempt * 1_500_000);
            }
        }

        if ($response === null || ! $response->successful()) {
            Log::warning('Web research: provider error', ['status' => $response?->status()]);

            return null;
        }

        return $this->parse((array) $response->json());
    }

    /**
     * Разобрать ответ: текст, ссылки из аннотаций и выполненные поисковые запросы.
     *
     * @param  array<string, mixed>  $payload
     * @return array{text: string, sources: list<array{title: string, url: string}>, queries: list<string>, model: string}|null
     */
    public function parse(array $payload): ?array
    {
        $text = '';
        $sources = [];
        $queries = [];

        foreach ((array) ($payload['output'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }

            if (($item['type'] ?? null) === 'web_search_call') {
                foreach ((array) ($item['action']['queries'] ?? []) as $query) {
                    if (is_string($query) && $query !== '') {
                        $queries[] = $query;
                    }
                }

                continue;
            }

            if (($item['type'] ?? null) !== 'message') {
                continue;
            }

            foreach ((array) ($item['content'] ?? []) as $part) {
                if (! is_array($part)) {
                    continue;
                }

                $text .= (string) ($part['text'] ?? '');

                foreach ((array) ($part['annotations'] ?? []) as $annotation) {
                    if (is_array($annotation) && ($annotation['type'] ?? null) === 'url_citation' && is_string($annotation['url'] ?? null)) {
                        $sources[$annotation['url']] = [
                            'title' => trim((string) ($annotation['title'] ?? '')) ?: $annotation['url'],
                            'url' => $annotation['url'],
                        ];
                    }
                }
            }
        }

        if (trim($text) === '' || $sources === []) {
            // Ответ без единого источника — не сведения из интернета: подпереть его нечем.
            return null;
        }

        return [
            'text' => trim($text),
            'sources' => array_values($sources),
            'queries' => array_values(array_unique($queries)),
            'model' => (string) ($payload['model'] ?? ''),
        ];
    }
}
