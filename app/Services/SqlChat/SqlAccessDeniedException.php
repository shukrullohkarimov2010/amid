<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use RuntimeException;

/**
 * Роли закрыт доступ: нет права на раздел данных, не открыта ни одна категория либо представление нельзя показывать
 * при её ограничениях по категориям или магазинам. Текст исключения готов для показа пользователю.
 */
final class SqlAccessDeniedException extends RuntimeException
{
    public static function noAnalytics(): self
    {
        return new self('У вашей роли нет права на аналитику продаж, поэтому данные по этому вопросу показать нельзя.');
    }

    public static function noPermission(string $label): self
    {
        return new self(sprintf('У вашей роли нет права «%s», поэтому эти данные показать нельзя. Если они нужны, попросите администратора включить это право.', $label));
    }

    public static function adminOnly(): self
    {
        return new self('Данные бухгалтерии, кассы, банка и налогов открыты только администратору, поэтому показать их нельзя.');
    }

    public static function noCategories(): self
    {
        return new self('Вам не открыта ни одна категория товаров, поэтому данные показать нельзя. Это не значит, что данных нет: попросите администратора открыть вам категории.');
    }

    public static function viewWithoutCategories(string $view): self
    {
        return new self(sprintf(
            'Данные «%s» не делятся по категориям, а ваш доступ ограничен закреплёнными категориями, поэтому показать их нельзя.',
            $view,
        ));
    }

    public static function viewWithoutStores(string $view): self
    {
        return new self(sprintf(
            'Данные «%s» не делятся по магазинам, а ваш доступ ограничен выбранными магазинами, поэтому показать их нельзя.',
            $view,
        ));
    }
}
