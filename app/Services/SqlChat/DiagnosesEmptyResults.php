<?php

declare(strict_types=1);

namespace App\Services\SqlChat;

use App\Services\Authorization\AccessScope;
use App\Services\SqlChat\Contracts\SqlResult;
use App\Services\SqlChat\Contracts\ValidatedSql;

/**
 * Почему результат пуст или нулевой: проверки по витрине, которые отличают «данных действительно нет» от «запрос не о том».
 *
 * Реализует слой данных (диагностика пустого результата). Здесь — только то, что нужно ответу: факты словами, по-русски.
 */
interface DiagnosesEmptyResults
{
    /**
     * @return list<string> факты, которые код добавит к ответу («в магазине в этом месяце продаж нет; продажи есть с 01.12»)
     */
    public function diagnose(ValidatedSql $sql, SqlResult $result, ?AccessScope $scope): array;
}
