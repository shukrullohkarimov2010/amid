@props(['name', 'selected' => [], 'id'])

{{--
    Выбор категорий витрины: найденные в поиске добавляются в список, выбранные уходят скрытыми полями $name.
    Поиск идёт по тому же адресу, что и закрепление категорий за пользователем.
--}}
<div
    x-data="{
        selected: {{ \Illuminate\Support\Js::from(array_values($selected)) }},
        query: '',
        results: [],
        loading: false,
        failed: '',
        timer: null,
        seq: 0,
        url: '{{ route('admin.categories.search') }}',
        async search() {
            const mine = ++this.seq;
            this.loading = true;
            this.failed = '';
            try {
                const response = await fetch(this.url + '?q=' + encodeURIComponent(this.query), {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                });
                const body = await response.json().catch(() => ({}));
                if (mine !== this.seq) return;
                if (!response.ok) {
                    this.failed = body.message || 'Не удалось получить список категорий.';
                    this.results = [];
                } else {
                    this.results = body.categories || [];
                }
            } catch (e) {
                if (mine !== this.seq) return;
                this.failed = 'Нет связи с сервером.';
                this.results = [];
            } finally {
                if (mine === this.seq) this.loading = false;
            }
        },
        typed() {
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.search(), 300);
        },
        add(name) {
            if (!this.selected.includes(name)) this.selected.push(name);
        },
        remove(name) {
            this.selected = this.selected.filter((n) => n !== name);
        },
    }"
    {{ $attributes }}
>
    <div class="flex flex-wrap gap-2" aria-live="polite">
        <template x-for="name in selected" :key="name">
            <span class="inline-flex items-center gap-1.5 rounded-full bg-brand-50 px-3 py-1 text-sm font-medium text-brand-800">
                <span x-text="name"></span>
                <button type="button" class="text-brand-700 hover:text-brand-950" @click="remove(name)" :aria-label="'Убрать категорию ' + name">&times;</button>
                <input type="hidden" name="{{ $name }}" :value="name">
            </span>
        </template>
        <p x-show="selected.length === 0" class="text-sm text-graphite-600">Категории не выбраны.</p>
    </div>

    <div class="mt-3">
        <label class="label" for="{{ $id }}">Найти категорию в витрине</label>
        <input id="{{ $id }}" class="input" type="search" x-model="query" @input="typed()" @focus="if (results.length === 0 && !loading) search()" placeholder="Например: молочные" autocomplete="off">
        <p x-show="loading" class="field-hint">Поиск…</p>
        <p x-show="failed" x-text="failed" class="mt-1 text-sm text-red-700"></p>

        <ul x-show="results.length > 0" class="mt-2 max-h-56 divide-y divide-line overflow-y-auto rounded-lg border border-line">
            <template x-for="item in results" :key="item.name">
                <li class="flex items-center justify-between gap-3 px-3 py-2 text-sm">
                    <span class="min-w-0 break-words">
                        <span x-text="item.name"></span>
                        <span class="ml-1 text-xs text-graphite-500" x-text="'товаров: ' + item.products"></span>
                    </span>
                    <button type="button" class="btn-secondary !px-2 !py-1 text-xs" :disabled="selected.includes(item.name)" @click="add(item.name)" x-text="selected.includes(item.name) ? 'Выбрана' : 'Выбрать'"></button>
                </li>
            </template>
        </ul>
    </div>
</div>
