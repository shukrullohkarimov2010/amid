<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\LLMDriver;
use App\Drivers\LLM\OllamaDriver;
use App\Drivers\LLM\OpenAiDriver;
use App\Drivers\LLM\OpenAiResponsesDriver;
use App\Services\Llm\LlmRouter;
use App\Services\Llm\MaskingLlmDriver;
use ReflectionProperty;
use Tests\TestCase;

/**
 * У вспомогательного вызова модели (запасной путь «структурный запрос») свой короткий предел ожидания, а общие драйверы
 * и их настройки остаются прежними.
 */
final class StructuredFallbackTimeoutTest extends TestCase
{
    private function property(object $driver, string $name): mixed
    {
        return (new ReflectionProperty($driver, $name))->getValue($driver);
    }

    public function test_the_local_driver_gets_a_short_timeout_and_the_shared_one_keeps_its_own(): void
    {
        config(['services.ollama.timeout' => 120, 'services.llm.driver' => 'ollama']);

        $router = new LlmRouter(new OllamaDriver);

        $short = $router->withShortTimeout(7);

        $this->assertInstanceOf(OllamaDriver::class, $short);
        $this->assertSame(7, $this->property($short, 'timeout'));
        $this->assertSame(120, $this->property($router->driver(), 'timeout'));
        $this->assertSame(120, config('services.ollama.timeout'), 'настройка после вызова возвращена');
    }

    public function test_a_cloud_driver_stays_masked_gets_the_short_timeout_and_makes_no_retries(): void
    {
        config([
            'services.openai.api_key' => 'sk-test',
            'services.openai.timeout' => 120,
            'services.openai.retries' => 2,
            'services.openai.models' => ['gpt-6-luna'],
            'services.openai.model' => 'gpt-6-luna',
            'services.openai.responses_models' => [],
        ]);

        $router = new LlmRouter(new OllamaDriver);
        $router->select('openai');

        $short = $router->withShortTimeout(5);

        $this->assertInstanceOf(LLMDriver::class, $short);
        $this->assertInstanceOf(MaskingLlmDriver::class, $short, 'имена покупателей и здесь уходят за маской');

        $inner = $short->inner();

        $this->assertInstanceOf(OpenAiDriver::class, $inner);
        $this->assertSame(5, $this->property($inner, 'timeout'));
        $this->assertSame(0, $this->property($inner, 'retries'));
        $this->assertSame(120, config('services.openai.timeout'));
        $this->assertSame(2, config('services.openai.retries'));
    }

    public function test_the_responses_api_model_gets_the_same_limits(): void
    {
        config([
            'services.openai.api_key' => 'sk-test',
            'services.openai.timeout' => 120,
            'services.openai.retries' => 2,
            'services.openai.models' => ['gpt-6-sol'],
            'services.openai.model' => 'gpt-6-sol',
            'services.openai.responses_models' => ['gpt-6-sol'],
        ]);

        $router = new LlmRouter(new OllamaDriver);
        $router->select('openai');

        $inner = $router->withShortTimeout(4)->inner();

        $this->assertInstanceOf(OpenAiResponsesDriver::class, $inner);
        $this->assertSame(4, $this->property($inner, 'timeout'));
        $this->assertSame(0, $this->property($inner, 'retries'));
    }
}
