<?php

declare(strict_types=1);

namespace App\Services\Llm;

use App\Contracts\LLMDriver;
use App\Drivers\LLM\AnthropicDriver;
use App\Drivers\LLM\OllamaDriver;
use App\Drivers\LLM\OpenAiDriver;
use App\Drivers\LLM\OpenAiResponsesDriver;
use App\DTO\LLMResponse;

/**
 * Языковая модель, выбранная для текущего запроса.
 *
 * Стоит на месте LLMDriver: агент по-прежнему видит один драйвер, а какая модель отвечает,
 * решает выбор пользователя в чате. Без выбора отвечает модель из LLM_DRIVER.
 *
 * Облачный вариант виден в списке, только если для него задан ключ: пункт, при выборе которого
 * ответом будет «ключ не задан», хуже отсутствия пункта. Данные магазина, которые инструменты
 * вернули модели, при облачном выборе уходят на серверы провайдера — поэтому в списке у каждой
 * модели есть вид (local | cloud), и чат показывает его рядом с названием. Модели из настройки
 * `services.llm.hidden_models` в список не попадают, их драйверы при этом остаются.
 *
 * Векторизация базы знаний всегда идёт через Ollama: смена модели чата не должна менять
 * пространство, в котором лежат документы.
 */
final class LlmRouter implements LLMDriver
{
    public const LOCAL = 'local';

    public const ANTHROPIC = 'anthropic';

    public const OPENAI = 'openai';

    /** Облегчённые модели: дешевле и быстрее, но сложный запрос составить могут не суметь. */
    private const LIGHT = '/haiku|mini|nano|flash|lite/i';

    private ?string $selected = null;

    /** @var array<string, LLMDriver> */
    private array $drivers = [];

    public function __construct(
        private readonly OllamaDriver $ollama,
        private readonly ?CustomerNameMasker $masker = null,
    ) {}

    /**
     * Модели, из которых можно выбирать.
     *
     * @return list<array{id: string, kind: string, model: string, label: string, hint: string, web: bool}>
     */
    public function choices(): array
    {
        $all = $this->offered();

        if (! (bool) config('services.llm.allow_switch', true)) {
            return array_values(array_filter($all, fn (array $choice): bool => $choice['id'] === $this->defaultId()));
        }

        return $all;
    }

    /**
     * Известные модели без скрытых. Если скрытыми оказались все (например, убран ключ облачной модели),
     * список остаётся полным: без единой модели чат не ответил бы вовсе.
     *
     * @return list<array{id: string, kind: string, model: string, label: string, hint: string, web: bool}>
     */
    private function offered(): array
    {
        $known = $this->known();
        $hidden = (array) config('services.llm.hidden_models', []);
        $offered = array_values(array_filter($known, static fn (array $choice): bool => ! in_array($choice['model'], $hidden, true)));

        return $offered === [] ? $known : $offered;
    }

    /**
     * Подсказка о сильных сторонах модели: по её названию, иначе по виду.
     */
    private function hint(string $kind, string $model): string
    {
        $hints = (array) config('services.llm.hints', []);

        return (string) ($hints[$model] ?? $hints[$kind] ?? '');
    }

    /**
     * @return list<array{id: string, kind: string, model: string, label: string, hint: string, web: bool}>
     */
    private function known(): array
    {
        $localModel = (string) config('services.ollama.model', 'llama3.1:8b');
        $choices = [[
            'id' => self::LOCAL,
            'kind' => 'local',
            'model' => $localModel,
            'label' => 'Локальная',
            'hint' => $this->hint('local', $localModel),
            'web' => false,
        ]];

        if ((string) config('services.anthropic.api_key', '') !== '') {
            $primary = (string) config('services.anthropic.model', 'claude-sonnet-5-6');
            $models = array_unique([$primary, ...(array) config('services.anthropic.models', [])]);
            foreach ($models as $model) {
                if (! is_string($model) || $model === '') {
                    continue;
                }
                $choices[] = [
                    'id' => $model === $primary ? self::ANTHROPIC : self::ANTHROPIC.':'.$model,
                    'kind' => 'cloud',
                    'model' => $model,
                    'label' => 'Облачная',
                    'hint' => $this->hint('cloud', $model),
                    'web' => false,
                ];
            }
        }

        if ((string) config('services.openai.api_key', '') !== '') {
            // Первая модель списка — «openai», остальные — «openai:<модель>»: каждая отдельным пунктом в чате.
            foreach ($this->openAiModels() as $index => $model) {
                $choices[] = [
                    'id' => $index === 0 ? self::OPENAI : self::OPENAI.':'.$model,
                    'kind' => 'cloud',
                    'model' => $model,
                    'label' => 'Облачная',
                    'hint' => $this->hint('cloud', $model),
                    // Встроенный поиск в интернете — только у моделей OpenAI (API Responses).
                    'web' => true,
                ];
            }
        }

        return $choices;
    }

    /** Модель по умолчанию — из LLM_DRIVER, если она есть в списке; иначе локальная, а без неё первая в списке. */
    public function defaultId(): string
    {
        $configured = match ((string) config('services.llm.driver', 'ollama')) {
            'anthropic' => self::ANTHROPIC,
            'openai' => self::OPENAI,
            default => self::LOCAL,
        };

        $offered = array_column($this->offered(), 'id');

        foreach ([$configured, self::LOCAL] as $id) {
            if (in_array($id, $offered, true)) {
                return $id;
            }
        }

        return $offered[0];
    }

    public function isAvailable(string $id): bool
    {
        return in_array($id, array_column($this->choices(), 'id'), true);
    }

    /**
     * Выбрать модель для запроса. Пустой выбор возвращает модель по умолчанию.
     *
     * @throws \InvalidArgumentException если такой модели нет в списке
     */
    public function select(?string $id): void
    {
        if ($id === null || $id === '') {
            $this->selected = null;

            return;
        }

        if (! $this->isAvailable($id)) {
            throw new \InvalidArgumentException("Модель «{$id}» недоступна.");
        }

        $this->selected = $id;
    }

    public function selectedId(): string
    {
        return $this->selected ?? $this->defaultId();
    }

    /**
     * Описание выбранной модели для подписи под ответом.
     *
     * @return array{id: string, kind: string, model: string, label: string}
     */
    public function selected(): array
    {
        foreach ($this->known() as $choice) {
            if ($choice['id'] === $this->selectedId()) {
                return $choice;
            }
        }

        return $this->known()[0];
    }

    /**
     * Более сильная модель того же поставщика, когда выбрана облегчённая; иначе null. Локальная модель на облачную не
     * меняется: её выбирают, чтобы данные не уходили наружу.
     */
    public function strongerId(): ?string
    {
        $current = $this->selected();

        if ($current['kind'] !== 'cloud' || preg_match(self::LIGHT, $current['model']) !== 1) {
            return null;
        }

        foreach ($this->choices() as $choice) {
            if (strtok($choice['id'], ':') === strtok($current['id'], ':') && preg_match(self::LIGHT, $choice['model']) !== 1) {
                return $choice['id'];
            }
        }

        return null;
    }

    public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
    {
        return $this->driver()->chat($messages, $tools, $options);
    }

    public function embed(string $text): array
    {
        return $this->ollama->embed($text);
    }

    public function stream(array $messages, array $tools = []): iterable
    {
        return $this->driver()->stream($messages, $tools);
    }

    /**
     * Модели OpenAI из настройки; пусто — одна модель OPENAI_MODEL.
     *
     * @return list<string>
     */
    private function openAiModels(): array
    {
        $models = array_values(array_filter((array) config('services.openai.models', []), 'is_string'));

        return $models === [] ? [(string) config('services.openai.model')] : $models;
    }

    /**
     * Какой API у модели: gpt-6.1-sol вызывает инструменты только через Responses, остальные — через Chat Completions.
     */
    private function openAiDriver(string $id, ?OllamaDriver $ollama = null): LLMDriver
    {
        $model = $id === self::OPENAI ? $this->openAiModels()[0] : substr($id, strlen(self::OPENAI) + 1);
        $ollama ??= $this->ollama;

        return in_array($model, (array) config('services.openai.responses_models', []), true)
            ? new OpenAiResponsesDriver($ollama, $model)
            : new OpenAiDriver($ollama, $model);
    }

    private function masked(LLMDriver $driver): LLMDriver
    {
        return new MaskingLlmDriver($driver, $this->masker ?? app(CustomerNameMasker::class));
    }

    /**
     * Драйвер выбранной модели с коротким пределом ожидания и без повторов — для разового вспомогательного вызова.
     *
     * Драйверы читают предел из настроек при создании, поэтому вызову строится отдельный экземпляр под временно сниженными
     * настройками; общие экземпляры, их предел и повторы остаются прежними. Маска имён покупателей у облачных моделей та же.
     */
    public function withShortTimeout(int $seconds): LLMDriver
    {
        $limits = [
            'services.ollama.timeout' => max(1, $seconds),
            'services.anthropic.timeout' => max(1, $seconds),
            'services.openai.timeout' => max(1, $seconds),
            'services.anthropic.retries' => 0,
            'services.openai.retries' => 0,
        ];
        $before = [];

        foreach (array_keys($limits) as $key) {
            $before[$key] = config($key);
        }

        config($limits);

        try {
            return $this->makeDriver($this->selectedId(), new OllamaDriver);
        } finally {
            config($before);
        }
    }

    public function driver(): LLMDriver
    {
        $id = $this->selectedId();

        return $this->drivers[$id] ??= $this->makeDriver($id, $this->ollama);
    }

    private function makeDriver(string $id, OllamaDriver $ollama): LLMDriver
    {
        return match (true) {
            // Облачные модели получают данные магазина за маской: имена покупателей уходят номерами.
            $id === self::ANTHROPIC => $this->masked(new AnthropicDriver($ollama)),
            str_starts_with($id, self::ANTHROPIC.':') => $this->masked(new AnthropicDriver($ollama, substr($id, strlen(self::ANTHROPIC) + 1))),
            str_starts_with($id, self::OPENAI) => $this->masked($this->openAiDriver($id, $ollama)),
            default => $ollama,
        };
    }
}
