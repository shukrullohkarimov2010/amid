<?php

namespace App\Providers;

use App\Contracts\DescribesColumnTypes;
use App\Contracts\GrantsReadAccess;
use App\Contracts\ProbesTheSqlSource;
use App\Models\ConversationExport;
use App\Models\DatabaseAccessRequest;
use App\Models\Department;
use App\Models\User;
use App\Policies\ChatAccessPolicy;
use App\Policies\ConversationExportPolicy;
use App\Policies\DatabaseAccessRequestPolicy;
use App\Services\Data\MysqlReadGrantExecutor;
use App\Services\Data\OneCMysqlProbe;
use Illuminate\Contracts\View\View as ViewContract;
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
        $this->app->singleton(\App\Services\Analytics\SourceHealth::class);
        $this->app->bind(ProbesTheSqlSource::class, OneCMysqlProbe::class);
        $this->app->bind(GrantsReadAccess::class, MysqlReadGrantExecutor::class);
        $this->app->bind(DescribesColumnTypes::class, OneCMysqlProbe::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(Department::class, ChatAccessPolicy::class);
        Gate::policy(ConversationExport::class, ConversationExportPolicy::class);
        Gate::policy(DatabaseAccessRequest::class, DatabaseAccessRequestPolicy::class);
        Gate::define('manage-one-c', static fn (User $user): bool => $user->hasRole('admin'));
        // Раздел «Аналитика»: администратору открыт всегда, остальным — по праву view_analytics, которое выдаёт администратор.
        Gate::define('view-analytics', static fn (User $user): bool => $user->hasRole('admin') || $user->can('view_analytics'));
        // Подать запрос на подключение базы могут рабочие роли; заказчик и администратор — нет
        // (администратор не просит у самого себя: он подключает базу на странице «1С»).
        Gate::define('request-db-access', static fn (User $user): bool => ! $user->hasRole('admin') && $user->can('request_db_access'));

        // Значок «запросы на подключение базы» в шапке: гость и страницы без входа получают 0.
        View::composer('layouts.*', static function (ViewContract $view): void {
            $view->with('dbAccessBadgeCount', DatabaseAccessRequest::badgeCountFor(request()->user()));
        });
    }
}
