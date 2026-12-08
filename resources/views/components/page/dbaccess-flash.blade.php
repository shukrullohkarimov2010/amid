@props(['listErrors' => true])

{{-- Сообщение об успехе (flash «status») и итог ошибок проверки формы. Ошибки читаются скринридером сразу. --}}
@if (session('status'))
    <x-page.alert type="success">{{ session('status') }}</x-page.alert>
@endif

@if ($errors->any())
    <x-page.alert type="error">
        @if ($listErrors)
            <p class="font-semibold">Не удалось выполнить действие:</p>
            <ul class="mt-1 list-disc space-y-0.5 pl-5 font-medium">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @else
            Проверьте выделенные поля формы.
        @endif
    </x-page.alert>
@endif
