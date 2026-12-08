<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Contracts\LLMDriver;
use App\Models\User;
use Illuminate\Console\Command;

final class TestChatCommand extends Command
{
    protected $signature = 'test:chat {query? : Текст запроса} {--user= : ID пользователя}';

    protected $description = 'Тестирование чата с моделью Qwen 3.5';

    public function handle(LLMDriver $llm): int
    {
        $query = $this->argument('query') ?? 'Привет! Как дела?';
        $userId = $this->option('user');

        $user = null;
        if ($userId) {
            $user = User::find($userId);
            if (! $user) {
                $this->error("Пользователь с ID {$userId} не найден");

                return self::FAILURE;
            }
            $this->line("Пользователь: {$user->name} (ID: {$user->id})");
            $this->line('Department ID: '.($user->department_id ?? 'не назначен'));
        }

        $this->line('Модель: '.config('services.ollama.model'));
        $this->line('Base URL: '.config('services.ollama.base_url'));
        $this->line('');

        try {
            $response = $llm->chat([
                ['role' => 'system', 'content' => 'Ты полезный ассистент. Отвечай кратко.'],
                ['role' => 'user', 'content' => $query],
            ]);

            $this->line("Finis reason: {$response->finishReason->value}");
            $this->line("Model: {$response->model}");
            $this->line('');
            $this->line('=== Ответ модели ===');
            $this->line($response->content);
            $this->line('====================');

            if (! empty($response->toolCalls)) {
                $this->line('');
                $this->line('Tool calls: '.count($response->toolCalls));
            }

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Ошибка: '.$e->getMessage());
            $this->line("File: {$e->getFile()}:{$e->getLine()}");

            return self::FAILURE;
        }
    }
}
