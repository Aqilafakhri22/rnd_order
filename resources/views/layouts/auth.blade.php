<!DOCTYPE html>
<html 
    lang="{{ str_replace('_', '-', app()->getLocale()) }}" 
    x-data="{ 
        darkMode: JSON.parse(localStorage.getItem('eone_dark_mode') ?? 'false') 
    }" 
    x-init="
        $watch('darkMode', val => { 
            document.documentElement.classList.toggle('dark', val); 
            localStorage.setItem('eone_dark_mode', JSON.stringify(val)); 
        }); 
        if (darkMode) document.documentElement.classList.add('dark'); 
    " 
    :class="{ 'dark': darkMode }"
>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'Masuk — E-ONE 1Souvenir' }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="antialiased min-h-screen bg-[#F8F6F2] dark:bg-stone-950 text-stone-900 dark:text-stone-100">
    {{ $slot }}
    @livewireScripts
</body>
</html>