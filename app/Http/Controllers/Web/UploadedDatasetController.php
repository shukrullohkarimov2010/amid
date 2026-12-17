<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Jobs\IngestUploadedDatasetJob;
use App\Models\Document;
use App\Models\UploadedDataset;
use App\Services\Analytics\ConnectedSource;
use App\Services\RAG\RAGService;
use App\Services\Uploads\ActiveSourceResolver;
use App\Services\Uploads\DatasetIngestRunner;
use App\Services\Uploads\SpreadsheetRowSource;
use App\Services\Uploads\UploadPurger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Загрузка файлов как источника для чата и переключение между источниками.
 *
 * Каждый запрос ограничен своим пользователем: чужая или несуществующая
 * запись неотличима от отсутствующей (404), как и у ConversationController —
 * список файлов не должен выдавать, что у другого пользователя вообще
 * что-то загружено.
 *
 * Разбор файла сюда не входит: запись в ClickHouse разрешена только
 * из консольного контекста, поэтому store() лишь сохраняет файл и ставит
 * запись в очередь — см. IngestUploadedDatasetJob.
 */
final class UploadedDatasetController extends Controller
{
    public function index(Request $request, ConnectedSource $connected, UploadPurger $purger): JsonResponse
    {
        // Разбор, за которым давно никто не стоит, не должен висеть «обрабатывается».
        $purger->failStale();

        $datasets = UploadedDataset::query()
            ->where('user_id', $request->user()->id)
            ->latest()
            ->get()
            ->map(fn (UploadedDataset $dataset): array => $this->present($dataset));

        return $this->json([
            'datasets' => $datasets->all(),
            // Какая база подключена: показывается в шапке чата и в окне выбора.
            'connected' => $connected->describe($request->user()),
        ]);
    }

    public function store(Request $request, DatasetIngestRunner $runner): JsonResponse
    {
        $tabular = (array) config('uploads.allowed_tabular_extensions');
        $document = (array) config('uploads.allowed_document_extensions');
        $maxKilobytes = (int) (config('uploads.max_size_bytes') / 1024);

        $request->validate([
            'file' => [
                'required',
                'file',
                'extensions:'.implode(',', array_merge($tabular, $document)),
                'max:'.$maxKilobytes,
            ],
        ]);

        $file = $request->file('file');
        $extension = strtolower((string) $file->getClientOriginalExtension());
        $kind = in_array($extension, $tabular, true) ? 'tabular' : 'document';

        $path = $file->store('uploads/'.$request->user()->id, config('uploads.disk'));

        if ($path === false) {
            throw ValidationException::withMessages(['file' => 'Не удалось сохранить файл.']);
        }

        $base = [
            'user_id' => $request->user()->id,
            'extension' => $extension,
            'kind' => $kind,
            'status' => 'processing',
            // Путь хранится относительным к диску, а не абсолютным: так его
            // можно и удалить через Storage::delete(), и превратить в реальный
            // путь файловой системы через Storage::path() там, где он нужен
            // PhpSpreadsheet/PhpWord — а не наоборот.
            'storage_path' => $path,
            'size_bytes' => $file->getSize(),
        ];

        // Документ уходит в базу знаний: он разбирается в очереди, как и раньше,
        // потому что строит векторный индекс языковой моделью и занимает минуты.
        if ($kind === 'document') {
            $dataset = UploadedDataset::create($base + ['original_name' => $file->getClientOriginalName()]);

            IngestUploadedDatasetJob::dispatch($dataset);

            return $this->json(['dataset' => $this->present($dataset), 'datasets' => [$this->present($dataset)]], 202);
        }

        // Таблица разбирается сразу, консольным процессом, и исходный файл
        // после этого не хранится: в витрине остаётся только таблица, и то
        // на ограниченный срок.
        $datasets = $this->ingestTabular($base, $file->getClientOriginalName(), $extension, $runner);

        return $this->json([
            'dataset' => $this->present($datasets[0]),
            'datasets' => array_map(fn (UploadedDataset $item): array => $this->present($item), $datasets),
        ], 201);
    }

    /**
     * Загрузить таблицу: csv — один источник, книга xlsx — по источнику на каждый лист.
     *
     * @param  array<string, mixed>  $base
     * @return non-empty-list<UploadedDataset>
     */
    private function ingestTabular(array $base, string $originalName, string $extension, DatasetIngestRunner $runner): array
    {
        $disk = Storage::disk((string) config('uploads.disk'));
        $sheets = [null];
        $unreadable = null;

        if ($extension !== 'csv') {
            try {
                $sheets = SpreadsheetRowSource::sheetNames($disk->path($base['storage_path']));
            } catch (\Throwable $exception) {
                $sheets = [null];
                $unreadable = $exception->getMessage();
            }
        }

        $limit = (int) config('uploads.max_sheets', 10);
        $skipped = max(0, count($sheets) - $limit);
        $sheets = array_slice($sheets, 0, max(1, $limit));
        $several = count($sheets) > 1;
        $datasets = [];

        try {
            foreach ($sheets as $sheet) {
                $dataset = UploadedDataset::create($base + [
                    // Несколько листов — несколько источников, и лист виден в названии.
                    'original_name' => $several && $sheet !== null ? $originalName.' · '.$sheet : $originalName,
                    'sheet_name' => $sheet,
                ]);

                if ($unreadable !== null) {
                    $dataset->update(['status' => 'failed', 'error_message' => $unreadable]);
                } else {
                    $runner->run($dataset);
                    $dataset->refresh();
                }

                $datasets[] = $dataset;
            }
        } finally {
            $disk->delete($base['storage_path']);
        }

        // Пустой лист среди нескольких — не ошибка загрузки, а лишняя запись.
        if ($several) {
            $kept = [];

            foreach ($datasets as $dataset) {
                if ($dataset->status === 'failed' && str_starts_with((string) $dataset->error_message, 'Файл пуст')) {
                    $dataset->delete();

                    continue;
                }

                $kept[] = $dataset;
            }

            $datasets = $kept === [] ? [$datasets[0]] : $kept;
        }

        if ($skipped > 0) {
            $datasets[0]->update(['error_message' => $datasets[0]->error_message ?? sprintf('В книге больше %d листов: остальные (%d) не подключены.', $limit, $skipped)]);
        }

        return array_values($datasets);
    }

    public function activate(Request $request, string $dataset, ActiveSourceResolver $resolver): JsonResponse
    {
        $record = $this->findOrFail($request, $dataset);

        try {
            $resolver->activate($request->user(), $record);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['dataset' => $e->getMessage()]);
        }

        return $this->json(['dataset' => $this->present($record->fresh())]);
    }

    public function deactivate(Request $request, ActiveSourceResolver $resolver): JsonResponse
    {
        $resolver->deactivateAll($request->user());

        return $this->json(['active' => null]);
    }

    public function destroy(Request $request, string $dataset, RAGService $rag, DatasetIngestRunner $runner): JsonResponse
    {
        $record = $this->findOrFail($request, $dataset);

        // Таблицу в витрине убираем первой и до любых других изменений: если витрина не отвечает, ничего не
        // тронуто, файл остаётся в списке, и удаление можно повторить. DROP TABLE требует консольного
        // контекста, поэтому идёт отдельным процессом (очередь с драйвером sync выполнила бы его в веб-запросе
        // и получила отказ сторожа записи — файл не удалялся без единого сообщения).
        if ($record->isTabular() && $record->clickhouse_table !== null && ! $runner->dropTable($record->clickhouse_table)) {
            return $this->json(['message' => 'Не удалось удалить таблицу файла из витрины. Файл оставлен в списке — попробуйте ещё раз.'], 503);
        }

        if ($record->isDocument() && $record->rag_category !== null) {
            foreach (Document::query()->where('category', $record->rag_category)->pluck('id') as $id) {
                $rag->removeDocument((int) $id);
            }
        }

        Storage::disk(config('uploads.disk'))->delete($record->storage_path);

        $record->delete();

        return $this->json(['deleted' => true]);
    }

    private function findOrFail(Request $request, string $dataset): UploadedDataset
    {
        return UploadedDataset::query()
            ->where('user_id', $request->user()->id)
            ->findOrFail($dataset);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(UploadedDataset $dataset): array
    {
        return [
            'id' => $dataset->getKey(),
            'original_name' => $dataset->original_name,
            'kind' => $dataset->kind,
            'status' => $dataset->status,
            'error_message' => $dataset->error_message,
            'row_count' => $dataset->row_count,
            'columns' => $dataset->columns,
            'is_active' => $dataset->is_active,
            'created_at' => $dataset->created_at?->toIso8601String(),
            'expires_at' => $dataset->expires_at?->toIso8601String(),
            // Что человеку нужно знать о загрузке: сколько прочитано и загружено,
            // что исключено, что пришлось загрузить текстом. Технические поля не отдаются.
            'report' => is_array($dataset->report) ? [
                'rows_read' => $dataset->report['rows_read'] ?? null,
                'rows_loaded' => $dataset->report['rows_loaded'] ?? null,
                'excluded_totals_count' => $dataset->report['excluded_totals_count'] ?? 0,
                'excluded_totals' => $dataset->report['excluded_totals'] ?? [],
                'control' => $dataset->report['control'] ?? [],
                'warnings' => $dataset->report['warnings'] ?? [],
                'verified' => $dataset->report['verified'] ?? false,
                'seconds' => $dataset->report['seconds'] ?? null,
                'sheet' => $dataset->report['sheet'] ?? null,
            ] : null,
        ];
    }

    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status);
    }
}
