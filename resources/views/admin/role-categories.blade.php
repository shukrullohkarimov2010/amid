<x-app-layout>
    {{--
        Категории для права роли. Данные: $permission, $permissionLabel, $roles (без администратора), $holds (роль => есть ли право),
        $chosen (роль => выбранные категории).
    --}}
    <x-slot name="header">
        <x-page.header
            eyebrow="Роли и права"
            :title="'Категории: '.$permissionLabel"
            description="Для каждой роли выберите, на какие категории действует это право. Без выбора — на все категории."
        >
            <a href="{{ route('admin.roles.index') }}" class="btn-secondary">
                <x-page.icon name="arrow-left" class="h-4 w-4" /> К ролям и правам
            </a>
        </x-page.header>
    </x-slot>

    <div class="space-y-5">
        @if (session('status'))
            <x-page.alert type="success">{{ session('status') }}</x-page.alert>
        @endif

        @if ($errors->any())
            <x-page.alert type="error">
                <ul class="space-y-0.5">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </x-page.alert>
        @endif

        @if ($missing !== [])
            <x-page.alert type="warning">Этих категорий в витрине больше нет: {{ implode(', ', $missing) }}. Они отмечены красным — уберите их и выберите нужные из списка.</x-page.alert>
        @endif

        @if ($permission !== 'module.analytics' && config('chat.engine') === 'sql')
            <x-page.alert type="info">
                В чате выбранные категории действуют на
                {{ $permission === 'module.warehouse' ? 'остатки, списания и перемещения' : 'вопросы только по справочнику товаров (без продаж и остатков)' }}.
            </x-page.alert>
        @elseif ($permission !== 'module.analytics')
            <x-page.alert type="warning">
                Для права «{{ $permissionLabel }}» ограничение по категориям пока закрывает его инструменты целиком: внутри карточек
                номенклатуры и остатков категории ещё не отфильтровываются, а показывать чужие нельзя. Ограничение по категориям
                полностью работает для права «Аналитика продаж».
            </x-page.alert>
        @endif

        <form method="POST" action="{{ route('admin.roles.categories.update', $permission) }}" class="space-y-5">
            @csrf
            @method('PUT')

            @foreach ($roles as $role)
                @php
                    $selected = $chosen[$role->name];
                    $mode = old('scope.'.$role->name, $selected === [] ? 'all' : 'selected');
                @endphp
                <section class="card p-5 sm:p-6" x-data="{ mode: @js($mode) }">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="flex items-center gap-3">
                            <x-page.role-badge :role="$role->name" />
                            @unless ($holds[$role->name])
                                <span class="text-xs text-graphite-500">у роли это право выключено</span>
                            @endunless
                        </div>

                        <div class="dba-seg" role="radiogroup" aria-label="Категории роли {{ \App\Enums\WorkspaceRole::from($role->name)->label() }}">
                            <label class="dba-seg-btn cursor-pointer" :aria-pressed="mode === 'all'">
                                <input type="radio" class="sr-only" name="scope[{{ $role->name }}]" value="all" x-model="mode"> Все категории
                            </label>
                            <label class="dba-seg-btn cursor-pointer" :aria-pressed="mode === 'selected'">
                                <input type="radio" class="sr-only" name="scope[{{ $role->name }}]" value="selected" x-model="mode"> Только выбранные
                            </label>
                        </div>
                    </div>

                    <div x-show="mode === 'selected'" x-cloak class="mt-4">
                        <x-page.category-picker :name="'categories['.$role->name.'][]'" :selected="$selected" :missing="$missing" :id="'category-search-'.$role->name" />
                    </div>
                    <p x-show="mode === 'all'" class="field-hint !mt-3">Право действует на все категории (с учётом категорий, закреплённых за пользователем).</p>
                </section>
            @endforeach

            <div class="flex flex-wrap items-center justify-between gap-3">
                <p class="field-hint !mt-0">Если у пользователя ещё и закреплены категории, он видит только те, что разрешены и там, и здесь.</p>
                <button type="submit" class="btn-primary">
                    <x-page.icon name="check" class="h-4 w-4" /> Сохранить категории
                </button>
            </div>
        </form>
    </div>
</x-app-layout>
