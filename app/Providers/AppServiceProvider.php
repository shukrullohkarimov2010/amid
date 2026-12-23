<?php

namespace App\Providers;

use App\Contracts\DescribesColumnTypes;
use App\Contracts\GrantsReadAccess;
use App\Contracts\ProbesTheSqlSource;
use App\Models\AlertEvent;
use App\Models\AlertRule;
use App\Models\ConversationExport;
use App\Models\Dashboard;
use App\Models\DatabaseAccessRequest;
use App\Models\Department;
use App\Models\ScheduledReport;
use App\Models\ScheduledReportRun;
use App\Models\User;
use App\Policies\AlertOwnershipPolicy;
use App\Policies\ChatAccessPolicy;
use App\Policies\ConversationExportPolicy;
use App\Policies\DashboardPolicy;
use App\Policies\DatabaseAccessRequestPolicy;
use App\Services\Alerts\Notices;
use App\Services\Alerts\ScheduleSlots;
use App\Services\Analytics\SourceHealth;
use App\Services\Data\MysqlReadGrantExecutor;
use App\Services\Data\OneCMysqlProbe;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(SourceHealth::class);
        $this->app->bind(ProbesTheSqlSource::class, OneCMysqlProbe::class);
        $this->app->bind(GrantsReadAccess::class, MysqlReadGrantExecutor::class);
        $this->app->bind(DescribesColumnTypes::class, OneCMysqlProbe::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Время хранится в UTC, а человеку показывается по часам компании: приветствие, «сегодня», даты в таблицах.
        Carbon::macro('companyTime', function (): Carbon {
            /** @var Carbon $this */
            return $this->copy()->setTimezone(ScheduleSlots::timezone());
        });

        Gate::policy(Department::class, ChatAccessPolicy::class);
        Gate::policy(ConversationExport::class, ConversationExportPolicy::class);
        Gate::policy(DatabaseAccessRequest::class, DatabaseAccessRequestPolicy::class);
        // Дашборды: чужой и недоступный отвечает 404. Правила, события и отчёты оповещений видит только владелец.
        Gate::policy(Dashboard::class, DashboardPolicy::class);
        Gate::policy(AlertRule::class, AlertOwnershipPolicy::class);
        Gate::policy(AlertEvent::class, AlertOwnershipPolicy::class);
        Gate::policy(ScheduledReport::class, AlertOwnershipPolicy::class);
        Gate::policy(ScheduledReportRun::class, AlertOwnershipPolicy::class);
        Gate::define('manage-one-c', static fn (User $user): bool => $user->hasRole('admin'));
        // Раздел «Аналитика»: администратору открыт всегда, остальным — по праву view_analytics, которое выдаёт администратор.
        Gate::define('view-analytics', static fn (User $user): bool => $user->hasRole('admin') || $user->can('view_analytics'));
        // Подать запрос на подключение базы могут рабочие роли; заказчик и администратор — нет
        // (администратор не просит у самого себя: он подключает базу на странице «1С»).
        Gate::define('request-db-access', static fn (User $user): bool => ! $user->hasRole('admin') && $user->can('request_db_access'));

        // Значок «запросы на подключение базы» в шапке: гость и страницы без входа получают 0.
        View::composer('layouts.*', static function (ViewContract $view): void {
            $view->with('dbAccessBadgeCount', DatabaseAccessRequest::badgeCountFor(request()->user()));
            // Число непрочитанного — события правил и готовые отчёты — на колокольчике в шапке и у пункта «Оповещения».
            // Считается один раз за запрос: компоновщик вызывается для каждого шаблона раскладки.
            $request = request();

            if (! $request->attributes->has('alerts_unread_count')) {
                $request->attributes->set('alerts_unread_count', Notices::unreadCountFor($request->user()));
            }

            $view->with('alertsUnreadCount', $request->attributes->get('alerts_unread_count'));
        });
    }
}
