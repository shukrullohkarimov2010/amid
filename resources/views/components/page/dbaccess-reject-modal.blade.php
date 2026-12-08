@props(['request'])

{{-- Окно «Отклонить запрос»: комментарий автору. Открывается событием open-modal с именем dba-reject. --}}
@php
    $fromReject = old('_dba_form') === 'reject';
@endphp
<x-modal name="dba-reject" max-width="md" focusable :show="$fromReject && $errors->any()">
    <form method="POST" action="{{ route('db-access.reject', $request) }}" class="p-6" x-data="dbaForm" @submit="submit()">
        @csrf
        <input type="hidden" name="_dba_form" value="reject">
        <div class="flex items-start gap-4">
            <span class="grid h-11 w-11 flex-none place-items-center rounded-full bg-rose-50 text-rose-700">
                <x-page.icon name="alert" class="h-5 w-5" />
            </span>
            <div class="min-w-0 flex-1">
                <h2 class="card-title">Отклонить запрос?</h2>
                <p class="mt-2 text-sm leading-6 text-graphite-600">Автор увидит отказ и ваш комментарий в разделе «Мои запросы». Подключение не изменится.</p>
            </div>
        </div>

        <div class="mt-5">
            <label for="dba-reject-comment" class="label">Причина отказа</label>
            <textarea id="dba-reject-comment" name="comment" rows="3" maxlength="1000" required class="input {{ $fromReject && $errors->has('comment') ? 'input-invalid' : '' }}" placeholder="Например: нужна другая база или не хватает сведений">{{ $fromReject ? old('comment') : '' }}</textarea>
            @if ($fromReject) @error('comment') <p class="field-error">{{ $message }}</p> @enderror @endif
        </div>

        <div class="mt-6 flex flex-col-reverse gap-2.5 sm:flex-row sm:justify-end">
            <button type="button" class="btn-secondary" x-on:click="$dispatch('close-modal', 'dba-reject')">Назад</button>
            <button type="submit" class="btn-danger" :disabled="busy" :class="{ 'btn-loading': busy }">
                <span x-text="busy ? 'Отправляем…' : 'Отклонить запрос'">Отклонить запрос</span>
            </button>
        </div>
    </form>
</x-modal>
