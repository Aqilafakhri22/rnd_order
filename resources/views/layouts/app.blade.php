<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="min-h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>{{ $title ?? 'R&D & Catatan — E-ONE 1Souvenir' }}</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles

    <style>
        [x-cloak] {
            display: none !important;
        }

        :root {
            --livewire-progress-bar-color: #C89B54;
        }
    </style>
</head>
<body
    x-data="{
        sidebarOpen: false,
        sidebarCollapsed: JSON.parse(localStorage.getItem('eone_sidebar_collapsed') ?? 'false'),
        toggleCollapse() {
            this.sidebarCollapsed = !this.sidebarCollapsed;
            localStorage.setItem('eone_sidebar_collapsed', JSON.stringify(this.sidebarCollapsed));
            this.$nextTick(() => window.dispatchEvent(new Event('sidebar-resized')));
        }
    }"
    x-on:livewire:navigated.window="sidebarOpen = false"
    class="min-h-screen bg-[#F5F5F3] text-stone-900 antialiased selection:bg-[#172620] selection:text-white"
>
    <!-- Backdrop Mobile Sidebar -->
    <div
        x-cloak
        x-show="sidebarOpen"
        x-transition.opacity
        @click="sidebarOpen = false"
        style="z-index: 40;"
        class="fixed inset-0 bg-stone-950/60 lg:hidden"
    ></div>

    <div class="flex min-h-screen">
        <!-- SIDEBAR -->
        @php
            $authUser = auth()->user();
            $isAdmin = ($authUser?->role ?? null) === 'admin'
                || ($authUser && method_exists($authUser, 'isAdmin') && $authUser->isAdmin());
            $openSupportCount = \Illuminate\Support\Facades\Cache::remember('open_support_count', 30, function () {
                return \Illuminate\Support\Facades\Schema::hasTable('support_tickets')
                    ? \Illuminate\Support\Facades\DB::table('support_tickets')->where('status', 'open')->count()
                    : 0;
            });
        @endphp
        <aside
            :class="[
                sidebarOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0',
                sidebarCollapsed ? 'lg:w-20' : 'lg:w-64'
            ]"
            style="z-index: 50;"
            class="fixed lg:sticky top-0 left-0 h-screen w-64 shrink-0 bg-white border-r border-stone-200/90 flex flex-col justify-between transition-all duration-300 shadow-2xl lg:shadow-none"
        >
            <!-- Tombol Collapse Floating di Tepi Kanan Sidebar (Desktop) -->
            <button
                type="button"
                @click="toggleCollapse()"
                class="hidden lg:flex absolute -right-3.5 top-5 z-50 w-7 h-7 rounded-full bg-white hover:bg-stone-50 active:scale-95 border border-stone-200 shadow-sm text-stone-500 hover:text-stone-900 items-center justify-center transition cursor-pointer"
                title="Ciutkan / Lebarkan Sidebar"
            >
                <svg class="w-3.5 h-3.5 transition-transform duration-300" :class="sidebarCollapsed ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5 8.25 12l7.5-7.5" />
                </svg>
            </button>

            <div>
                <!-- Brand Header -->
                <div class="h-16 flex items-center justify-between px-[22px] border-b border-stone-100 overflow-hidden">
                    <a href="{{ url('/') }}" @click="sidebarOpen = false" wire:navigate class="flex items-center min-w-0 group">
                        <div class="w-9 h-9 rounded-xl bg-[#13201B] text-[#E5C185] font-mono text-xs font-extrabold flex items-center justify-center shrink-0 shadow-xs transition-transform duration-200 group-hover:scale-105">
                            E1
                        </div>
                        <div
                            :class="sidebarCollapsed ? 'lg:max-w-0 lg:opacity-0 lg:ml-0' : 'lg:max-w-[160px] lg:opacity-100 lg:ml-3'"
                            class="min-w-0 overflow-hidden whitespace-nowrap transition-all duration-300 ease-in-out ml-3"
                        >
                            <p class="text-xs font-extrabold tracking-tight text-stone-900 truncate">R&amp;D &amp; CATATAN</p>
                            <p class="text-[10px] font-mono uppercase tracking-widest text-stone-400 truncate">1SOUVENIR</p>
                        </div>
                    </a>

                    <!-- Tombol Tutup di Mobile -->
                    <button
                        type="button"
                        @click="sidebarOpen = false"
                        class="lg:hidden w-8 h-8 rounded-lg bg-stone-50 hover:bg-stone-100 active:scale-95 border border-stone-200/80 text-stone-500 hover:text-stone-900 flex items-center justify-center transition cursor-pointer shrink-0"
                        title="Tutup Menu"
                    >
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <!-- Navigasi -->
                <nav
                    x-data="{
                        currentPath: window.location.pathname,
                        pillTop: window.__eonePillTop ?? 0,
                        pillHeight: window.__eonePillHeight ?? 40,
                        pillReady: window.__eonePillReady ?? false,
                        isActive(path) {
                            if (path === '/') return this.currentPath === '/';
                            return this.currentPath === path || this.currentPath.startsWith(path + '/');
                        },
                        movePill(instant = false) {
                            this.currentPath = window.location.pathname;
                            this.$nextTick(() => {
                                const container = this.$refs.navContainer;
                                const pill = this.$refs.navPill;
                                if (!container) return;

                                const links = container.querySelectorAll('[data-nav-path]');
                                let activeEl = null;
                                links.forEach(el => {
                                    if (this.isActive(el.dataset.navPath)) {
                                        activeEl = el;
                                    }
                                });

                                if (activeEl) {
                                    const containerRect = container.getBoundingClientRect();
                                    const elRect = activeEl.getBoundingClientRect();
                                    const nextTop = elRect.top - containerRect.top + container.scrollTop;
                                    const nextHeight = elRect.height;

                                    if (instant && pill) {
                                        pill.style.transition = 'none';
                                    }

                                    this.pillTop = nextTop;
                                    this.pillHeight = nextHeight;
                                    this.pillReady = true;

                                    window.__eonePillTop = nextTop;
                                    window.__eonePillHeight = nextHeight;
                                    window.__eonePillReady = true;

                                    if (instant && pill) {
                                        pill.offsetHeight;
                                        pill.style.transition = '';
                                    }
                                } else {
                                    this.pillReady = false;
                                    window.__eonePillReady = false;
                                }
                            });
                        }
                    }"
                    x-init="movePill(!window.__eonePillReady)"
                    x-on:livewire:navigated.document="movePill(false)"
                    x-on:popstate.window="movePill(false)"
                    x-on:sidebar-resized.window="movePill(true); setTimeout(() => movePill(true), 150); setTimeout(() => movePill(true), 320);"
                    x-ref="navContainer"
                    class="relative p-3 space-y-5 overflow-y-auto max-h-[calc(100vh-8.5rem)]"
                >
                    <div
                        x-ref="navPill"
                        x-show="pillReady"
                        :style="`top: ${pillTop}px; height: ${pillHeight}px;`"
                        class="liquid-glass-nav-pill absolute left-3 right-3 rounded-xl pointer-events-none z-0"
                    ></div>

                    <!-- WORKSPACE -->
                    <div class="space-y-1">
                        <p x-show="!sidebarCollapsed" class="px-3 text-[10px] font-mono font-bold uppercase tracking-widest text-stone-400 mb-1.5 whitespace-nowrap overflow-hidden">Workspace</p>
                        @php $dashUrl = parse_url(Route::has('dashboard') ? route('dashboard') : url('/dashboard'), PHP_URL_PATH); @endphp
                        <a href="{{ $dashUrl }}" data-nav-path="{{ $dashUrl }}" @click="sidebarOpen = false" wire:navigate
                           :class="[
                               isActive('{{ $dashUrl }}') ? '!text-white' : 'text-stone-600 hover:text-stone-900 hover:bg-stone-100/70',
                               sidebarCollapsed ? 'lg:justify-center lg:px-0' : 'px-3'
                           ]"
                           title="Ringkasan"
                           class="relative z-10 flex items-center gap-3 py-2.5 rounded-xl text-xs font-bold transition-colors duration-200">
                            <svg class="w-4 h-4 shrink-0" :class="isActive('{{ $dashUrl }}') ? '!text-[#9EE2C4]' : ''" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6A2.25 2.25 0 0 1 6 3.75h2.25A2.25 2.25 0 0 1 10.5 6v2.25a2.25 2.25 0 0 1-2.25 2.25H6a2.25 2.25 0 0 1-2.25-2.25V6ZM3.75 15.75A2.25 2.25 0 0 1 6 13.5h2.25a2.25 2.25 0 0 1 2.25 2.25V18a2.25 2.25 0 0 1-2.25 2.25H6A2.25 2.25 0 0 1 3.75 18v-2.25ZM13.5 6a2.25 2.25 0 0 1 2.25-2.25H18A2.25 2.25 0 0 1 20.25 6v2.25A2.25 2.25 0 0 1 18 10.5h-2.25a2.25 2.25 0 0 1-2.25-2.25V6ZM13.5 15.75a2.25 2.25 0 0 1 2.25-2.25H18a2.25 2.25 0 0 1 2.25 2.25V18A2.25 2.25 0 0 1 18 20.25h-2.25A2.25 2.25 0 0 1 13.5 18v-2.25Z" />
                            </svg>
                            <span x-show="!sidebarCollapsed" class="truncate whitespace-nowrap">Ringkasan</span>
                        </a>
                    </div>

                    <!-- STUDIO -->
                    <div class="space-y-1">
                        <p x-show="!sidebarCollapsed" class="px-3 text-[10px] font-mono font-bold uppercase tracking-widest text-stone-400 mb-1.5 whitespace-nowrap overflow-hidden">Studio</p>

                        @php $woUrl = parse_url(Route::has('work-orders.index') ? route('work-orders.index') : url('/work-orders'), PHP_URL_PATH); @endphp
                        <a href="{{ $woUrl }}" data-nav-path="{{ $woUrl }}" @click="sidebarOpen = false" wire:navigate
                           :class="[
                               isActive('{{ $woUrl }}') ? '!text-white' : 'text-stone-600 hover:text-stone-900 hover:bg-stone-100/70',
                               sidebarCollapsed ? 'lg:justify-center lg:px-0' : 'px-3'
                           ]"
                           title="Pekerjaan R&D"
                           class="relative z-10 flex items-center gap-3 py-2.5 rounded-xl text-xs font-bold transition-colors duration-200">
                            <svg class="w-4 h-4 shrink-0" :class="isActive('{{ $woUrl }}') ? '!text-[#9EE2C4]' : ''" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m21 7.5-9-5.25L3 7.5m18 0-9 5.25m9-5.25v9l-9 5.25M3 7.5l9 5.25M3 7.5v9l9 5.25m0-9v9" />
                            </svg>
                            <span x-show="!sidebarCollapsed" class="truncate whitespace-nowrap">Pekerjaan R&amp;D</span>
                        </a>

                        @php $budgetsUrl = parse_url(Route::has('budgets.index') ? route('budgets.index') : url('/budgets'), PHP_URL_PATH); @endphp
                        <a href="{{ $budgetsUrl }}" data-nav-path="{{ $budgetsUrl }}" @click="sidebarOpen = false" wire:navigate
                           :class="[
                               isActive('{{ $budgetsUrl }}') ? '!text-white' : 'text-stone-600 hover:text-stone-900 hover:bg-stone-100/70',
                               sidebarCollapsed ? 'lg:justify-center lg:px-0' : 'px-3'
                           ]"
                           title="Anggaran & Belanja"
                           class="relative z-10 flex items-center gap-3 py-2.5 rounded-xl text-xs font-bold transition-colors duration-200">
                            <svg class="w-4 h-4 shrink-0" :class="isActive('{{ $budgetsUrl }}') ? '!text-[#9EE2C4]' : ''" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18.75a60.07 60.07 0 0 1 15.797 2.101c.727.198 1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0 0 1 3 6h-.75m0 0v-.375c0-.621.504-1.125 1.125-1.125H20.25M2.25 6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375c.621 0 1.125.504 1.125 1.125v9.75c0 .621-.504 1.125-1.125 1.125h-.375m1.5-1.5H21a.75.75 0 0 0-.75.75v.75m0 0H3.75m0 0h-.375a1.125 1.125 0 0 1-1.125-1.125V15m1.5 1.5v-.75A.75.75 0 0 0 3 15h-.75M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Zm3 0h.008v.008H18V10.5Zm-12 0h.008v.008H6V10.5Z" />
                            </svg>
                            <span x-show="!sidebarCollapsed" class="truncate whitespace-nowrap">Anggaran &amp; Belanja</span>
                        </a>
                    </div>

                    <!-- BANTUAN -->
                    <div class="space-y-1">
                        <p x-show="!sidebarCollapsed" class="px-3 text-[10px] font-mono font-bold uppercase tracking-widest text-stone-400 mb-1.5 whitespace-nowrap overflow-hidden">Bantuan</p>

                        @php $supportUrl = parse_url(Route::has('support.index') ? route('support.index') : url('/support'), PHP_URL_PATH); @endphp
                        <a href="{{ $supportUrl }}" data-nav-path="{{ $supportUrl }}" @click="sidebarOpen = false" wire:navigate
                           :class="[
                               isActive('{{ $supportUrl }}') ? '!text-white' : 'text-stone-600 hover:text-stone-900 hover:bg-stone-100/70',
                               sidebarCollapsed ? 'lg:justify-center lg:px-0' : 'justify-between px-3'
                           ]"
                           title="Company Support"
                           class="relative z-10 flex items-center gap-2 py-2.5 rounded-xl text-xs font-bold transition-colors duration-200">
                            <span class="flex items-center gap-3 min-w-0">
                                <span class="relative shrink-0">
                                    <svg class="w-4 h-4" :class="isActive('{{ $supportUrl }}') ? '!text-[#9EE2C4]' : ''" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M9.879 7.519c1.171-1.025 3.071-1.025 4.242 0 1.172 1.025 1.172 2.687 0 3.712-.203.179-.43.326-.67.442-.745.361-1.45.999-1.45 1.827v.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 5.25h.008v.008H12v-.008Z" />
                                    </svg>
                                    @if ($openSupportCount > 0)
                                        <span x-show="sidebarCollapsed" class="absolute -top-1 -right-1 w-2 h-2 rounded-full bg-amber-500 ring-2 ring-white"></span>
                                    @endif
                                </span>
                                <span x-show="!sidebarCollapsed" class="truncate whitespace-nowrap">Company Support</span>
                            </span>

                            @if ($openSupportCount > 0)
                                <span
                                    x-show="!sidebarCollapsed"
                                    class="px-1.5 py-0.5 min-w-[20px] text-center rounded-full font-mono text-[10px] font-extrabold bg-amber-500 text-stone-950 shadow-2xs shrink-0"
                                >
                                    {{ $openSupportCount }}
                                </span>
                            @endif
                        </a>
                    </div>

                    <!-- ADMINISTRASI (Hanya tampil untuk Administrator) -->
                    @if ($isAdmin)
                        <div class="space-y-1">
                            <p x-show="!sidebarCollapsed" class="px-3 text-[10px] font-mono font-bold uppercase tracking-widest text-stone-400 mb-1.5 whitespace-nowrap overflow-hidden">Administrasi</p>

                            @php $usersUrl = parse_url(Route::has('users.index') ? route('users.index') : url('/users'), PHP_URL_PATH); @endphp
                            <a href="{{ $usersUrl }}" data-nav-path="{{ $usersUrl }}" @click="sidebarOpen = false" wire:navigate
                               :class="[
                                   isActive('{{ $usersUrl }}') ? '!text-white' : 'text-stone-600 hover:text-stone-900 hover:bg-stone-100/70',
                                   sidebarCollapsed ? 'lg:justify-center lg:px-0' : 'px-3'
                               ]"
                               title="Tim & Akses"
                               class="relative z-10 flex items-center gap-3 py-2.5 rounded-xl text-xs font-bold transition-colors duration-200">
                                <svg class="w-4 h-4 shrink-0" :class="isActive('{{ $usersUrl }}') ? '!text-[#9EE2C4]' : ''" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 19.128a9.38 9.38 0 0 0 2.625.372 9.337 9.337 0 0 0 4.121-.952 4.125 4.125 0 0 0-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 0 1 8.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0 1 11.964-3.07M12 6.375a3.375 3.375 0 1 1-6.75 0 3.375 3.375 0 0 1 6.75 0Zm8.25 2.25a2.625 2.625 0 1 1-5.25 0 2.625 2.625 0 0 1 5.25 0Z" />
                                </svg>
                                <span x-show="!sidebarCollapsed" class="truncate whitespace-nowrap">Tim &amp; Akses</span>
                            </a>
                        </div>
                    @endif
                </nav>
            </div>

            <!-- Profil User Bawah Sidebar -->
            @auth
                @php
                    $roleDisplay = match ($authUser->role ?? null) {
                        'admin' => 'Administrator',
                        'rnd' => 'Tim R&D',
                        'qc' => 'Quality Control (QC)',
                        'staff' => 'Staff / Produksi',
                        default => ucfirst($authUser->role ?? 'User'),
                    };
                @endphp
                <div class="p-3 border-t border-stone-100">
                    <div
                        :class="sidebarCollapsed ? 'lg:justify-center lg:p-1.5' : 'p-2'"
                        class="flex items-center gap-2.5 rounded-xl bg-stone-50 border border-stone-200/70 transition-all hover:bg-stone-100/80"
                    >
                        <div class="w-8 h-8 rounded-full bg-[#172620] text-[#E5C185] text-xs font-extrabold flex items-center justify-center shrink-0">
                            {{ strtoupper(substr($authUser->name ?? 'U', 0, 1)) }}
                        </div>
                        <div x-show="!sidebarCollapsed" class="min-w-0 overflow-hidden whitespace-nowrap">
                            <p class="text-xs font-extrabold text-stone-900 truncate">{{ $authUser->name }}</p>
                            <p class="text-[10px] text-stone-500 truncate">{{ $roleDisplay }}</p>
                        </div>
                    </div>
                </div>
            @endauth
        </aside>

        <!-- KONTEN KANAN -->
        <div class="flex-1 flex flex-col min-w-0 min-h-screen">
            <!-- TOPBAR -->
            <header class="bg-white/95 border-b border-stone-200/80 sticky top-0 z-30 h-16 px-4 sm:px-6 flex items-center justify-between gap-4">
                <div class="flex items-center gap-2.5">
                    <button
                        type="button"
                        @click="sidebarOpen = true"
                        class="lg:hidden w-9 h-9 rounded-xl bg-stone-50 hover:bg-stone-100 active:scale-95 border border-stone-200 flex items-center justify-center text-stone-700 transition cursor-pointer"
                    >
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5M3.75 12h16.5m-16.5 5.25h16.5" />
                        </svg>
                    </button>

                    <div class="hidden sm:flex items-center gap-2 px-3 py-1.5 rounded-xl bg-stone-50 border border-stone-200/80 text-xs font-semibold text-stone-700">
                        <span class="w-1.5 h-1.5 rounded-full bg-[#C89B54]"></span>
                        <span>{{ now()->timezone('Asia/Jakarta')->translatedFormat('l, d F Y') }}</span>
                    </div>

                    <div
                        x-data="{
                            time: '',
                            timer: null,
                            updateClock() {
                                const now = new Date();
                                this.time = now.toLocaleTimeString('id-ID', {
                                    timeZone: 'Asia/Jakarta',
                                    hour: '2-digit',
                                    minute: '2-digit',
                                    second: '2-digit'
                                }).replaceAll('.', ':') + ' WIB';
                            }
                        }"
                        x-init="
                            updateClock();
                            if (timer) clearInterval(timer);
                            timer = setInterval(() => updateClock(), 1000);
                        "
                        class="px-3 py-1.5 rounded-xl bg-stone-50 border border-stone-200/80 font-mono text-xs font-bold text-stone-800"
                    >
                        <span x-text="time">{{ now()->timezone('Asia/Jakarta')->format('H:i:s') }} WIB</span>
                    </div>
                </div>

                <div class="flex items-center gap-2 sm:gap-3">
                    @auth
                        <form method="POST" action="{{ route('logout') }}">
                            @csrf
                            <button
                                type="submit"
                                class="h-9 px-3.5 rounded-xl bg-white hover:bg-red-50 active:scale-95 border border-stone-200 hover:border-red-200 text-xs font-bold text-red-600 flex items-center gap-1.5 transition cursor-pointer"
                            >
                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0 0 13.5 3h-6a2.25 2.25 0 0 0-2.25 2.25v13.5A2.25 2.25 0 0 0 7.5 21h6a2.25 2.25 0 0 0 2.25-2.25V15m3 0 3-3m0 0-3-3m3 3H9" />
                                </svg>
                                <span>Logout</span>
                            </button>
                        </form>
                    @endauth
                </div>
            </header>

            <!-- MAIN CONTENT -->
            <main class="flex-1 bg-[#F5F5F3]">
                <div class="animate-page-enter">
                    {{ $slot }}
                </div>
            </main>
        </div>
    </div>

    <!-- Floating Bottom Navigation (iOS Liquid Glass Draggable Pill) -->
    @php
        $mobileNavItems = [
            [
                'key' => 'dashboard',
                'label' => 'Beranda',
                'url' => $dashUrl,
                'active' => request()->routeIs('dashboard'),
            ],
            [
                'key' => 'work-orders',
                'label' => 'Pekerjaan',
                'url' => $woUrl,
                'active' => request()->routeIs('work-orders.*'),
            ],
            [
                'key' => 'budgets',
                'label' => 'Anggaran',
                'url' => $budgetsUrl,
                'active' => request()->routeIs('budgets.*'),
            ],
            [
                'key' => 'support',
                'label' => 'Support',
                'url' => $supportUrl,
                'active' => request()->routeIs('support.*'),
                'badge' => $openSupportCount ?? 0,
            ],
        ];
    @endphp

    <nav
        x-data="{
            items: @js(collect($mobileNavItems)->map(fn($i) => [
                'key' => $i['key'],
                'label' => $i['label'],
                'href' => $i['url'],
                'active' => $i['active'],
            ])->values()),
            activeIndex: 0,
            hoverIndex: 0,
            pillX: 4,
            pillW: 80,
            scaleX: 1,
            scaleY: 1,
            dragging: false,
            moved: false,
            startX: 0,
            startPillX: 0,

            init() {
                const idx = this.items.findIndex(i => i.active);
                this.activeIndex = idx >= 0 ? idx : 0;
                this.hoverIndex = this.activeIndex;

                this.$nextTick(() => this.snapTo(this.activeIndex, false));
                window.addEventListener('resize', () => this.snapTo(this.activeIndex, false));
            },

            getTabMetrics(index) {
                const tabs = this.$refs.track?.querySelectorAll('[data-nav-tab]');
                if (!tabs || !tabs[index]) return { left: 4, width: 80 };
                const el = tabs[index];
                return { left: el.offsetLeft, width: el.offsetWidth };
            },

            snapTo(index, animate = true) {
                const { left, width } = this.getTabMetrics(index);
                this.pillX = left;
                this.pillW = width;
                this.scaleX = 1;
                this.scaleY = 1;
                this.hoverIndex = index;
            },

            onPointerDown(e) {
                const track = this.$refs.track;
                if (!track) return;

                this.dragging = true;
                this.moved = false;
                this.startX = e.clientX;
                this.startPillX = this.pillX;

                this.scaleX = 1.06;
                this.scaleY = 1.08;

                track.setPointerCapture(e.pointerId);
            },

            onPointerMove(e) {
                if (!this.dragging) return;
                const track = this.$refs.track;
                const dx = e.clientX - this.startX;

                if (Math.abs(dx) > 4) {
                    this.moved = true;
                }

                const minX = 4;
                const maxX = track.clientWidth - this.pillW - 4;
                const nextX = Math.max(minX, Math.min(maxX, this.startPillX + dx));

                const stretch = Math.min(Math.abs(dx) / 500, 0.12);
                this.scaleX = 1.06 + stretch;
                this.scaleY = 1.08 - (stretch * 0.4);
                this.pillX = nextX;

                const pillCenter = nextX + (this.pillW / 2);
                const tabs = track.querySelectorAll('[data-nav-tab]');
                let closest = this.activeIndex;
                let minDist = Infinity;

                tabs.forEach((tab, idx) => {
                    const tabCenter = tab.offsetLeft + (tab.offsetWidth / 2);
                    const dist = Math.abs(pillCenter - tabCenter);
                    if (dist < minDist) {
                        minDist = dist;
                        closest = idx;
                    }
                });

                this.hoverIndex = closest;
                const targetWidth = tabs[closest]?.offsetWidth;
                if (targetWidth) {
                    this.pillW = targetWidth;
                }
            },

            onPointerUp(e) {
                if (!this.dragging) return;
                const track = this.$refs.track;
                this.dragging = false;

                if (track && track.hasPointerCapture(e.pointerId)) {
                    track.releasePointerCapture(e.pointerId);
                }

                const targetIdx = this.hoverIndex;
                this.snapTo(targetIdx, true);

                if (this.moved && targetIdx !== this.activeIndex) {
                    this.activeIndex = targetIdx;
                    const target = this.items[targetIdx];
                    if (target?.href) {
                        setTimeout(() => Livewire.navigate(target.href), 110);
                    }
                }

                setTimeout(() => {
                    this.moved = false;
                }, 0);
            },

            selectTab(index, href) {
                if (this.moved) return;
                this.activeIndex = index;
                this.snapTo(index, true);
                if (href) {
                    setTimeout(() => Livewire.navigate(href), 110);
                }
            }
        }"
        aria-label="Navigasi Utama"
        class="lg:hidden fixed bottom-4 inset-x-4 z-50 flex justify-center pointer-events-none"
    >
        <div
            x-ref="track"
            @pointerdown="onPointerDown($event)"
            @pointermove="onPointerMove($event)"
            @pointerup="onPointerUp($event)"
            @pointercancel="onPointerUp($event)"
            class="pointer-events-auto relative inline-flex items-center p-1 rounded-full bg-[#242320]/95 backdrop-blur-xl border border-white/10 shadow-[0_14px_34px_rgba(0,0,0,0.4)] touch-none select-none"
        >
            <!-- Kapsul Liquid Glass yang Bisa Digeser -->
            <div
                class="nav-liquid-pill"
                :style="`
                    width: ${pillW}px;
                    transform: translate3d(${pillX}px, 0, 0) scale(${scaleX}, ${scaleY});
                    transition: ${dragging
                        ? 'width 0.18s ease, transform 0.04s linear'
                        : 'transform 0.42s cubic-bezier(0.34, 1.56, 0.64, 1), width 0.32s cubic-bezier(0.34, 1.56, 0.64, 1)'};
                `"
            ></div>

            @foreach ($mobileNavItems as $index => $item)
                <a
                    href="{{ $item['url'] }}"
                    data-nav-tab
                    @click.prevent="selectTab({{ $index }}, '{{ $item['url'] }}')"
                    :class="hoverIndex === {{ $index }} ? 'text-white scale-105' : 'text-stone-300/90 hover:text-white'"
                    class="relative z-10 px-4 py-2 rounded-full text-xs font-extrabold tracking-tight transition-all duration-200 flex items-center gap-1.5 whitespace-nowrap cursor-pointer"
                >
                    <span>{{ $item['label'] }}</span>

                    @if (!empty($item['badge']) && $item['badge'] > 0)
                        <span class="px-1.5 py-0.2 rounded-full bg-[#C49A52] text-[#13201B] text-[9px] font-black leading-tight">
                            {{ $item['badge'] }}
                        </span>
                    @endif
                </a>
            @endforeach
        </div>
    </nav>

    <script>
        window.flipDelete = function (gridSelector, eventName, id, deleteFn) {
            const grid = document.querySelector(gridSelector);
            const items = grid ? Array.from(grid.querySelectorAll('[data-card]')) : [];
            const firstRects = new Map(items.map(el => [el.dataset.id, el.getBoundingClientRect()]));

            window.dispatchEvent(new CustomEvent(eventName, { detail: { id: Number(id) } }));

            setTimeout(async () => {
                await deleteFn();

                requestAnimationFrame(() => {
                    const newGrid = document.querySelector(gridSelector);
                    if (!newGrid) return;
                    const remaining = Array.from(newGrid.querySelectorAll('[data-card]'));

                    remaining.forEach(el => {
                        const first = firstRects.get(el.dataset.id);
                        if (!first) return;
                        const last = el.getBoundingClientRect();
                        const dx = first.left - last.left;
                        const dy = first.top - last.top;

                        if (dx !== 0 || dy !== 0) {
                            el.style.transition = 'none';
                            el.style.transform = `translate(${dx}px, ${dy}px)`;
                            el.getBoundingClientRect();
                            el.style.transition = 'transform 0.35s cubic-bezier(0.22, 1, 0.36, 1)';
                            el.style.transform = '';
                        }
                    });
                });
            }, 320);
        };
    </script>

    @livewireScripts

    <!-- iOS Liquid Glass Toast (Bisa Ditahan & Digeser Kenyal) -->
    <div
        x-data="{
            show: false,
            message: '',
            timer: null,
            dragging: false,
            startX: 0,
            startY: 0,
            offsetX: 0,
            offsetY: 0,
            scaleX: 1,
            scaleY: 1,
            glareX: 50,
            glareY: 0,
            open(msg) {
                if (!msg) return;
                this.message = msg;
                this.resetPhysics();
                this.show = true;
                this.startTimer();
            },
            resetPhysics() {
                this.offsetX = 0;
                this.offsetY = 0;
                this.scaleX = 1;
                this.scaleY = 1;
                this.glareX = 50;
                this.glareY = 0;
            },
            startTimer() {
                clearTimeout(this.timer);
                this.timer = setTimeout(() => {
                    if (!this.dragging) this.dismiss();
                }, 3800);
            },
            dismiss() {
                clearTimeout(this.timer);
                this.show = false;
                setTimeout(() => this.resetPhysics(), 250);
            },
            onDown(e) {
                if (e.target.closest('button')) return;
                this.dragging = true;
                clearTimeout(this.timer);
                this.startX = e.clientX - this.offsetX;
                this.startY = e.clientY - this.offsetY;
                // Efek membesar sedikit saat ditekan (haptic visual iOS)
                this.scaleX = 1.03;
                this.scaleY = 1.03;
                e.currentTarget.setPointerCapture(e.pointerId);
            },
            onMove(e) {
                if (!this.dragging) return;
                const rawX = e.clientX - this.startX;
                const rawY = e.clientY - this.startY;

                // Efek rubber-band (elastis seperti cairan kaca)
                this.offsetX = rawX;
                this.offsetY = rawY < 0 ? rawY * 0.35 : rawY * 0.75;

                // Efek melar (jelly stretch) searah tarikan
                const stretch = Math.min(Math.abs(rawX) / 600, 0.12);
                this.scaleX = 1.03 + stretch;
                this.scaleY = 1.03 - (stretch * 0.55);

                // Geser kilau cahaya di kaca mengikuti arah jari/kursor
                const rect = e.currentTarget.getBoundingClientRect();
                this.glareX = Math.max(0, Math.min(100, ((e.clientX - rect.left) / rect.width) * 100));
                this.glareY = Math.max(0, Math.min(100, ((e.clientY - rect.top) / rect.height) * 100));
            },
            onUp(e) {
                if (!this.dragging) return;
                this.dragging = false;
                if (e.currentTarget.hasPointerCapture(e.pointerId)) {
                    e.currentTarget.releasePointerCapture(e.pointerId);
                }

                // Jika ditarik jauh ke samping (> 95px) atau ke bawah (> 60px), lempar keluar & tutup
                if (Math.abs(this.offsetX) > 95 || this.offsetY > 60) {
                    this.offsetX = this.offsetX !== 0 ? Math.sign(this.offsetX) * 320 : 0;
                    this.offsetY = this.offsetY > 60 ? 140 : this.offsetY;
                    this.dismiss();
                } else {
                    // Memantul kenyal kembali ke posisi semula
                    this.resetPhysics();
                    this.startTimer();
                }
            },
            init() {
                @if (session('success'))
                    this.open(@js(session('success')));
                @endif
            }
        }"
        @notify.window="open($event.detail.message)"
        x-show="show"
        x-cloak
        x-transition:enter="transition ease-out duration-200"
        x-transition:enter-start="opacity-0 translate-y-3 scale-95"
        x-transition:enter-end="opacity-100 translate-y-0 scale-100"
        x-transition:leave="transition ease-in duration-150"
        x-transition:leave-start="opacity-100"
        x-transition:leave-end="opacity-0"
        class="liquid-glass-wrapper"
    >
        <div
            @pointerdown="onDown($event)"
            @pointermove="onMove($event)"
            @pointerup="onUp($event)"
            @pointercancel="onUp($event)"
            :style="`
                color: #ffffff;
                --glare-x: ${glareX}%;
                --glare-y: ${glareY}%;
                transform: translate3d(${offsetX}px, ${offsetY}px, 0) scale(${scaleX}, ${scaleY});
                opacity: ${Math.max(0.25, 1 - Math.abs(offsetX) / 260)};
                transition: ${dragging ? 'none' : 'transform 0.42s cubic-bezier(0.34, 1.56, 0.64, 1), opacity 0.2s ease'};
            `"
            class="liquid-glass-clear rounded-full px-3.5 py-2.5 flex items-center justify-between gap-4 text-xs text-white max-w-sm cursor-grab active:cursor-grabbing"
        >
            <div class="relative z-10 flex items-center gap-3 min-w-0 pointer-events-none">
                <span class="w-6 h-6 rounded-full bg-[#354E42]/70 text-[#8FD4B6] flex items-center justify-center text-xs font-bold shrink-0">
                    &#10003;
                </span>
                <span style="color: #ffffff;" class="truncate font-bold tracking-tight text-white" x-text="message"></span>
            </div>

            <button
                type="button"
                @click.stop="dismiss()"
                style="color: #C49A52;"
                class="relative z-10 hover:text-[#E5C185] font-extrabold uppercase text-[11px] tracking-wide px-2 py-0.5 rounded-full hover:bg-white/10 transition cursor-pointer shrink-0"
            >
                OK
            </button>
        </div>
    </div>
</body>
</html>