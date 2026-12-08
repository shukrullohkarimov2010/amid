{{--
    Памятка «что даёт роль»: набор по умолчанию. Возможности ролей администратор меняет на странице «Роли и права»;
    1С и администрирование — только admin; чат и переданные диалоги — всем ролям.
--}}
<aside class="card p-5 sm:p-6">
    <h2 class="card-title">Что даёт роль</h2>
    <p class="field-hint !mt-1">Чат и переданные диалоги доступны всем ролям. Это набор по умолчанию: точные возможности ролей настраиваются на странице <a href="{{ route('admin.roles.index') }}" class="link">«Роли и права»</a>.</p>

    <dl class="mt-4 space-y-3.5">
        @foreach ([
            [\App\Enums\WorkspaceRole::Admin, 'Полный доступ: пользователи, аналитика, подключение к 1С.'],
            [\App\Enums\WorkspaceRole::CategoryManager, 'Рабочее место категорийного менеджера: продажи, остатки, номенклатура, нехватка и залежавшееся — только по закреплённым категориям.'],
            [\App\Enums\WorkspaceRole::Client, 'Рабочее место заказчика, только свои данные.'],
            [\App\Enums\WorkspaceRole::Marketer, 'Рабочее место маркетолога и аналитика.'],
            [\App\Enums\WorkspaceRole::FinancialAnalyst, 'Рабочее место финансового аналитика и аналитика.'],
        ] as [$role, $text])
            <div>
                <dt><x-page.role-badge :role="$role->value" /></dt>
                <dd class="mt-1.5 text-sm leading-5 text-graphite-600">{{ $text }}</dd>
            </div>
        @endforeach
    </dl>
</aside>
