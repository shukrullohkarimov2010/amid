<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ConversationExport;
use App\Models\User;

/**
 * Кто вправе открыть переданный диалог.
 *
 * Правило узкое намеренно: снимок видят ровно двое — тот, кто передал,
 * и тот, кому передали. Роль здесь ничего не решает: содержимое передано
 * конкретному человеку, и администратор, не участвовавший в передаче,
 * читателем от этого не становится.
 */
final class ConversationExportPolicy
{
    /**
     * Получателю отозванная передача не видна, отправителю — видна.
     *
     * Отзыв закрывает доступ, но не стирает того, что было передано:
     * иначе отправитель не смог бы вспомнить, что именно он открыл.
     */
    public function view(User $user, ConversationExport $export): bool
    {
        if ((int) $export->sender_id === (int) $user->getKey()) {
            return true;
        }

        return (int) $export->recipient_id === (int) $user->getKey() && ! $export->isRevoked();
    }

    /** Отозвать передачу может только тот, кто её сделал. */
    public function revoke(User $user, ConversationExport $export): bool
    {
        return (int) $export->sender_id === (int) $user->getKey();
    }
}
