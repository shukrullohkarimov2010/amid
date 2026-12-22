<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\KnowsTheAssortment;
use App\Contracts\KnowsTheDepartments;
use App\Contracts\KnowsTheStores;
use App\Contracts\LLMDriver;
use App\Contracts\ProvidesStockRows;
use App\Contracts\ReadsExchangeSchema;
use App\Contracts\SearchesTheSqlSource;
use App\Contracts\StreamsExchangeRows;
use App\Drivers\LLM\OllamaDriver;
use App\Models\OneCSetting;
use App\Services\Agent\AgentService;
use App\Services\Agent\IntentClassifier;
use App\Services\Agent\QueryPlanner;
use App\Services\Agent\SubjectResolver;
use App\Services\Agent\WarehouseResolver;
use App\Services\Analytics\AnalyticsSchema;
use App\Services\Analytics\ClickHouseAssortment;
use App\Services\Analytics\ClickHouseStores;
use App\Services\Analytics\DataFreshnessProbe;
use App\Services\Analytics\MartOrigin;
use App\Services\Analytics\MartSync;
use App\Services\Analytics\PeriodResolver;
use App\Services\Analytics\QueryCompiler;
use App\Services\Authorization\AccessControlService;
use App\Services\Data\ClickHouseHealthCheck;
use App\Services\Data\ClickHouseService;
use App\Services\Data\ExchangeMapping;
use App\Services\Data\MartStockRows;
use App\Services\Data\OneCDepartments;
use App\Services\Data\OneCMysqlProbe;
use App\Services\Data\OneCService;
use App\Services\Data\ReadOnlyQueryGuard;
use App\Services\Llm\LlmRouter;
use App\Services\RAG\RAGService;
use App\Services\Security\DataLeakPreventionLayer;
use App\Services\Security\LeakDetector;
use App\Services\Security\LeakLogger;
use App\Services\SqlChat\AnswerReview;
use App\Services\SqlChat\AttributeCoverage;
use App\Services\SqlChat\Catalog\AmidSemanticCatalog;
use App\Services\SqlChat\ClarificationReview;
use App\Services\SqlChat\Contracts\SemanticCatalog;
use App\Services\SqlChat\Contracts\SqlExecutor;
use App\Services\SqlChat\Contracts\SqlValidator;
use App\Services\SqlChat\CostProbe;
use App\Services\SqlChat\CrossCheck;
use App\Services\SqlChat\DiagnosesEmptyResults;
use App\Services\SqlChat\Diagnostics\EmptyResultDiagnostics;
use App\Services\SqlChat\FilterProbes;
use App\Services\SqlChat\JoinCheck;
use App\Services\SqlChat\RefusalReview;
use App\Services\SqlChat\Safety\ClickHouseSqlExecutor;
use App\Services\SqlChat\Safety\ClickHouseSqlValidator;
use App\Services\SqlChat\SqlPlanner;
use App\Services\SqlChat\SqlRunLoop;
use App\Services\Tools\AbcXyzAnalysisTool;
use App\Services\Tools\AnomalyDetectionTool;
use App\Services\Tools\AttributeAnalysisTool;
use App\Services\Tools\AverageCheckTool;
use App\Services\Tools\BasketAnalysisTool;
use App\Services\Tools\CalculatorTool;
use App\Services\Tools\ChangeExplanationTool;
use App\Services\Tools\CustomerRetentionTool;
use App\Services\Tools\DataAvailabilityTool;
use App\Services\Tools\DataDictionaryTool;
use App\Services\Tools\DatasetDocumentSearchTool;
use App\Services\Tools\DatasetQueryTool;
use App\Services\Tools\DepartmentRecordsTool;
use App\Services\Tools\EntityResolutionTool;
use App\Services\Tools\InventoryAnalyticsTool;
use App\Services\Tools\InventoryTool;
use App\Services\Tools\KnowledgeBaseTool;
use App\Services\Tools\LiveProductSearchTool;
use App\Services\Tools\NomenclatureTool;
use App\Services\Tools\OrderAnalyticsTool;
use App\Services\Tools\PivotQueryTool;
use App\Services\Tools\PriceChangeTool;
use App\Services\Tools\ProductProfileTool;
use App\Services\Tools\ReceiptLookupTool;
use App\Services\Tools\RecommendationReviewTool;
use App\Services\Tools\SalesAnalyticsTool;
use App\Services\Tools\SalesTool;
use App\Services\Tools\StoreDirectoryTool;
use App\Services\Tools\ToolRegistry;
use App\Services\Tools\TrendAnalysisTool;
use App\Services\Tools\UnderperformanceTool;
use App\Services\Uploads\ActiveSourceResolver;
use App\Services\Verification\AnswerExtractor;
use App\Services\Verification\DataVerificationLayer;
use App\Services\Verification\NumericComparator;
use App\Services\Verification\NumericProvenanceChecker;
use App\Services\Verification\ResponseValidator;
use App\Services\Verification\VerificationLogger;
use Illuminate\Support\ServiceProvider;

final class AIServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(SemanticCatalog::class, AmidSemanticCatalog::class);
        $this->app->bind(SqlValidator::class, ClickHouseSqlValidator::class);
        $this->app->bind(SqlExecutor::class, ClickHouseSqlExecutor::class);
        $this->app->bind(DiagnosesEmptyResults::class, EmptyResultDiagnostics::class);
        // Необязательные зависимости контейнер не подставляет сам: цикл ответа получает диагностику и зонд оговорки явно.
        $this->app->bind(SqlRunLoop::class, static fn ($app): SqlRunLoop => new SqlRunLoop(
            $app->make(SqlPlanner::class),
            $app->make(SqlValidator::class),
            $app->make(SqlExecutor::class),
            $app->make(SemanticCatalog::class),
            $app->make(DiagnosesEmptyResults::class),
            $app->make(CostProbe::class),
            $app->make(FilterProbes::class),
            $app->make(JoinCheck::class),
            $app->make(AttributeCoverage::class),
            $app->make(RefusalReview::class),
            $app->make(ClarificationReview::class),
            $app->make(AnswerReview::class),
            $app->make(CrossCheck::class),
        ));

        // Bind LLM Driver
        // Какая модель отвечает: по умолчанию LLM_DRIVER (ollama, anthropic или openai), а в чате пользователь
        // может выбрать другую из доступных на этот запрос — это делает LlmRouter.
        $this->app->singleton(OllamaDriver::class);
        $this->app->singleton(LlmRouter::class);
        $this->app->singleton(LLMDriver::class, static fn ($app): LLMDriver => $app->make(LlmRouter::class));

        // Bind Access Control
        $this->app->singleton(AccessControlService::class);
        $this->app->singleton(MartSync::class);

        // Bind RAG Service
        $this->app->singleton(RAGService::class);

        // Bind Data Verification Layer (ТЗ v2.1 Section 7.1 - A7/A8)
        $this->app->singleton(AnswerExtractor::class);
        $this->app->singleton(ActiveSourceResolver::class);
        $this->app->singleton(NumericComparator::class);
        $this->app->singleton(VerificationLogger::class);
        $this->app->singleton(DataVerificationLayer::class, function ($app) {
            return new DataVerificationLayer(
                extractor: $app->make(AnswerExtractor::class),
                comparator: $app->make(NumericComparator::class),
                logger: $app->make(VerificationLogger::class),
                provenance: new NumericProvenanceChecker($app->make(AnswerExtractor::class)),
                // Реестр нужен, чтобы политика проверки бралась из определения
                // самого инструмента, а не из списка имён внутри слоя проверки.
                tools: $app->make(ToolRegistry::class),
            );
        });

        // Bind Data Leak Prevention Layer (ТЗ v2.1 Section 7.3 - C5)
        $this->app->singleton(LeakDetector::class);
        $this->app->singleton(LeakLogger::class);
        $this->app->singleton(DataLeakPreventionLayer::class, function ($app) {
            return new DataLeakPreventionLayer(
                detector: $app->make(LeakDetector::class),
                logger: $app->make(LeakLogger::class),
            );
        });

        // Аналитическое ядро. Схема витрины — единственный источник правды
        // о том, что агент вообще может запросить, поэтому она одна на всё
        // приложение.
        $this->app->singleton(ReadOnlyQueryGuard::class);
        $this->app->singleton(AnalyticsSchema::class);
        $this->app->singleton(PeriodResolver::class);
        $this->app->singleton(QueryCompiler::class, fn ($app) => new QueryCompiler(
            $app->make(AnalyticsSchema::class),
        ));
        $this->app->singleton(DataFreshnessProbe::class, fn ($app) => new DataFreshnessProbe(
            $app->make(ClickHouseService::class),
            $app->make(AnalyticsSchema::class),
        ));

        // Разбор вопроса опирается на справочник витрины, а не на грамматику
        // фразы: предмет вопроса признаётся товарной группой только тогда,
        // когда такое слово в номенклатуре действительно есть.
        $this->app->singleton(KnowsTheAssortment::class, fn ($app) => new ClickHouseAssortment(
            $app->make(ClickHouseService::class),
            $app->make(AnalyticsSchema::class),
        ));
        // Справочник магазинов нужен разбору вопроса, чтобы «в Москве» и «в
        // гипермаркетах» отбирали магазины, а не пропадали из вопроса молча.
        $this->app->singleton(KnowsTheStores::class, fn ($app) => new ClickHouseStores(
            $app->make(ClickHouseService::class),
        ));
        $this->app->singleton(SubjectResolver::class, fn ($app) => new SubjectResolver(
            $app->make(KnowsTheAssortment::class),
        ));
        // Устройство обменной базы читает та же проба, что проверяет
        // подключение к ней. Контракт отдельный ради проверяемости:
        // сверка соответствия — это правило, и проверять его надо
        // без живой базы MySQL.
        $this->app->singleton(
            ReadsExchangeSchema::class,
            fn ($app) => $app->make(OneCMysqlProbe::class),
        );
        // Живой поиск по той же базе — тем же объектом: одно подключение,
        // один сторож, один режим только для чтения. Разводить их по разным
        // реализациям значило бы завести второе место, где правило записано.
        $this->app->singleton(
            SearchesTheSqlSource::class,
            fn ($app) => $app->make(OneCMysqlProbe::class),
        );
        // Выгрузка читает строки той же пробой: потоком, через тот же сторож.
        $this->app->singleton(
            StreamsExchangeRows::class,
            fn ($app) => $app->make(OneCMysqlProbe::class),
        );
        // Состав отдела не знает ни один источник целиком: отдел у артикула
        // есть в 1С, категория — в витрине. Сводятся они по артикулу, иначе
        // отбор по отделу вырождается в отбор по одной его категории.
        $this->app->singleton(KnowsTheDepartments::class, fn ($app) => new OneCDepartments(
            $app->make(OneCService::class),
            $app->make(ClickHouseService::class),
            $app->make(AnalyticsSchema::class),
        ));
        // Остатки читаются из витрины, а не выгружаются из 1С целиком
        // на каждый вопрос: 1С публикует только stock/all — 80 342 строки
        // и 37,4 МБ за раз. Все они сверены с 1С до последней строки.
        $this->app->singleton(ProvidesStockRows::class, fn ($app) => new MartStockRows(
            $app->make(ClickHouseService::class),
            $app->make(AnalyticsSchema::class),
            $app->make(KnowsTheDepartments::class),
        ));

        $this->app->singleton(QueryPlanner::class, fn ($app) => new QueryPlanner(
            $app->make(IntentClassifier::class),
            $app->make(SubjectResolver::class),
            $app->make(AnalyticsSchema::class),
            $app->make(PeriodResolver::class),
            $app->make(KnowsTheDepartments::class),
            warehouses: new WarehouseResolver(
                $app->make(KnowsTheAssortment::class),
                $app->make(KnowsTheStores::class),
            ),
            // Остатки склада и отдела берутся из витрины, когда она наполняется
            // из подключённой SQL-базы: сервиса 1С по HTTP при такой схеме нет.
            martIsTheSource: static fn (): bool => OneCSetting::getActive()?->hasMysqlConnection() === true,
        ));

        // Bind Tool Registry and register tools
        $this->app->singleton(ToolRegistry::class, function ($app) {
            $registry = new ToolRegistry;

            // Существующие инструменты
            $registry->register(new NomenclatureTool);
            $registry->register(new SalesAnalyticsTool(
                $app->make(ClickHouseHealthCheck::class),
            ));
            $registry->register(new InventoryTool);
            // Продажи из 1С. Инструмент сам заявляет о доступности источника,
            // поэтому пока сервис не опубликован — модели он не предлагается.
            $registry->register(new SalesTool);
            $registry->register(new KnowledgeBaseTool(
                $app->make(RAGService::class),
            ));

            // Инструменты, не зависящие от состояния источников: они обязаны
            // работать и тогда, когда витрина лежит, — иначе агент молчит
            // ровно в тот момент, когда объяснение нужнее всего.
            $registry->register(new DataAvailabilityTool(
                $app->make(ClickHouseHealthCheck::class),
                $app->make(DataFreshnessProbe::class),
                $app->make(MartOrigin::class),
            ));
            $registry->register(new CalculatorTool);

            // Документы и сотрудники подразделений — единственная часть 1С,
            // до которой у агента не было доступа.
            $registry->register(new DepartmentRecordsTool(
                $app->make(OneCService::class),
            ));

            // Живой поиск в самой базе 1С — в дополнение к витрине, а не
            // вместо неё. Витрина отвечает быстрее и на ней держится вся
            // аналитика; этот инструмент нужен там, где важна свежесть
            // или поле, которого в витрине нет вовсе.
            $registry->register(new LiveProductSearchTool(
                $app->make(SearchesTheSqlSource::class),
                $app->make(ExchangeMapping::class),
            ));

            // Аналитические инструменты. Все зависимости у них одинаковы,
            // поэтому собираются единообразно через контейнер.
            $analyticsTools = [
                DataDictionaryTool::class,
                EntityResolutionTool::class,
                PivotQueryTool::class,
                TrendAnalysisTool::class,
                AbcXyzAnalysisTool::class,
                InventoryAnalyticsTool::class,
                OrderAnalyticsTool::class,
                ChangeExplanationTool::class,
                AnomalyDetectionTool::class,
                ProductProfileTool::class,
                AttributeAnalysisTool::class,
                UnderperformanceTool::class,
                // Замер того, что уже посоветовали: журнал ведёт приложение,
                // инструмент его только читает и сверяет с витриной.
                RecommendationReviewTool::class,
                BasketAnalysisTool::class,
                AverageCheckTool::class,
                // Показать чек: дата, магазин, сумма и товары одного чека (а не число чеков).
                ReceiptLookupTool::class,
                // Справочник магазинов из обменной базы: площадь, город, формат,
                // дата открытия и продажи в расчёте на метр.
                StoreDirectoryTool::class,
                CustomerRetentionTool::class,
                // Истории цен в витрине нет, но есть выручка и количество
                // по каждой позиции за каждый день — их частное и сравнивает
                // этот инструмент между двумя периодами.
                PriceChangeTool::class,
                // Загруженный файл. Оба доступны модели только тогда, когда
                // у пользователя активен файл, а не 1С/витрина — гейт стоит
                // в AgentService::getAuthorizedToolDefinitions(), не здесь.
                DatasetQueryTool::class,
                DatasetDocumentSearchTool::class,
            ];

            foreach ($analyticsTools as $tool) {
                // ToolRegistry отклонит инструмент, не заявивший себя
                // как read-only, — защита от записи держится здесь.
                $registry->register($app->make($tool));
            }

            return $registry;
        });

        // Bind Agent Service
        $this->app->singleton(AgentService::class, function ($app) {
            $agent = new AgentService(
                llm: $app->make(LLMDriver::class),
                accessControl: $app->make(AccessControlService::class),
                rag: $app->make(RAGService::class),
                answerExtractor: $app->make(AnswerExtractor::class),
                numericComparator: $app->make(NumericComparator::class),
                responseValidator: new ResponseValidator(
                    $app->make(AnswerExtractor::class),
                    $app->make(NumericComparator::class),
                    new NumericProvenanceChecker($app->make(AnswerExtractor::class)),
                ),
            );

            // Register all tools with the agent
            $registry = $app->make(ToolRegistry::class);
            foreach ($registry->all() as $tool) {
                $agent->registerTool($tool);
            }

            return $agent;
        });
    }

    public function boot(): void
    {
        //
    }
}
