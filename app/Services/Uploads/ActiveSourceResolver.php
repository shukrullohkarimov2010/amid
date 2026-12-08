<?php

declare(strict_types=1);

namespace App\Services\Uploads;

use App\Models\UploadedDataset;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Какой источник сейчас отвечает пользователю: подключённая 1С/витрина
 * или один из его файлов.
 *
 * Активен ровно один источник — это решение пользователя (см. вопрос
 * при планировании работы), а не техническое ограничение. Активация
 * файла не удаляет и не портит ничего в 1С/витрине: она только меняет,
 * какие инструменты предлагаются модели (см. AgentService::sourceGate).
 *
 * Только «ready»-файл может быть активным: недоразобранный или упавший
 * файл не должен молча отрезать пользователя от 1С — правило падает
 * закрыто в сторону подключённого источника, а не в сторону пустоты.
 */
final class ActiveSourceResolver
{
    public function active(User $user): ?UploadedDataset
    {
        return UploadedDataset::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->where('status', 'ready')
            // Таблица с истёкшим сроком ещё может лежать в витрине до уборки,
            // но отвечать по ней уже нельзя.
            ->where(static fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->first();
    }

    public function hasActiveDataset(User $user): bool
    {
        return $this->active($user) !== null;
    }

    /**
     * Сделать файл активным источником для пользователя.
     *
     * Прежний активный файл того же пользователя гасится в той же
     * транзакции: иначе на короткое время были бы активны два, и оба
     * набора инструментов оказались бы в списке разом — вопрос ушёл бы
     * не туда, куда пользователь только что переключился.
     */
    public function activate(User $user, UploadedDataset $dataset): void
    {
        if ($dataset->user_id !== $user->id) {
            throw new \InvalidArgumentException('Файл принадлежит другому пользователю.');
        }

        if (! $dataset->isReady()) {
            throw new \InvalidArgumentException('Файл ещё не разобран или разбор не удался.');
        }

        if ($dataset->isExpired()) {
            throw new \InvalidArgumentException('Срок хранения таблицы этого файла вышел — загрузите файл ещё раз.');
        }

        DB::transaction(function () use ($user, $dataset): void {
            UploadedDataset::query()
                ->where('user_id', $user->id)
                ->where('is_active', true)
                ->update(['is_active' => false]);

            $dataset->update(['is_active' => true]);
        });
    }

    /** Вернуться к подключённой 1С/витрине. */
    public function deactivateAll(User $user): void
    {
        UploadedDataset::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->update(['is_active' => false]);
    }
}
