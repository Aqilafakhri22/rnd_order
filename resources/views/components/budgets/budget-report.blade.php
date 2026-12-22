<?php

use App\Models\Budget;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Laporan Keuangan R&D — E-ONE 1Souvenir')] class extends Component
{
    public bool $isWidget = false;
    public int $monthsRange = 6; // 3 | 6 | 12
    public string $rankingTab = 'karyawan'; // karyawan | work_order

    public function mount(bool $isWidget = false, int $monthsRange = 6): void
    {
        $this->isWidget = $isWidget;
        $this->monthsRange = $monthsRange;
    }

    public function setMonthsRange(int $months): void
    {
        if (in_array($months, [3, 6, 12], true)) {
            $this->monthsRange = $months;
        }
    }

    public function with(): array
    {
        $tz = 'Asia/Jakarta';
        $now = now($tz);
        $startMonth = $now->copy()->subMonths($this->monthsRange - 1)->startOfMonth();
        $endMonth = $now->copy()->endOfMonth();

        // 1. Ambil semua budget dalam rentang bulan yang dipilih
        $budgets = Budget::with(['peminta', 'workOrder', 'items'])
            ->whereBetween('created_at', [$startMonth->copy()->utc(), $endMonth->copy()->utc()])
            ->get();

        // 2. Siapkan struktur tren bulanan (N bulan terakhir)
        $monthlySeries = [];
        for ($i = $this->monthsRange - 1; $i >= 0; $i--) {
            $m = $now->copy()->subMonths($i);
            $key = $m->format('Y-m');
            $monthlySeries[$key] = [
                'key' => $key,
                'label' => $m->translatedFormat('M Y'),
                'short_label' => $m->translatedFormat('M'),
                'pagu' => 0,
                'realisasi_anggaran' => 0,
                'pembelian_langsung' => 0,
                'total_keluar' => 0,
            ];
        }

        foreach ($budgets as $budget) {
            $key = $budget->created_at->timezone($tz)->format('Y-m');
            if (! isset($monthlySeries[$key])) {
                continue;
            }

            $spent = (int) $budget->items->sum('amount');

            if ($budget->type === 'anggaran') {
                $monthlySeries[$key]['pagu'] += (int) $budget->limit_amount;
                $monthlySeries[$key]['realisasi_anggaran'] += $spent;
            } else {
                $monthlySeries[$key]['pembelian_langsung'] += $spent;
            }

            $monthlySeries[$key]['total_keluar'] += $spent;
        }

        $monthlyList = array_values($monthlySeries);
        $maxChartValue = max(
            1,
            collect($monthlyList)->max(fn ($m) => max($m['pagu'], $m['total_keluar']))
        );

        // 3. Ringkasan Pagu vs Realisasi (periode terpilih)
        $totalPagu = (int) $budgets->where('type', 'anggaran')->sum('limit_amount');
        $totalRealisasiAnggaran = (int) $budgets->where('type', 'anggaran')->sum(fn ($b) => $b->items->sum('amount'));
        $totalPembelianLangsung = (int) $budgets->where('type', 'pembelian_langsung')->sum(fn ($b) => $b->items->sum('amount'));
        $totalSemuaPengeluaran = $totalRealisasiAnggaran + $totalPembelianLangsung;
        $selisihPagu = $totalPagu - $totalRealisasiAnggaran;
        $serapanPersen = $totalPagu > 0 ? round(($totalRealisasiAnggaran / $totalPagu) * 100, 1) : 0;

        $overBudgetCount = $budgets
            ->where('type', 'anggaran')
            ->filter(fn ($b) => (int) $b->limit_amount < (int) $b->items->sum('amount'))
            ->count();

        // 4. Top Pengeluaran per Karyawan (Peminta)
        $topKaryawan = $budgets
            ->filter(fn ($b) => $b->peminta !== null)
            ->groupBy('peminta_id')
            ->map(function ($group) {
                $peminta = $group->first()->peminta;
                $anggaranSpent = (int) $group->where('type', 'anggaran')->sum(fn ($b) => $b->items->sum('amount'));
                $directSpent = (int) $group->where('type', 'pembelian_langsung')->sum(fn ($b) => $b->items->sum('amount'));

                return [
                    'id' => $peminta->id,
                    'inisial' => $peminta->inisial,
                    'name' => $peminta->name,
                    'anggaran' => $anggaranSpent,
                    'langsung' => $directSpent,
                    'total' => $anggaranSpent + $directSpent,
                    'trx_count' => $group->count(),
                ];
            })
            ->sortByDesc('total')
            ->take($this->isWidget ? 5 : 8)
            ->values();

        $maxKaryawanTotal = max(1, (int) ($topKaryawan->first()['total'] ?? 1));

        // 5. Top Pengeluaran per Work Order (Tugas R&D)
        $topWorkOrders = $budgets
            ->filter(fn ($b) => $b->workOrder !== null)
            ->groupBy('work_order_id')
            ->map(function ($group) {
                $wo = $group->first()->workOrder;
                $pagu = (int) $group->where('type', 'anggaran')->sum('limit_amount');
                $anggaranSpent = (int) $group->where('type', 'anggaran')->sum(fn ($b) => $b->items->sum('amount'));
                $directSpent = (int) $group->where('type', 'pembelian_langsung')->sum(fn ($b) => $b->items->sum('amount'));

                return [
                    'id' => $wo->id,
                    'code' => $wo->ticket_code,
                    'name' => $wo->product_name,
                    'pagu' => $pagu,
                    'anggaran' => $anggaranSpent,
                    'langsung' => $directSpent,
                    'total' => $anggaranSpent + $directSpent,
                    'trx_count' => $group->count(),
                ];
            })
            ->sortByDesc('total')
            ->take($this->isWidget ? 5 : 8)
            ->values();

        $maxWoTotal = max(1, (int) ($topWorkOrders->first()['total'] ?? 1));

        return [
            'monthlyList' => $monthlyList,
            'maxChartValue' => $maxChartValue,
            'totalPagu' => $totalPagu,
            'totalRealisasiAnggaran' => $totalRealisasiAnggaran,
            'totalPembelianLangsung' => $totalPembelianLangsung,
            'totalSemuaPengeluaran' => $totalSemuaPengeluaran,
            'selisihPagu' => $selisihPagu,
            'serapanPersen' => $serapanPersen,
            'overBudgetCount' => $overBudgetCount,
            'topKaryawan' => $topKaryawan,
            'maxKaryawanTotal' => $maxKaryawanTotal,
            'topWorkOrders' => $topWorkOrders,
            'maxWoTotal' => $maxWoTotal,
        ];
    }
};
?>

<div class="{{ $isWidget ? '' : 'p-4 sm:p-6 max-w-7xl mx-auto space-y-5' }}">
    @if (! $isWidget)
        <!-- Hero Banner Halaman Penuh -->
        <div class="relative rounded-2xl bg-gradient-to-br from-[#13201B] via-[#1B2E26] to-[#233B31] text-white px-5 sm:px-6 py-5 overflow-hidden shadow-md border border-[#C89B54]/20">
            <div class="absolute -top-16 -right-12 w-72 h-72 rounded-full bg-[#C89B54]/30 blur-3xl pointer-events-none"></div>
            <div class="relative z-10 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div>
                    <span class="inline-flex items-center gap-2 px-2.5 py-0.5 rounded-full bg-white/10 border border-white/10 text-[10px] font-mono uppercase tracking-widest text-[#E5C185] font-semibold">
                        <span class="w-1.5 h-1.5 rounded-full bg-[#C89B54]"></span>
                        Analitik Keuangan R&amp;D
                    </span>
                    <h1 class="text-lg sm:text-xl font-extrabold tracking-tight text-white mt-1">Laporan &amp; Tren Pengeluaran R&amp;D</h1>
                </div>

                <!-- Pilihan Rentang Bulan -->
                <div class="inline-flex p-1 rounded-xl bg-white/10 border border-white/15 self-start sm:self-auto">
                    @foreach ([3 => '3 Bulan', 6 => '6 Bulan', 12 => '12 Bulan'] as $val => $label)
                        <button
                            type="button"
                            wire:click="setMonthsRange({{ $val }})"
                            class="px-3 py-1.5 rounded-lg text-xs font-bold transition cursor-pointer {{ $monthsRange === $val ? 'bg-[#9EE2C4] text-[#11241C] shadow-xs' : 'text-white/80 hover:text-white' }}"
                        >
                            {{ $label }}
                        </button>
                    @endforeach
                </div>
            </div>
        </div>
    @endif

    <!-- Card Utama Laporan (Bisa Tampil Sebagai Widget Dashboard maupun Section Halaman) -->
    <div class="bg-white border border-stone-200/90 rounded-2xl shadow-2xs overflow-hidden space-y-5 p-4 sm:p-6">
        <!-- Header Widget -->
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-stone-100 pb-4">
            <div class="flex items-center gap-3">
                <div class="w-9 h-9 rounded-xl bg-[#172620] text-[#E5C185] flex items-center justify-center shrink-0">
                    <svg class="w-4.5 h-4.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 0 1 3 19.875v-6.75ZM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V8.625ZM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V4.125Z" />
                    </svg>
                </div>
                <div>
                    <h2 class="text-sm sm:text-base font-extrabold text-stone-900">Ringkasan Keuangan R&amp;D ({{ $monthsRange }} Bulan Terakhir)</h2>
                    <p class="text-[11px] text-stone-500">Tren pengeluaran bulanan, perbandingan pagu vs realisasi, dan distribusi biaya</p>
                </div>
            </div>

            @if ($isWidget)
                <div class="flex items-center gap-2 self-start sm:self-auto">
                    <div class="inline-flex p-0.5 rounded-xl bg-stone-100 border border-stone-200">
                        @foreach ([3 => '3B', 6 => '6B', 12 => '12B'] as $val => $label)
                            <button
                                type="button"
                                wire:click="setMonthsRange({{ $val }})"
                                class="px-2.5 py-1 rounded-lg text-[11px] font-bold transition cursor-pointer {{ $monthsRange === $val ? 'bg-white text-[#172620] shadow-2xs' : 'text-stone-500 hover:text-stone-900' }}"
                            >
                                {{ $label }}
                            </button>
                        @endforeach
                    </div>

                    @if (Route::has('budgets.index'))
                        <a href="{{ route('budgets.index') }}" wire:navigate class="h-8 px-3 rounded-xl bg-[#172620] hover:bg-[#22362E] text-white text-[11px] font-bold inline-flex items-center gap-1 transition">
                            <span>Kelola Dana</span>
                            <span class="text-[#E5C185]">&rarr;</span>
                        </a>
                    @endif
                </div>
            @endif
        </div>

        <!-- Baris 1: Perbandingan Pagu vs Realisasi & Komposisi -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-4">
            <!-- Kiri (7 kolom): Grafik Batang Tren Pengeluaran Bulanan -->
            <div
                x-data="{ hoveredIdx: null }"
                class="lg:col-span-7 p-4 rounded-2xl bg-stone-50/80 border border-stone-200/80 flex flex-col justify-between space-y-4"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <span class="text-xs font-extrabold text-stone-900 block">Tren Pengeluaran Bulanan</span>
                        <span class="text-[11px] text-stone-500">Perbandingan Batas Pagu vs Realisasi + Pembelian Langsung</span>
                    </div>

                    <!-- Legenda -->
                    <div class="flex flex-wrap items-center gap-3 text-[10px] font-semibold text-stone-600">
                        <span class="inline-flex items-center gap-1.5">
                            <span class="w-2.5 h-2.5 rounded-xs bg-stone-300 border border-stone-400/50"></span>
                            Pagu
                        </span>
                        <span class="inline-flex items-center gap-1.5">
                            <span class="w-2.5 h-2.5 rounded-xs bg-[#172620]"></span>
                            Realisasi Anggaran
                        </span>
                        <span class="inline-flex items-center gap-1.5">
                            <span class="w-2.5 h-2.5 rounded-xs bg-[#C89B54]"></span>
                            Pembelian Langsung
                        </span>
                    </div>
                </div>

                <!-- Area Bar Chart -->
                <div class="relative pt-6 pb-1">
                    <div class="grid gap-2 sm:gap-3 items-end h-48 border-b border-stone-200 px-1" style="grid-template-columns: repeat({{ count($monthlyList) }}, minmax(0, 1fr));">
                        @foreach ($monthlyList as $idx => $m)
                            @php
                                $paguHeight = round(($m['pagu'] / $maxChartValue) * 100, 1);
                                $anggaranHeight = round(($m['realisasi_anggaran'] / $maxChartValue) * 100, 1);
                                $directHeight = round(($m['pembelian_langsung'] / $maxChartValue) * 100, 1);
                            @endphp
                            <div
                                @mouseenter="hoveredIdx = {{ $idx }}"
                                @mouseleave="hoveredIdx = null"
                                class="relative h-full flex flex-col justify-end items-center group cursor-pointer"
                            >
                                <!-- Tooltip Hover -->
                                <div
                                    x-show="hoveredIdx === {{ $idx }}"
                                    x-transition.opacity.duration.120ms
                                    style="display: none;"
                                    class="absolute -top-2 -translate-y-full z-30 w-44 p-2.5 rounded-xl bg-[#13201B] text-white text-[10px] shadow-xl border border-white/10 pointer-events-none space-y-1"
                                >
                                    <p class="font-bold text-[#E5C185] border-b border-white/10 pb-1">{{ $m['label'] }}</p>
                                    <div class="flex justify-between">
                                        <span class="text-stone-300">Pagu:</span>
                                        <span class="font-mono font-bold">Rp {{ number_format($m['pagu'], 0, ',', '.') }}</span>
                                    </div>
                                    <div class="flex justify-between">
                                        <span class="text-stone-300">Anggaran:</span>
                                        <span class="font-mono font-bold text-[#9EE2C4]">Rp {{ number_format($m['realisasi_anggaran'], 0, ',', '.') }}</span>
                                    </div>
                                    <div class="flex justify-between">
                                        <span class="text-stone-300">Langsung:</span>
                                        <span class="font-mono font-bold text-[#E5C185]">Rp {{ number_format($m['pembelian_langsung'], 0, ',', '.') }}</span>
                                    </div>
                                    <div class="flex justify-between border-t border-white/10 pt-1 font-extrabold">
                                        <span>Total Keluar:</span>
                                        <span class="font-mono">Rp {{ number_format($m['total_keluar'], 0, ',', '.') }}</span>
                                    </div>
                                </div>

                                <!-- Sepasang Batang: Pagu vs Stacked Pengeluaran -->
                                <div class="w-full max-w-[38px] h-full flex items-end justify-center gap-1">
                                    <!-- Batang Pagu -->
                                    <div
                                        class="w-1/2 rounded-t-md bg-stone-300/90 group-hover:bg-stone-400 transition-all duration-500"
                                        style="height: {{ max($m['pagu'] > 0 ? 4 : 0, $paguHeight) }}%;"
                                    ></div>

                                    <!-- Batang Stacked Pengeluaran (Anggaran + Pembelian Langsung) -->
                                    <div class="w-1/2 h-full flex flex-col justify-end">
                                        @if ($m['pembelian_langsung'] > 0)
                                            <div
                                                class="w-full bg-[#C89B54] group-hover:brightness-110 transition-all duration-500 {{ $m['realisasi_anggaran'] <= 0 ? 'rounded-t-md' : 'rounded-t-md' }}"
                                                style="height: {{ max(4, $directHeight) }}%;"
                                            ></div>
                                        @endif
                                        @if ($m['realisasi_anggaran'] > 0)
                                            <div
                                                class="w-full bg-[#172620] group-hover:bg-[#243B32] transition-all duration-500 {{ $m['pembelian_langsung'] <= 0 ? 'rounded-t-md' : '' }}"
                                                style="height: {{ max(4, $anggaranHeight) }}%;"
                                            ></div>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>

                    <!-- Label Bulan di Sumbu X -->
                    <div class="grid gap-2 sm:gap-3 pt-2 px-1" style="grid-template-columns: repeat({{ count($monthlyList) }}, minmax(0, 1fr));">
                        @foreach ($monthlyList as $m)
                            <div class="text-center">
                                <span class="font-mono text-[10px] font-bold text-stone-600 block truncate">
                                    {{ $monthsRange === 12 ? $m['short_label'] : $m['label'] }}
                                </span>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>

            <!-- Kanan (5 kolom): Perbandingan Pagu vs Realisasi & Komposisi -->
            <div class="lg:col-span-5 flex flex-col justify-between gap-3.5">
                <!-- Kartu Pagu vs Realisasi Anggaran -->
                <div class="p-4 rounded-2xl bg-stone-50/80 border border-stone-200/80 space-y-3">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-extrabold text-stone-900">Pagu vs Realisasi Anggaran</span>
                        <span class="px-2 py-0.5 rounded-md font-mono text-[11px] font-extrabold {{ $selisihPagu < 0 ? 'bg-red-100 text-red-700' : 'bg-emerald-100 text-emerald-800' }}">
                            Serapan {{ $serapanPersen }}%
                        </span>
                    </div>

                    <div class="w-full h-2.5 rounded-full bg-stone-200 overflow-hidden">
                        <div
                            class="h-full rounded-full transition-all duration-700 {{ $selisihPagu < 0 ? 'bg-red-600' : 'bg-[#172620]' }}"
                            style="width: {{ min(100, $serapanPersen) }}%"
                        ></div>
                    </div>

                    <div class="grid grid-cols-2 gap-2.5 text-xs pt-0.5">
                        <div class="p-2.5 rounded-xl bg-white border border-stone-200/80">
                            <span class="text-[10px] text-stone-500 block">Total Batas Pagu</span>
                            <span class="font-mono font-extrabold text-stone-900 mt-0.5 block truncate">Rp {{ number_format($totalPagu, 0, ',', '.') }}</span>
                        </div>
                        <div class="p-2.5 rounded-xl bg-white border border-stone-200/80">
                            <span class="text-[10px] text-stone-500 block">Realisasi Terpakai</span>
                            <span class="font-mono font-extrabold text-amber-700 mt-0.5 block truncate">Rp {{ number_format($totalRealisasiAnggaran, 0, ',', '.') }}</span>
                        </div>
                    </div>

                    <div class="flex items-center justify-between text-[11px] pt-1 border-t border-stone-200/70">
                        <span class="text-stone-500">{{ $selisihPagu < 0 ? 'Defisit Anggaran:' : 'Sisa Pagu Tersedia:' }}</span>
                        <span class="font-mono font-extrabold {{ $selisihPagu < 0 ? 'text-red-600' : 'text-emerald-700' }}">
                            {{ $selisihPagu < 0 ? '-' : '' }}Rp {{ number_format(abs($selisihPagu), 0, ',', '.') }}
                        </span>
                    </div>
                </div>

                <!-- Kartu Total Keluar & Komposisi Jenis -->
                <div class="p-4 rounded-2xl bg-[#172620] text-white space-y-3 relative overflow-hidden">
                    <div class="absolute -right-8 -bottom-8 w-28 h-28 rounded-full bg-[#C89B54]/20 blur-2xl pointer-events-none"></div>
                    <div class="relative z-10 flex items-start justify-between gap-2">
                        <div>
                            <span class="text-[11px] text-[#A8B5AF] block">Total Seluruh Pengeluaran R&amp;D</span>
                            <p class="font-mono text-lg sm:text-xl font-extrabold text-[#9EE2C4] mt-0.5">
                                Rp {{ number_format($totalSemuaPengeluaran, 0, ',', '.') }}
                            </p>
                        </div>
                        @if ($overBudgetCount > 0)
                            <span class="px-2 py-0.5 rounded-md bg-red-500/20 border border-red-400/30 text-red-200 text-[10px] font-bold shrink-0">
                                {{ $overBudgetCount }} Over-Budget
                            </span>
                        @endif
                    </div>

                    @php
                        $anggaranShare = $totalSemuaPengeluaran > 0 ? round(($totalRealisasiAnggaran / $totalSemuaPengeluaran) * 100) : 0;
                        $directShare = $totalSemuaPengeluaran > 0 ? (100 - $anggaranShare) : 0;
                    @endphp

                    <div class="relative z-10 space-y-1.5">
                        <div class="w-full h-2 rounded-full bg-white/10 overflow-hidden flex">
                            <div class="h-full bg-[#9EE2C4]" style="width: {{ $anggaranShare }}%"></div>
                            <div class="h-full bg-[#C89B54]" style="width: {{ $directShare }}%"></div>
                        </div>
                        <div class="flex items-center justify-between text-[11px]">
                            <span class="text-stone-300">Anggaran: <strong class="text-white">{{ $anggaranShare }}%</strong></span>
                            <span class="text-stone-300">Pembelian Langsung: <strong class="text-[#E5C185]">{{ $directShare }}%</strong></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Baris 2: Top Pengeluaran per Karyawan & per Work Order -->
        <div class="pt-2 border-t border-stone-100 space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <span class="text-xs font-extrabold text-stone-900">Peringkat Pengeluaran Tertinggi</span>

                <div class="inline-flex p-0.5 rounded-xl bg-stone-100 border border-stone-200">
                    <button
                        type="button"
                        wire:click="$set('rankingTab', 'karyawan')"
                        class="px-3 py-1 rounded-lg text-xs font-bold transition cursor-pointer {{ $rankingTab === 'karyawan' ? 'bg-white text-[#172620] shadow-2xs' : 'text-stone-600 hover:text-stone-900' }}"
                    >
                        Per Karyawan
                    </button>
                    <button
                        type="button"
                        wire:click="$set('rankingTab', 'work_order')"
                        class="px-3 py-1 rounded-lg text-xs font-bold transition cursor-pointer {{ $rankingTab === 'work_order' ? 'bg-white text-[#172620] shadow-2xs' : 'text-stone-600 hover:text-stone-900' }}"
                    >
                        Per Work Order
                    </button>
                </div>
            </div>

            @if ($rankingTab === 'karyawan')
                <div class="space-y-2.5">
                    @forelse ($topKaryawan as $idx => $row)
                        @php
                            $barWidth = round(($row['total'] / $maxKaryawanTotal) * 100, 1);
                        @endphp
                        <div class="p-3 rounded-xl bg-stone-50/70 border border-stone-200/70 space-y-1.5">
                            <div class="flex items-center justify-between gap-2 text-xs">
                                <div class="flex items-center gap-2 min-w-0">
                                    <span class="w-5 h-5 rounded-md {{ $idx === 0 ? 'bg-[#C89B54] text-white' : 'bg-stone-200 text-stone-700' }} font-mono text-[10px] font-extrabold flex items-center justify-center shrink-0">
                                        {{ $idx + 1 }}
                                    </span>
                                    <span class="px-1.5 py-0.5 rounded bg-white border border-stone-200 font-mono text-[10px] font-bold text-stone-700 shrink-0">
                                        {{ $row['inisial'] }}
                                    </span>
                                    <span class="font-bold text-stone-900 truncate">{{ $row['name'] }}</span>
                                    <span class="text-[10px] text-stone-400 shrink-0">({{ $row['trx_count'] }} catatan)</span>
                                </div>
                                <span class="font-mono font-extrabold text-stone-900 shrink-0">
                                    Rp {{ number_format($row['total'], 0, ',', '.') }}
                                </span>
                            </div>

                            <div class="w-full h-1.5 rounded-full bg-stone-200/80 overflow-hidden">
                                <div class="h-full rounded-full bg-[#172620]" style="width: {{ max(3, $barWidth) }}%"></div>
                            </div>

                            <div class="flex items-center gap-4 text-[10px] text-stone-500 font-mono">
                                <span>Anggaran: Rp {{ number_format($row['anggaran'], 0, ',', '.') }}</span>
                                <span>Langsung: Rp {{ number_format($row['langsung'], 0, ',', '.') }}</span>
                            </div>
                        </div>
                    @empty
                        <p class="text-xs text-stone-400 text-center py-6">Belum ada data pengeluaran karyawan pada periode ini.</p>
                    @endforelse
                </div>
            @else
                <div class="space-y-2.5">
                    @forelse ($topWorkOrders as $idx => $row)
                        @php
                            $barWidth = round(($row['total'] / $maxWoTotal) * 100, 1);
                        @endphp
                        <div class="p-3 rounded-xl bg-stone-50/70 border border-stone-200/70 space-y-1.5">
                            <div class="flex items-center justify-between gap-2 text-xs">
                                <div class="flex items-center gap-2 min-w-0">
                                    <span class="w-5 h-5 rounded-md {{ $idx === 0 ? 'bg-[#C89B54] text-white' : 'bg-stone-200 text-stone-700' }} font-mono text-[10px] font-extrabold flex items-center justify-center shrink-0">
                                        {{ $idx + 1 }}
                                    </span>
                                    <a href="{{ route('work-orders.show', $row['id']) }}" wire:navigate class="flex items-center gap-1.5 min-w-0 hover:underline">
                                        <span class="font-mono text-[10px] font-bold text-[#9A6F26] shrink-0">{{ $row['code'] }}</span>
                                        <span class="font-bold text-stone-900 truncate">{{ $row['name'] }}</span>
                                    </a>
                                </div>
                                <span class="font-mono font-extrabold text-stone-900 shrink-0">
                                    Rp {{ number_format($row['total'], 0, ',', '.') }}
                                </span>
                            </div>

                            <div class="w-full h-1.5 rounded-full bg-stone-200/80 overflow-hidden">
                                <div class="h-full rounded-full bg-[#9A6F26]" style="width: {{ max(3, $barWidth) }}%"></div>
                            </div>

                            <div class="flex flex-wrap items-center gap-4 text-[10px] text-stone-500 font-mono">
                                @if ($row['pagu'] > 0)
                                    <span>Pagu: Rp {{ number_format($row['pagu'], 0, ',', '.') }}</span>
                                @endif
                                <span>Anggaran: Rp {{ number_format($row['anggaran'], 0, ',', '.') }}</span>
                                <span>Langsung: Rp {{ number_format($row['langsung'], 0, ',', '.') }}</span>
                            </div>
                        </div>
                    @empty
                        <p class="text-xs text-stone-400 text-center py-6">Belum ada pengeluaran yang ditautkan ke Work Order pada periode ini.</p>
                    @endforelse
                </div>
            @endif
        </div>
    </div>
</div>