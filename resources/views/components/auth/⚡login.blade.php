<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Validate;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Title('Masuk — E-ONE 1Souvenir')] #[Layout('layouts.auth')] class extends Component
{
    #[Validate('required|email')]
    public string $email = '';

    #[Validate('required|string')]
    public string $password = '';

    public bool $remember = false;

    public int $failedAttempts = 0;

    public function login(): void
    {
        $this->validate();

        $throttleKey = Str::transliterate(Str::lower($this->email) . '|' . request()->ip());

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);
            $this->failedAttempts++;

            throw ValidationException::withMessages([
                'email' => "Terlalu banyak percobaan masuk. Coba lagi dalam {$seconds} detik.",
            ]);
        }

        if (! Auth::attempt(['email' => $this->email, 'password' => $this->password], $this->remember)) {
            RateLimiter::hit($throttleKey);
            $this->failedAttempts++;

            throw ValidationException::withMessages([
                'email' => 'Email atau password tidak sesuai.',
            ]);
        }

        RateLimiter::clear($throttleKey);
        session()->regenerate();

        $this->redirectIntended(default: route('dashboard', absolute: false), navigate: false);
    }
};
?>

<div class="min-h-screen bg-[#F8F6F2] text-stone-900 flex flex-col lg:flex-row selection:bg-[#1E3A2F] selection:text-[#F3F0EA] relative overflow-hidden">
    
    <!-- Ornamen Latar Belakang Halus -->
    <div class="absolute inset-0 opacity-[0.03] pointer-events-none" style="background-image: radial-gradient(#172620 1px, transparent 1px); background-size: 32px 32px;"></div>

    <!-- KOLOM KIRI: Editorial & Blueprint Showcase -->
    <div class="relative hidden lg:flex lg:w-[52%] xl:w-[55%] bg-[#13201B] flex-col justify-between p-12 xl:p-16 overflow-hidden z-10">
        <!-- Garis Grid & Glow -->
        <div class="absolute inset-0 opacity-[0.05]" style="background-image: linear-gradient(to right, #E7E5E4 1px, transparent 1px), linear-gradient(to bottom, #E7E5E4 1px, transparent 1px); background-size: 80px 80px;"></div>
        <div class="absolute -top-32 -right-32 w-[600px] h-[600px] rounded-full bg-[#C89B54]/20 blur-[100px] pointer-events-none animate-glow"></div>
        <div class="absolute -bottom-40 -left-40 w-[500px] h-[500px] rounded-full bg-[#9EE2C4]/10 blur-[80px] pointer-events-none"></div>

        <!-- Top Bar -->
        <div class="relative z-10 flex items-center justify-between border-b border-white/10 pb-6 animate-card">
            <div class="flex items-center gap-4">
                <div class="w-11 h-11 rounded-xl bg-gradient-to-br from-[#C89B54] to-[#9A6F26] text-[#13201B] flex items-center justify-center font-extrabold text-lg tracking-tighter shadow-lg shadow-[#C89B54]/20 ring-1 ring-white/20">
                    E1
                </div>
                <div>
                    <span class="font-bold tracking-tight text-lg text-white block leading-none">E-ONE</span>
                    <span class="text-[11px] uppercase tracking-[0.2em] text-[#A8B5AF] mt-1.5 block font-medium">1Souvenir · Yogyakarta</span>
                </div>
            </div>
        </div>

        <!-- Center Visual -->
        <div class="relative z-10 my-auto py-12 grid grid-cols-12 gap-8 items-center">
            <div class="col-span-7 space-y-8 animate-card delay-75">
                <div class="inline-flex items-center gap-2 border border-[#C89B54]/30 bg-[#C89B54]/10 backdrop-blur-sm text-[#E5C185] text-[10px] font-mono uppercase tracking-widest px-3 py-1.5 rounded-full">
                    <span class="w-1.5 h-1.5 rounded-full bg-[#C89B54] animate-pulse"></span>
                    Internal Manufacturing Portal
                </div>

                <h2 class="text-4xl xl:text-[46px] font-semibold tracking-tight leading-[1.1] text-white">
                    Presisi desain,<br>
                    kendali produksi<br>
                    <span class="text-[#C89B54] italic font-light">dalam satu alur.</span>
                </h2>

                <p class="text-sm text-[#A8B5AF] leading-relaxed max-w-sm">
                    Sistem terpadu divisi Riset &amp; Pengembangan serta Manajemen Order 1Souvenir untuk purwarupa, kalkulasi material, hingga pengiriman massal.
                </p>

                <div class="pt-6 grid grid-cols-3 gap-6 border-t border-white/10 max-w-sm">
                    <div class="space-y-1">
                        <span class="text-[10px] font-mono text-[#8C9B94] uppercase tracking-wider block">Prototipe</span>
                        <span class="text-sm font-semibold text-white">Cepat</span>
                    </div>
                    <div class="space-y-1">
                        <span class="text-[10px] font-mono text-[#8C9B94] uppercase tracking-wider block">Material</span>
                        <span class="text-sm font-semibold text-white">Akurat</span>
                    </div>
                    <div class="space-y-1">
                        <span class="text-[10px] font-mono text-[#8C9B94] uppercase tracking-wider block">Produksi</span>
                        <span class="text-sm font-semibold text-white">Terkendali</span>
                    </div>
                </div>
            </div>

            <!-- Ornamen Blueprint -->
            <div class="col-span-5 flex justify-center relative animate-card delay-225">
                <div class="absolute inset-0 bg-[#C89B54]/10 blur-2xl rounded-full animate-glow"></div>
                <svg class="w-72 h-72 text-[#C89B54]/90 drop-shadow-[0_0_15px_rgba(200,155,84,0.3)] animate-float-slow" viewBox="0 0 240 240" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <circle class="animate-spin-slow" cx="120" cy="120" r="108" stroke="currentColor" stroke-opacity="0.15" stroke-dasharray="4 4"/>
                    <circle cx="120" cy="120" r="82" stroke="currentColor" stroke-opacity="0.1"/>
                    <line x1="120" y1="4" x2="120" y2="236" stroke="currentColor" stroke-opacity="0.1"/>
                    <line x1="4" y1="120" x2="236" y2="120" stroke="currentColor" stroke-opacity="0.1"/>
                    <polygon points="120,44 186,82 186,158 120,196 54,158 54,82" stroke="#C89B54" stroke-width="1.5" fill="#C89B54" fill-opacity="0.03"/>
                    <polyline points="54,82 120,120 186,82" stroke="#C89B54" stroke-width="2"/>
                    <line x1="120" y1="120" x2="120" y2="196" stroke="#C89B54" stroke-width="2"/>
                    <polygon points="120,76 158,98 158,142 120,164 82,142 82,98" stroke="#F3F0EA" stroke-opacity="0.4" stroke-width="1" stroke-dasharray="2 2"/>
                    <circle cx="120" cy="44" r="3" fill="#C89B54"/>
                    <circle cx="186" cy="82" r="3" fill="#C89B54"/>
                    <circle cx="54" cy="82" r="3" fill="#C89B54"/>
                    <circle cx="120" cy="120" r="4" fill="#F3F0EA"/>
                    <circle cx="120" cy="196" r="3" fill="#C89B54"/>
                </svg>
            </div>
        </div>

        <!-- Bottom Bar -->
        <div class="relative z-10 flex items-center justify-between border-t border-white/10 pt-6 text-[11px] text-[#8C9B94] font-mono tracking-wide animate-card delay-150">
            <span>PT Satu Souvenir Indonesia</span>
            <span>&copy; {{ date('Y') }}</span>
        </div>
    </div>

    <!-- KOLOM KANAN: Area Form Login -->
    <div class="flex-1 flex flex-col justify-between p-6 sm:p-12 lg:p-16 xl:p-24 bg-[#F8F6F2] relative z-10">
        <!-- Header Mobile -->
        <div class="flex lg:hidden items-center justify-between pb-6 border-b border-stone-200/80 animate-card">
            <div class="flex items-center gap-3">
                <div class="w-9 h-9 rounded-xl bg-[#13201B] text-[#C89B54] flex items-center justify-center font-bold text-sm shadow-md">
                    E1
                </div>
                <div>
                    <span class="font-bold text-base text-stone-900 block leading-none">E-ONE</span>
                    <span class="text-[11px] text-stone-500 mt-0.5 block">1Souvenir Workspace</span>
                </div>
            </div>
            <span class="text-[10px] font-mono text-stone-400 uppercase tracking-widest">R&amp;D · ORDER</span>
        </div>

        <div class="w-full max-w-[400px] mx-auto my-auto py-12 animate-card delay-150">
            <div class="mb-10">
                <span class="text-[10px] font-mono uppercase tracking-[0.2em] text-[#9A6F26] font-bold block mb-2.5">
                    Autentikasi Sistem
                </span>
                <h1 class="text-3xl font-extrabold tracking-tight text-stone-900">
                    Masuk ke E-ONE
                </h1>
                <p class="text-sm text-stone-500 mt-2">Silakan masuk menggunakan akun internal Anda.</p>
            </div>

            <form
                wire:submit="login"
                wire:key="login-form-{{ $failedAttempts }}"
                class="space-y-6 {{ $errors->any() ? 'animate-shake' : '' }}"
            >
                <!-- Email -->
                <div class="group">
                    <label for="email" class="block text-[11px] font-bold uppercase tracking-wider text-stone-600 mb-2 group-focus-within:text-[#172620] transition-colors">
                        Email
                    </label>
                    <input
                        wire:model="email"
                        id="email"
                        type="email"
                        autocomplete="email"
                        autofocus
                        placeholder="nama@1souvenir.com"
                        class="w-full h-12 px-4 rounded-xl border border-stone-300/80 bg-white/50 backdrop-blur-sm text-sm text-stone-900 placeholder:text-stone-400 shadow-sm focus:bg-white focus:border-[#172620] focus:ring-4 focus:ring-[#172620]/5 outline-none transition-all duration-300"
                    >
                    @error('email')
                        <p class="text-[11px] text-red-600 mt-1.5 font-medium flex items-center gap-1.5">
                            <span class="w-1 h-1 rounded-full bg-red-600"></span> {{ $message }}
                        </p>
                    @enderror
                </div>

                <!-- Password -->
                <div class="group" x-data="{ show: false }">
                    <div class="flex items-center justify-between mb-2">
                        <label for="password" class="block text-[11px] font-bold uppercase tracking-wider text-stone-600 group-focus-within:text-[#172620] transition-colors">
                            Kata Sandi
                        </label>
                        @if (Route::has('password.request'))
                            <a href="{{ route('password.request') }}" wire:navigate class="text-[11px] font-semibold text-[#9A6F26] hover:text-[#172620] transition-colors">
                                Lupa sandi?
                            </a>
                        @endif
                    </div>

                    <div class="relative">
                        <input
                            wire:model="password"
                            id="password"
                            :type="show ? 'text' : 'password'"
                            autocomplete="current-password"
                            placeholder="••••••••"
                            class="w-full h-12 pl-4 pr-14 rounded-xl border border-stone-300/80 bg-white/50 backdrop-blur-sm text-sm text-stone-900 placeholder:text-stone-400 shadow-sm focus:bg-white focus:border-[#172620] focus:ring-4 focus:ring-[#172620]/5 outline-none transition-all duration-300"
                        >
                        <button
                            type="button"
                            @click="show = !show"
                            tabindex="-1"
                            class="absolute inset-y-0 right-0 px-4 text-[11px] font-bold text-stone-400 hover:text-[#172620] uppercase tracking-wider transition-colors cursor-pointer"
                        >
                            <span x-text="show ? 'Tutup' : 'Lihat'"></span>
                        </button>
                    </div>

                    @error('password')
                        <p class="text-[11px] text-red-600 mt-1.5 font-medium flex items-center gap-1.5">
                            <span class="w-1 h-1 rounded-full bg-red-600"></span> {{ $message }}
                        </p>
                    @enderror
                </div>

                <!-- Remember -->
                <div class="flex items-center justify-between pt-1">
                    <label for="remember" class="inline-flex items-center gap-3 cursor-pointer select-none group">
                        <div class="relative flex items-center justify-center w-4 h-4">
                            <input
                                wire:model="remember"
                                id="remember"
                                type="checkbox"
                                class="peer appearance-none w-4 h-4 rounded border border-stone-300 bg-white checked:bg-[#172620] checked:border-[#172620] focus:ring-2 focus:ring-[#172620]/20 transition-all cursor-pointer"
                            >
                            <svg class="absolute w-3 h-3 text-white pointer-events-none opacity-0 peer-checked:opacity-100 transition-opacity" fill="none" viewBox="0 0 24 24" stroke-width="3" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5" />
                            </svg>
                        </div>
                        <span class="text-xs text-stone-600 font-medium group-hover:text-stone-900 transition-colors">Biarkan saya tetap masuk</span>
                    </label>
                </div>

                <!-- Submit -->
                <div class="pt-2">
                    <button
                        type="submit"
                        wire:loading.attr="disabled"
                        wire:target="login"
                        class="w-full h-12 bg-[#172620] hover:bg-[#21362D] active:scale-[0.98] text-white text-sm font-bold rounded-xl shadow-lg shadow-[#172620]/20 transition-all duration-200 inline-flex items-center justify-center gap-2.5 disabled:opacity-80 disabled:cursor-wait cursor-pointer group"
                    >
                        <span wire:loading.remove wire:target="login">Masuk ke Sistem</span>
                        <svg wire:loading.remove wire:target="login" class="w-4 h-4 text-[#C89B54] group-hover:translate-x-1 transition-transform shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 4.5 21 12m0 0-7.5 7.5M21 12H3" />
                        </svg>

                        <svg wire:loading wire:target="login" class="animate-spin h-4 w-4 text-[#C89B54] shrink-0" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                        </svg>
                        <span wire:loading wire:target="login">Memverifikasi...</span>
                    </button>
                </div>
            </form>
        </div>

        <!-- Footer -->
        <div class="flex items-center justify-between border-t border-stone-200/80 pt-6 text-[11px] text-stone-400 animate-card delay-225">
            <span class="font-mono">&copy; {{ date('Y') }} 1Souvenir</span>
            <span class="font-mono uppercase tracking-wider text-stone-300">Internal Use Only</span>
        </div>
    </div>
</div>