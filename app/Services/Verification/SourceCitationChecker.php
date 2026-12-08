<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\Contracts\ProvidesDocuments;
use App\Contracts\ToolInterface;
use App\DTO\ToolCall;

/**
 * Ссылка на письменный источник обязана опираться на вызов инструмента,
 * который такие источники возвращает.
 *
 * Наблюдалось так: на вопрос о закупках агент дописал «По данным базы знаний
 * (документ: ABC/XYZ-анализ), товары группы A рекомендуется поддерживать
 * в наличии». База знаний при этом пуста, документа не существует,
 * и инструмент документов не вызывался — модель сослалась на несуществующий
 * внутренний регламент.
 *
 * Числовые проверки такой ответ пропускают закономерно: все цифры в нём были
 * верны до копейки. Опасность не в цифрах, а в приписке: выдуманную сумму
 * пойдут перепроверять, а «так написано в нашем документе» примут на веру —
 * именно эта фраза и придаёт рекомендации вес внутреннего регламента.
 *
 * Упоминание 1С и витрины здесь не проверяется: у агента нет иного способа
 * получить цифры, и сноска об источнике данных дописывается кодом.
 */
final class SourceCitationChecker
{
    /**
     * Обороты, которыми агент ссылается на письменный источник.
     *
     * Перечислены утверждения о документе, а не любые упоминания знаний:
     * «в базе знаний можно посмотреть» — предложение, а не ссылка,
     * и запрещать его значило бы мешать агенту объяснять свои возможности.
     */
    private const CITATION_PATTERNS = [
        '/по\s+данным\s+базы\s+знаний/iu',
        '/согласно\s+(базе\s+знаний|документу|регламенту|инструкции|положению)/iu',
        '/\(документ\s*:/iu',
        '/в\s+соответствии\s+с\s+(регламентом|инструкцией|положением|документом)/iu',
        '/как\s+указано\s+в\s+(документе|регламенте|инструкции)/iu',
    ];

    /**
     * Ссылки на документы, не подтверждённые вызовом инструмента документов.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @param  array<string, ToolInterface>  $tools  реестр: по нему выясняется,
     *                                               какой инструмент возвращает документы
     * @return list<string> найденные обороты
     */
    public function findUnsupportedCitations(string $response, array $toolCalls, array $tools): array
    {
        $found = [];

        foreach (self::CITATION_PATTERNS as $pattern) {
            if (preg_match($pattern, $response, $matches) === 1) {
                $found[] = trim($matches[0]);
            }
        }

        if ($found === []) {
            return [];
        }

        // Ссылка допустима, только если инструмент документов действительно
        // вызывался И вернул хоть один документ. Успешный вызов с пустым
        // результатом ссылку не оправдывает: сослаться не на что.
        foreach ($toolCalls as $call) {
            $tool = $tools[$call->name] ?? null;

            if (! $tool instanceof ProvidesDocuments) {
                continue;
            }

            if ($this->returnedSomething($call)) {
                return [];
            }
        }

        return array_values(array_unique($found));
    }

    private function returnedSomething(ToolCall $call): bool
    {
        if (! is_array($call->result) || ($call->result['success'] ?? false) !== true) {
            return false;
        }

        $data = $call->result['data'] ?? null;

        if (! is_array($data)) {
            return $data !== null && $data !== '';
        }

        foreach ($data as $value) {
            if (is_array($value) && $value !== []) {
                return true;
            }

            if (! is_array($value) && $value !== null && $value !== '') {
                return true;
            }
        }

        return false;
    }
}
