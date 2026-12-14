<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'Masuk — E-ONE 1Souvenir' }}</title>

    {{-- Mencegah layar berkedip terang saat halaman dimuat ulang --}}
    <script>
        if (JSON.parse(localStorage.getItem('eone_dark_mode') ?? 'false')) {
            document.documentElement.classList.add('dark');
        }
    </script>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles

    {{-- Animasi Perpindahan Halaman (View Transitions + Fade Slide) --}}
    <style>
        @view-transition {
            navigation: auto;
        }

        ::view-transition-old(root) {
            animation: 220ms cubic-bezier(0.4, 0, 1, 1) both fade-out;
        }

        ::view-transition-new(root) {
            animation: 300ms cubic-bezier(0, 0, 0.2, 1) both fade-in-slide;
        }

        @keyframes fade-out {
            from {
                opacity: 1;
                transform: translateY(0);
            }
            to {
                opacity: 0;
                transform: translateY(-6px);
            }
        }

        @keyframes fade-in-slide {
            from {
                opacity: 0;
                transform: translateY(8px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .page-enter {
            animation: fade-in-slide 0.3s cubic-bezier(0, 0, 0.2, 1) both;
        }

        /* Warna progress bar di bagian paling atas layar saat wire:navigate */
        :root {
            --livewire-progress-bar-color: #d97706;
        }
    </style>
</head>
<body 
    x-data="{ 
        darkMode: JSON.parse(localStorage.getItem('eone_dark_mode') ?? 'false') 
    }" 
    x-init="
        $watch('darkMode', val => { 
            document.documentElement.classList.toggle('dark', val); 
            localStorage.setItem('eone_dark_mode', JSON.stringify(val)); 
        });
    "
    class="antialiased min-h-screen bg-[#F8F6F2] dark:bg-stone-950 text-stone-900 dark:text-stone-100 transition-colors duration-200"
>
    <div class="page-enter">
        {{ $slot }}
    </div>

    <script>
        document.addEventListener('livewire:navigated', () => {
            if (JSON.parse(localStorage.getItem('eone_dark_mode') ?? 'false')) {
                document.documentElement.classList.add('dark');
            } else {
                document.documentElement.classList.remove('dark');
            }
        });
    </script>

    @livewireScripts
</body>
</html>