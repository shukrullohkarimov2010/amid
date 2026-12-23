<!DOCTYPE html>
<html lang="ru" class="scroll-smooth">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="user-role" content="{{ auth()->user()?->roles->pluck('name')->first() ?? 'guest' }}">
        <meta name="theme-color" content="#347f24">
        <meta name="color-scheme" content="light">
        <title>{{ $title ?? config('app.name', 'Амид AI').' — рабочее пространство' }}</title>

        <link rel="preconnect" href="https://fonts.bunny.net" crossorigin>
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700,800&display=swap" rel="stylesheet">

        {{-- Состояние боковой панели ставится до первой отрисовки, иначе при
             каждом переходе по страницам панель мигала бы раскрытой. На странице
             чата без сохранённого выбора панель свёрнута: чату нужна ширина. --}}
        <script>
            (function () {
                try {
                    var saved = window.localStorage.getItem('amid.sidebar');
                    var onChat = {{ request()->routeIs('chat') ? 'true' : 'false' }};
                    if (saved === 'collapsed' || (saved === null && onChat)) {
                        document.documentElement.dataset.sidebar = 'collapsed';
                    }
                } catch (e) {}
            })();
        </script>

        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body>
        {{-- Ссылка для клавиатуры: без неё табуляция на каждой странице
             начинается с пунктов меню. Видна только в фокусе. --}}
        <a href="#content" class="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-[100] focus:rounded-control focus:bg-graphite-900 focus:px-4 focus:py-2.5 focus:text-sm focus:font-semibold focus:text-white">
            Перейти к содержимому
        </a>

        <div class="app-shell" x-data="appShell" @keydown.escape.window="closeMobile()">
            @include('layouts.navigation')

            <div class="app-main">
                @include('layouts.header')

                <main id="content" class="app-content">
                    @isset($header)
                        <header class="mb-8">{{ $header }}</header>
                    @endisset
                    {{ $slot }}
                </main>

                <footer class="app-footer">
                    <div class="divider mb-6"></div>
                    <div class="flex flex-col gap-3 text-xs text-graphite-600 sm:flex-row sm:items-center sm:justify-between">
                        <p>© {{ now()->companyTime()->year }} {{ config('app.name', 'Амид AI') }}. Защищённое рабочее пространство.</p>
                        <p class="inline-flex items-center gap-2">
                            <span class="status-dot"></span> Доступ к данным определяется вашей ролью
                        </p>
                    </div>
                </footer>
            </div>

            <x-toast-region />
        </div>

        @if (session('toast'))
            <script>
                document.addEventListener('DOMContentLoaded', function () {
                    window.toast(@js(session('toast')), @js(session('toast_type', 'success')));
                });
            </script>
        @endif
    </body>
</html>
