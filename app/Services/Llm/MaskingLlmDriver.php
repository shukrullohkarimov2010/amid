<?php

declare(strict_types=1);

namespace App\Services\Llm;

use App\Contracts\LLMDriver;
use App\DTO\LLMResponse;
use App\DTO\ToolCall;

/**
 * Облачная модель за маской: имена покупателей уходят номерами и возвращаются настоящими.
 *
 * Обёртка стоит вокруг облачных драйверов и ничего не знает ни о провайдере, ни об инструментах: маскируется всё,
 * что отправляется (сообщения, результаты инструментов, аргументы прошлых вызовов), а в том, что приходит, —
 * текст ответа, куски потока и аргументы вызовов инструментов — номера возвращаются именами. Аргументы важны:
 * модель, увидев «Покупатель №12», вызовет инструмент с этим номером, а искать он обязан настоящего человека.
 *
 * Локальная модель обёртки не получает: её данные остаются на этом сервере.
 */
final class MaskingLlmDriver implements LLMDriver
{
    public function __construct(
        private readonly LLMDriver $inner,
        private readonly CustomerNameMasker $masker,
    ) {}

    public function inner(): LLMDriver
    {
        return $this->inner;
    }

    public function chat(array $messages, array $tools = [], array $options = []): LLMResponse
    {
        $response = $this->inner->chat($this->masker->maskValue($messages), $tools, $options);

        return new LLMResponse(
            content: $this->masker->unmask($response->content),
            toolCalls: array_map(fn (ToolCall $call): ToolCall => new ToolCall(
                id: $call->id,
                name: $call->name,
                arguments: $this->masker->unmaskValue($call->arguments),
                result: $call->result,
            ), $response->toolCalls),
            finishReason: $response->finishReason,
            metadata: $response->metadata,
            model: $response->model,
        );
    }

    /**
     * Векторизация идёт на локальной модели: имена наружу не уходят.
     */
    public function embed(string $text): array
    {
        return $this->inner->embed($text);
    }

    public function stream(array $messages, array $tools = []): iterable
    {
        $buffer = '';

        foreach ($this->inner->stream($this->masker->maskValue($messages), $tools) as $chunk) {
            $decoded = json_decode($chunk, true);

            if (is_array($decoded) && isset($decoded['tool_calls'])) {
                if ($buffer !== '') {
                    yield $this->masker->unmask($buffer);
                    $buffer = '';
                }

                yield (string) json_encode($this->masker->unmaskValue($decoded), JSON_UNESCAPED_UNICODE);

                continue;
            }

            $buffer .= $chunk;
            [$safe, $buffer] = $this->splitAtUnfinishedAlias($buffer);

            if ($safe !== '') {
                yield $this->masker->unmask($safe);
            }
        }

        if ($buffer !== '') {
            yield $this->masker->unmask($buffer);
        }
    }

    /**
     * «Покупатель №1» + «2» в соседних кусках потока — это «Покупатель №12»: хвост, который ещё может достроиться до
     * псевдонима, придерживается до следующего куска.
     *
     * @return array{0: string, 1: string} готовая к выдаче часть и придержанный хвост
     */
    private function splitAtUnfinishedAlias(string $text): array
    {
        // Слово целиком (в любой форме) и, возможно, начало номера: «Покупателя №», «покупатель № 1».
        if (preg_match('/[Пп]окупател(?:ь|я|ю|ем|е)?(?:_|\s*№\s*)?\d*$/u', $text, $match, PREG_OFFSET_CAPTURE) === 1 && $match[0][0] !== '') {
            $offset = mb_strlen(substr($text, 0, $match[0][1]));

            return [mb_substr($text, 0, $offset), mb_substr($text, $offset)];
        }

        // Начало слова на границе куска: «Пок» + «упатель №1».
        $stem = 'Покупател';

        for ($length = min(mb_strlen($stem), mb_strlen($text)); $length >= 1; $length--) {
            $tail = mb_substr($text, -$length);

            if (mb_strtolower($tail) === mb_strtolower(mb_substr($stem, 0, $length))) {
                return [mb_substr($text, 0, mb_strlen($text) - $length), $tail];
            }
        }

        return [$text, ''];
    }
}
