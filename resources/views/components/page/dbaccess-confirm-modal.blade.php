@props(['name', 'action', 'title', 'text', 'confirm', 'danger' => true])

{{--
    Подтверждение опасного действия (отозвать подключение, отменить запрос) вместо confirm().
    Окно открывается событием open-modal с именем $name; действие — POST на $action.
--}}
<x-modal :name="$name" max-width="md" focusable>
    <form method="POST" action="{{ $action }}" class="p-6" x-data="dbaForm" @submit="submit()">
        @csrf
        <div class="flex items-start gap-4">
            <span @class(['grid h-11 w-11 flex-none place-items-center rounded-full', 'bg-rose-50 text-rose-700' => $danger, 'bg-brand-100 text-brand-800' => ! $danger])>
                <x-page.icon :name="$danger ? 'alert' : 'info'" class="h-5 w-5" />
            </span>
            <div class="min-w-0">
                <h2 class="card-title">{{ $title }}</h2>
                <p class="mt-2 text-sm leading-6 text-graphite-600">{{ $text }}</p>
            </div>
        </div>
        <div class="mt-6 flex flex-col-reverse gap-2.5 sm:flex-row sm:justify-end">
            <button type="button" class="btn-secondary" x-on:click="$dispatch('close-modal', @js($name))">Назад</button>
            <button type="submit" @class(['btn-danger' => $danger, 'btn-primary' => ! $danger]) :disabled="busy" :class="{ 'btn-loading': busy }">
                <span x-text="busy ? 'Отправляем…' : @js($confirm)">{{ $confirm }}</span>
            </button>
        </div>
    </form>
</x-modal>
