<?php

use App\Models\Budget;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Laporan Keuangan R&D — E-ONE 1Souvenir')] class extends Component
{
    public bool $isWidget = false;
    public int $monthsRange = 6; // 3 | 6 | 12

    public function mount(bool $isWidget = false, int $monthsRange = 6): void
    {
        $this->isWidget = $isWidget;
        $this->monthsRange = in_array($monthsRange, [3, 6, 12], true) ? $monthsRange : 6;
    }

    protected function buildDatasetForMonths(int $months): array
    {
        $tz = 'Asia/Jakarta';
        $now = now($tz);
        $startMonth = $now->copy()->subMonths($months - 1)->startOfMonth();
        $endMonth = $now->copy()->endOfMonth();

        $budgets = Budget::with(['peminta', 'workOrder', 'items'])
            ->whereBetween('created_at', [$startMonth->copy()->utc(), $endMonth->copy()->utc()])
            ->get();

        $monthlySeries = [];
        for ($i = $months - 1; $i >= 0; $i--) {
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

        foreach ($monthlyList as &$m) {
            $m['pagu_pct'] = $m['pagu'] > 0 ? max(4, round(($m['pagu'] / $maxChartValue) * 100, 1)) : 0;
            $m['anggaran_pct'] = $m['realisasi_anggaran'] > 0 ? max(4, round(($m['realisasi_anggaran'] / $maxChartValue) * 100, 1)) : 0;
            $m['direct_pct'] = $m['pembelian_langsung'] > 0 ? max(4, round(($m['pembelian_langsung'] / $maxChartValue) * 100, 1)) : 0;
        }
        unset($m);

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

        $anggaranShare = $totalSemuaPengeluaran > 0 ? (int) round(($totalRealisasiAnggaran / $totalSemuaPengeluaran) * 100) : 0;
        $directShare = $totalSemuaPengeluaran > 0 ? (100 - $anggaranShare) : 0;

        $limitRows = $this->isWidget ? 5 : 8;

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
            ->take($limitRows)
            ->values()
            ->all();

        $maxKaryawanTotal = max(1, (int) ($topKaryawan[0]['total'] ?? 1));
        foreach ($topKaryawan as &$row) {
            $row['bar_pct'] = max(3, round(($row['total'] / $maxKaryawanTotal) * 100, 1));
        }
        unset($row);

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
                    'url' => route('work-orders.show', $wo),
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
            ->take($limitRows)
            ->values()
            ->all();

        $maxWoTotal = max(1, (int) ($topWorkOrders[0]['total'] ?? 1));
        foreach ($topWorkOrders as &$row) {
            $row['bar_pct'] = max(3, round(($row['total'] / $maxWoTotal) * 100, 1));
        }
        unset($row);

        return [
            'monthlyList' => $monthlyList,
            'totalPagu' => $totalPagu,
            'totalRealisasiAnggaran' => $totalRealisasiAnggaran,
            'totalPembelianLangsung' => $totalPembelianLangsung,
            'totalSemuaPengeluaran' => $totalSemuaPengeluaran,
            'selisihPagu' => $selisihPagu,
            'serapanPersen' => $serapanPersen,
            'overBudgetCount' => $overBudgetCount,
            'anggaranShare' => $anggaranShare,
            'directShare' => $directShare,
            'topKaryawan' => $topKaryawan,
            'topWorkOrders' => $topWorkOrders,
        ];
    }

    public function with(): array
    {
        return [
            'datasets' => [
                3 => $this->buildDatasetForMonths(3),
                6 => $this->buildDatasetForMonths(6),
                12 => $this->buildDatasetForMonths(12),
            ],
        ];
    }
};
?>

<div
    x-data="{
        range: {{ (int) $monthsRange }},
        rankingTab: 'karyawan',
        hoveredIdx: null,
        lastHoveredIdx: 0,
        datasets: @js($datasets),
        animPagu: 0,
        animRealisasi: 0,
        animTotalOut: 0,
        get current() {
            return this.datasets[this.range] || this.datasets[6];
        },
        get activeMonth() {
            const list = this.current.monthlyList;
            const idx = this.hoveredIdx !== null ? this.hoveredIdx : this.lastHoveredIdx;
            return list[idx] || list[0] || { label: '', pagu: 0, realisasi_anggaran: 0, pembelian_langsung: 0, total_keluar: 0 };
        },
        get tooltipLeftPct() {
            const count = this.current.monthlyList.length || 1;
            const idx = this.hoveredIdx !== null ? this.hoveredIdx : this.lastHoveredIdx;
            const raw = ((idx + 0.5) / count) * 100;
            return Math.min(76, Math.max(24, raw));
        },
        init() {
            this.animPagu = this.current.totalPagu;
            this.animRealisasi = this.current.totalRealisasiAnggaran;
            this.animTotalOut = this.current.totalSemuaPengeluaran;
            this.scrollChartToLatest();
        },
        switchRange(newRange) {
            if (this.range === newRange) return;
            this.hoveredIdx = null;
            this.lastHoveredIdx = 0;
            this.range = newRange;
            this.tweenNumber('animPagu', this.current.totalPagu, 480);
            this.tweenNumber('animRealisasi', this.current.totalRealisasiAnggaran, 480);
            this.tweenNumber('animTotalOut', this.current.totalSemuaPengeluaran, 520);
            this.$nextTick(() => this.scrollChartToLatest());
        },
        scrollChartToLatest() {
            const el = this.$refs.chartScrollBox;
            if (!el) return;
            requestAnimationFrame(() => {
                el.scrollTo({ left: el.scrollWidth, behavior: 'smooth' });
            });
        },
        selectBar(idx) {
            this.hoveredIdx = idx;
            this.lastHoveredIdx = idx;
        },
        toggleBarTap(idx) {
            if (this.hoveredIdx === idx) {
                this.hoveredIdx = null;
            } else {
                this.selectBar(idx);
            }
        },
        tweenNumber(prop, target, duration) {
            const startVal = Number(this[prop]) || 0;
            const diff = target - startVal;
            const startTime = performance.now();
            const step = (now) => {
                const progress = Math.min((now - startTime) / duration, 1);
                const eased = 1 - Math.pow(1 - progress, 3);
                this[prop] = Math.round(startVal + diff * eased);
                if (progress < 1) requestAnimationFrame(step);
            };
            requestAnimationFrame(step);
        },
        rp(val) {
            return 'Rp ' + Math.round(Number(val) || 0).toLocaleString('id-ID');
        }
    }"
    class="{{ $isWidget ? '' : 'p-3.5 sm:p-6 max-w-7xl mx-auto space-y-4 sm:space-y-5' }}"
>
    <style>
        @keyframes rndBarRise {
            0% {
                transform: scaleY(0);
                opacity: 0.25;
            }
            75% {
                transform: scaleY(1.025);
                opacity: 1;
            }
            100% {
                transform: scaleY(1);
                opacity: 1;
            }
        }
        @keyframes rndRowSlideIn {
            0% {
                opacity: 0;
                transform: translateY(10px);
            }
            100% {
                opacity: 1;
                transform: translateY(0);
            }
        }
        .rnd-bar-rise {
            transform-origin: bottom center;
            animation: rndBarRise 0.56s cubic-bezier(0.22, 1, 0.36, 1) both;
        }
        .rnd-row-in {
            animation: rndRowSlideIn 0.42s cubic-bezier(0.22, 1, 0.36, 1) both;
        }
        .rnd-no-scrollbar::-webkit-scrollbar {
            display: none;
        }
        .rnd-no-scrollbar {
            -ms-overflow-style: none;
            scrollbar-width: none;
        }
    </style>

    @if (! $isWidget)
        <!-- Hero Banner Halaman Penuh -->
        <div class="relative rounded-2xl bg-gradient-to-br from-[#13201B] via-[#1B2E26] to-[#233B31] text-white px-4 sm:px-6 py-4 sm:py-5 overflow-hidden shadow-md border border-[#C89B54]/20">
            <div class="absolute -top-16 -right-12 w-72 h-72 rounded-full bg-[#C89B54]/30 blur-3xl pointer-events-none"></div>
            <div class="relative z-10 flex flex-col sm:flex-row sm:items-center justify-between gap-3.5 sm:gap-4">
                <div>
                    <span class="inline-flex items-center gap-2 px-2.5 py-0.5 rounded-full bg-white/10 border border-white/10 text-[10px] font-mono uppercase tracking-widest text-[#E5C185] font-semibold">
                        <span class="w-1.5 h-1.5 rounded-full bg-[#C89B54]"></span>
                        Analitik Keuangan R&amp;D
                    </span>
                    <h1 class="text-base sm:text-xl font-extrabold tracking-tight text-white mt-1">Laporan &amp; Tren Pengeluaran R&amp;D</h1>
                </div>

                <!-- Segmented Pill 3 / 6 / 12 Bulan (Full width di HP, rapi di desktop) -->
                <div class="relative grid grid-cols-3 p-1 rounded-xl bg-white/10 border border-white/15 w-full sm:w-[245px]">
                    <div
                        class="absolute top-1 bottom-1 left-1 rounded-lg bg-[#9EE2C4] shadow-xs pointer-events-none"
                        :style="`width: calc(33.333% - 0.25rem); transition: transform 380ms cubic-bezier(0.34, 1.45, 0.64, 1); transform: translateX(${range === 3 ? '0%' : range === 6 ? '100%' : '200%'});`"
                    ></div>
                    @foreach ([3 => '3 Bulan', 6 => '6 Bulan', 12 => '12 Bulan'] as $val => $label)
                        <button
                            type="button"
                            @click="switchRange({{ $val }})"
                            class="relative z-10 py-1.5 px-2 rounded-lg text-xs font-bold transition-colors duration-200 cursor-pointer text-center"
                            :class="range === {{ $val }} ? 'text-[#11241C]' : 'text-white/80 hover:text-white'"
                        >
                            {{ $label }}
                        </button>
                    @endforeach
                </div>
            </div>
        </div>
    @endif

    <!-- Card Utama Laporan -->
    <div class="bg-white border border-stone-200/90 rounded-2xl shadow-2xs overflow-hidden space-y-4 sm:space-y-5 p-3.5 sm:p-6">
        <!-- Header Widget -->
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-stone-100 pb-3.5 sm:pb-4">
            <div class="flex items-start sm:items-center gap-2.5 sm:gap-3 min-w-0">
                <div class="w-8 h-8 sm:w-9 sm:h-9 rounded-xl bg-[#172620] text-[#E5C185] flex items-center justify-center shrink-0 mt-0.5 sm:mt-0">
                    <svg class="w-4 h-4 sm:w-4.5 sm:h-4.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 0 1 3 19.875v-6.75ZM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V8.625ZM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V4.125Z" />
                    </svg>
                </div>
                <div class="min-w-0">
                    <h2 class="text-sm sm:text-base font-extrabold text-stone-900 leading-snug">
                        Ringkasan Keuangan R&amp;D (<span x-text="range"></span> Bulan Terakhir)
                    </h2>
                    <p class="text-[11px] text-stone-500 leading-relaxed">Tren pengeluaran bulanan, perbandingan pagu vs realisasi, dan distribusi biaya</p>
                </div>
            </div>

            @if ($isWidget)
                <div class="flex items-center justify-between sm:justify-end gap-2 w-full sm:w-auto pt-0.5 sm:pt-0">
                    <!-- Segmented Pill 3B / 6B / 12B -->
                    <div style="width: 128px;" class="relative grid grid-cols-3 p-0.5 rounded-xl bg-stone-100 border border-stone-200 shrink-0">
                        <div
                            class="absolute top-0.5 bottom-0.5 left-0.5 rounded-lg bg-white border border-stone-200/80 shadow-2xs pointer-events-none"
                            :style="`width: calc(33.333% - 0.16rem); transition: transform 380ms cubic-bezier(0.34, 1.45, 0.64, 1); transform: translateX(${range === 3 ? '0%' : range === 6 ? '100%' : '200%'});`"
                        ></div>
                        @foreach ([3 => '3B', 6 => '6B', 12 => '12B'] as $val => $label)
                            <button
                                type="button"
                                @click="switchRange({{ $val }})"
                                class="relative z-10 py-1.5 sm:py-1 rounded-lg text-[11px] font-bold transition-colors duration-200 cursor-pointer text-center"
                                :class="range === {{ $val }} ? 'text-[#172620]' : 'text-stone-500 hover:text-stone-900'"
                            >
                                {{ $label }}
                            </button>
                        @endforeach
                    </div>

                    @if (Route::has('budgets.index'))
                        <a href="{{ route('budgets.index') }}" wire:navigate class="h-8.5 sm:h-8 px-3 rounded-xl bg-[#172620] hover:bg-[#22362E] text-white text-[11px] font-bold inline-flex items-center justify-center gap-1 transition active:scale-95 shrink-0">
                            <span>Kelola Dana</span>
                            <span class="text-[#E5C185]">&rarr;</span>
                        </a>
                    @endif
                </div>
            @endif
        </div>

        <!-- Baris 1: Grafik Tren Bulanan & Pagu vs Realisasi -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-3.5 sm:gap-4">
            <!-- Kiri (7 kolom): Grafik Batang Tren Pengeluaran Bulanan -->
            <div class="lg:col-span-7 p-3.5 sm:p-4 rounded-2xl bg-stone-50/80 border border-stone-200/80 flex flex-col justify-between space-y-3 sm:space-y-4">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div>
                        <span class="text-xs font-extrabold text-stone-900 block">Tren Pengeluaran Bulanan</span>
                        <span class="text-[11px] text-stone-500">
                            <span class="sm:hidden">Ketuk batang bulan untuk rincian nominal</span>
                            <span class="hidden sm:inline">Perbandingan Batas Pagu vs Realisasi + Pembelian Langsung</span>
                        </span>
                    </div>

                    <!-- Legenda -->
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[10px] font-semibold text-stone-600">
                        <span class="inline-flex items-center gap-1.5">
                            <span class="w-2.5 h-2.5 rounded-xs bg-stone-300 border border-stone-400/50"></span>
                            Pagu
                        </span>
                        <span class="inline-flex items-center gap-1.5">
                            <span class="w-2.5 h-2.5 rounded-xs bg-[#172620]"></span>
                            Realisasi
                        </span>
                        <span class="inline-flex items-center gap-1.5">
                            <span class="w-2.5 h-2.5 rounded-xs bg-[#C89B54]"></span>
                            Langsung
                        </span>
                    </div>
                </div>

                <!-- Area Bar Chart + Floating Tooltip Halus (Support Hover Desktop & Tap Mobile) -->
                <div
                    class="relative pt-10 sm:pt-8 pb-1"
                    @mouseleave="hoveredIdx = null"
                    @click.outside="hoveredIdx = null"
                >
                    <!-- Floating Tooltip Tunggal -->
                    <div
                        class="absolute top-0 z-30 p-2.5 sm:p-3 rounded-xl bg-[#13201B] text-white text-[10px] shadow-xl border border-white/10 space-y-1"
                        :style="`
                            width: 184px;
                            pointer-events: none;
                            left: ${tooltipLeftPct}%;
                            opacity: ${hoveredIdx !== null ? 1 : 0};
                            transform: translate(-50%, ${hoveredIdx !== null ? '0px' : '12px'}) scale(${hoveredIdx !== null ? 1 : 0.94});
                            transition: left 260ms cubic-bezier(0.22, 1, 0.36, 1), opacity 220ms ease-out, transform 240ms cubic-bezier(0.22, 1, 0.36, 1);
                        `"
                    >
                        <p class="font-bold text-[#E5C185] border-b border-white/10 pb-1" x-text="activeMonth.label"></p>
                        <div class="flex justify-between gap-2">
                            <span class="text-stone-300">Pagu:</span>
                            <span class="font-mono font-bold" x-text="rp(activeMonth.pagu)"></span>
                        </div>
                        <div class="flex justify-between gap-2">
                            <span class="text-stone-300">Anggaran:</span>
                            <span class="font-mono font-bold text-[#9EE2C4]" x-text="rp(activeMonth.realisasi_anggaran)"></span>
                        </div>
                        <div class="flex justify-between gap-2">
                            <span class="text-stone-300">Langsung:</span>
                            <span class="font-mono font-bold text-[#E5C185]" x-text="rp(activeMonth.pembelian_langsung)"></span>
                        </div>
                        <div class="flex justify-between gap-2 border-t border-white/10 pt-1 font-extrabold">
                            <span>Total Keluar:</span>
                            <span class="font-mono" x-text="rp(activeMonth.total_keluar)"></span>
                        </div>
                    </div>

                    <!-- Scroll Wrapper di Mobile khusus 12 Bulan agar batang tetap tebal & terbaca -->
                    <div x-ref="chartScrollBox" class="overflow-x-auto rnd-no-scrollbar">
                        <div :style="range === 12 ? 'min-width: 500px;' : 'min-width: 100%;'">
                            <!-- Kolom Batang -->
                            <div
                                class="grid gap-1.5 sm:gap-3 items-end h-44 sm:h-48 border-b border-stone-200 px-1"
                                :style="`grid-template-columns: repeat(${current.monthlyList.length}, minmax(0, 1fr));`"
                            >
                                <template x-for="(m, idx) in current.monthlyList" :key="range + '-' + m.key">
                                    <div
                                        @mouseenter="selectBar(idx)"
                                        @click.stop="toggleBarTap(idx)"
                                        class="relative h-full flex flex-col justify-end items-center group cursor-pointer select-none"
                                    >
                                        <div
                                            class="w-full max-w-[38px] h-full flex items-end justify-center gap-1 rounded-t-lg px-0.5"
                                            :style="`background-color: ${hoveredIdx === idx ? 'rgba(23, 38, 32, 0.06)' : 'transparent'}; transition: background-color 200ms ease;`"
                                        >
                                            <!-- Batang Pagu -->
                                            <div
                                                class="w-1/2 rounded-t-md bg-stone-300/90 group-hover:bg-stone-400 rnd-bar-rise"
                                                :style="`height: ${m.pagu_pct}%; animation-delay: ${Math.min(idx * 40, 320)}ms;`"
                                            ></div>

                                            <!-- Batang Stacked Pengeluaran -->
                                            <div
                                                class="w-1/2 h-full flex flex-col justify-end rnd-bar-rise"
                                                :style="`animation-delay: ${Math.min(idx * 40 + 60, 380)}ms;`"
                                            >
                                                <div
                                                    x-show="m.pembelian_langsung > 0"
                                                    class="w-full bg-[#C89B54] group-hover:brightness-110 rounded-t-md"
                                                    :style="`height: ${m.direct_pct}%;`"
                                                ></div>
                                                <div
                                                    x-show="m.realisasi_anggaran > 0"
                                                    class="w-full bg-[#172620] group-hover:bg-[#243B32]"
                                                    :class="m.pembelian_langsung <= 0 ? 'rounded-t-md' : ''"
                                                    :style="`height: ${m.anggaran_pct}%;`"
                                                ></div>
                                            </div>
                                        </div>
                                    </div>
                                </template>
                            </div>

                            <!-- Label Bulan di Sumbu X -->
                            <div
                                class="grid gap-1.5 sm:gap-3 pt-2 px-1"
                                :style="`grid-template-columns: repeat(${current.monthlyList.length}, minmax(0, 1fr));`"
                            >
                                <template x-for="(m, idx) in current.monthlyList" :key="'lbl-' + range + '-' + m.key">
                                    <div
                                        @click.stop="toggleBarTap(idx)"
                                        class="text-center rnd-row-in cursor-pointer"
                                        :style="`animation-delay: ${Math.min(idx * 30, 280)}ms;`"
                                    >
                                        <span
                                            class="font-mono text-[10px] font-bold block truncate transition-colors duration-200"
                                            :class="hoveredIdx === idx ? 'text-[#172620] underline underline-offset-2' : 'text-stone-600'"
                                            x-text="range === 12 ? m.short_label : m.label"
                                        ></span>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>

                    <!-- Indikator geser khusus mobile saat 12B -->
                    <div x-show="range === 12" class="sm:hidden flex items-center justify-end gap-1 text-[10px] text-stone-400 mt-1.5 pr-1">
                        <span>Geser grafik &larr;&rarr;</span>
                    </div>
                </div>
            </div>

            <!-- Kanan (5 kolom): Perbandingan Pagu vs Realisasi & Komposisi -->
            <div class="lg:col-span-5 flex flex-col justify-between gap-3 sm:gap-3.5">
                <!-- Kartu Pagu vs Realisasi Anggaran -->
                <div class="p-3.5 sm:p-4 rounded-2xl bg-stone-50/80 border border-stone-200/80 space-y-3">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-xs font-extrabold text-stone-900">Pagu vs Realisasi Anggaran</span>
                        <span
                            class="px-2 py-0.5 rounded-md font-mono text-[10px] sm:text-[11px] font-extrabold transition-colors duration-300 shrink-0"
                            :class="current.selisihPagu < 0 ? 'bg-red-100 text-red-700' : 'bg-emerald-100 text-emerald-800'"
                        >
                            Serapan <span x-text="current.serapanPersen"></span>%
                        </span>
                    </div>

                    <div class="w-full h-2.5 rounded-full bg-stone-200 overflow-hidden">
                        <div
                            class="h-full rounded-full"
                            :class="current.selisihPagu < 0 ? 'bg-red-600' : 'bg-[#172620]'"
                            :style="`width: ${Math.min(100, current.serapanPersen)}%; transition: width 600ms cubic-bezier(0.22, 1, 0.36, 1), background-color 300ms;`"
                        ></div>
                    </div>

                    <div class="grid grid-cols-2 gap-2 sm:gap-2.5 text-xs pt-0.5">
                        <div class="p-2.5 rounded-xl bg-white border border-stone-200/80 min-w-0">
                            <span class="text-[10px] text-stone-500 block">Total Batas Pagu</span>
                            <span class="font-mono text-[11px] sm:text-xs font-extrabold text-stone-900 mt-0.5 block truncate" x-text="rp(animPagu)"></span>
                        </div>

                        <div class="p-2.5 rounded-xl bg-white border border-stone-200/80 min-w-0">
                            <span class="text-[10px] text-stone-500 block">Realisasi Terpakai</span>
                            <span class="font-mono text-[11px] sm:text-xs font-extrabold text-amber-700 mt-0.5 block truncate" x-text="rp(animRealisasi)"></span>
                        </div>
                    </div>

                    <div class="flex items-center justify-between text-[11px] pt-1 border-t border-stone-200/70">
                        <span class="text-stone-500" x-text="current.selisihPagu < 0 ? 'Defisit Anggaran:' : 'Sisa Pagu Tersedia:'"></span>
                        <span
                            class="font-mono font-extrabold transition-colors duration-300"
                            :class="current.selisihPagu < 0 ? 'text-red-600' : 'text-emerald-700'"
                            x-text="(current.selisihPagu < 0 ? '-' : '') + rp(Math.abs(current.selisihPagu))"
                        ></span>
                    </div>
                </div>

                <!-- Kartu Total Keluar & Komposisi Jenis -->
                <div class="p-3.5 sm:p-4 rounded-2xl bg-[#172620] text-white space-y-3 relative overflow-hidden">
                    <div class="absolute -right-8 -bottom-8 w-28 h-28 rounded-full bg-[#C89B54]/20 blur-2xl pointer-events-none"></div>
                    <div class="relative z-10 flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <span class="text-[11px] text-[#A8B5AF] block">Total Seluruh Pengeluaran R&amp;D</span>
                            <p class="font-mono text-base sm:text-xl font-extrabold text-[#9EE2C4] mt-0.5 truncate" x-text="rp(animTotalOut)"></p>
                        </div>
                        <span
                            x-show="current.overBudgetCount > 0"
                            x-transition.opacity.duration.200ms
                            class="px-2 py-0.5 rounded-md bg-red-500/20 border border-red-400/30 text-red-200 text-[10px] font-bold shrink-0"
                        >
                            <span x-text="current.overBudgetCount"></span> Over-Budget
                        </span>
                    </div>

                    <div class="relative z-10 space-y-1.5">
                        <div class="w-full h-2 rounded-full bg-white/10 overflow-hidden flex">
                            <div
                                class="h-full bg-[#9EE2C4]"
                                :style="`width: ${current.anggaranShare}%; transition: width 600ms cubic-bezier(0.22, 1, 0.36, 1);`"
                            ></div>
                            <div
                                class="h-full bg-[#C89B54]"
                                :style="`width: ${current.directShare}%; transition: width 600ms cubic-bezier(0.22, 1, 0.36, 1);`"
                            ></div>
                        </div>
                        <div class="flex items-center justify-between text-[11px] gap-2">
                            <span class="text-stone-300">Anggaran: <strong class="text-white" x-text="current.anggaranShare + '%'"></strong></span>
                            <span class="text-stone-300 text-right">Langsung: <strong class="text-[#E5C185]" x-text="current.directShare + '%'"></strong></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Baris 2: Top Pengeluaran per Karyawan & per Work Order -->
        <div class="pt-2 border-t border-stone-100 space-y-3">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
                <span class="text-xs font-extrabold text-stone-900">Peringkat Pengeluaran Tertinggi</span>

                <!-- Toggle Per Karyawan / Per Work Order (Full width di HP) -->
                <div class="relative grid grid-cols-2 p-0.5 rounded-xl bg-stone-100 border border-stone-200 w-full sm:w-[236px]">
                    <div
                        class="absolute top-0.5 bottom-0.5 left-0.5 rounded-lg bg-white border border-stone-200/80 shadow-2xs pointer-events-none"
                        :style="`width: calc(50% - 0.125rem); transition: transform 380ms cubic-bezier(0.34, 1.45, 0.64, 1); transform: translateX(${rankingTab === 'work_order' ? '100%' : '0%'});`"
                    ></div>
                    <button
                        type="button"
                        @click="rankingTab = 'karyawan'"
                        class="relative z-10 py-1.5 sm:py-1 px-2.5 rounded-lg text-xs font-bold transition-colors duration-200 cursor-pointer text-center"
                        :class="rankingTab === 'karyawan' ? 'text-[#172620]' : 'text-stone-600 hover:text-stone-900'"
                    >
                        Per Karyawan
                    </button>
                    <button
                        type="button"
                        @click="rankingTab = 'work_order'"
                        class="relative z-10 py-1.5 sm:py-1 px-2.5 rounded-lg text-xs font-bold transition-colors duration-200 cursor-pointer text-center"
                        :class="rankingTab === 'work_order' ? 'text-[#172620]' : 'text-stone-600 hover:text-stone-900'"
                    >
                        Per Work Order
                    </button>
                </div>
            </div>

            <!-- List Per Karyawan -->
            <div
                x-show="rankingTab === 'karyawan'"
                x-transition:enter="transition ease-out duration-250"
                x-transition:enter-start="opacity-0 translate-y-1.5"
                x-transition:enter-end="opacity-100 translate-y-0"
                class="space-y-2.5"
            >
                <template x-for="(row, idx) in current.topKaryawan" :key="'kar-' + range + '-' + row.id">
                    <div
                        class="p-3 rounded-xl bg-stone-50/70 border border-stone-200/70 space-y-1.5 rnd-row-in"
                        :style="`animation-delay: ${idx * 45}ms;`"
                    >
                        <div class="flex items-center justify-between gap-2 text-xs">
                            <div class="flex items-center gap-1.5 sm:gap-2 min-w-0">
                                <span
                                    class="w-5 h-5 rounded-md font-mono text-[10px] font-extrabold flex items-center justify-center shrink-0"
                                    :class="idx === 0 ? 'bg-[#C89B54] text-white' : 'bg-stone-200 text-stone-700'"
                                    x-text="idx + 1"
                                ></span>
                                <span class="px-1.5 py-0.5 rounded bg-white border border-stone-200 font-mono text-[10px] font-bold text-stone-700 shrink-0" x-text="row.inisial"></span>
                                <span class="font-bold text-stone-900 truncate" x-text="row.name"></span>
                                <span class="hidden sm:inline text-[10px] text-stone-400 shrink-0" x-text="`(${row.trx_count} catatan)`"></span>
                            </div>
                            <span class="font-mono text-[11px] sm:text-xs font-extrabold text-stone-900 shrink-0" x-text="rp(row.total)"></span>
                        </div>

                        <div class="w-full h-1.5 rounded-full bg-stone-200/80 overflow-hidden">
                            <div
                                class="h-full rounded-full bg-[#172620]"
                                :style="`width: ${row.bar_pct}%; transition: width 580ms cubic-bezier(0.22, 1, 0.36, 1) ${idx * 45}ms;`"
                            ></div>
                        </div>

                        <div class="flex flex-wrap items-center justify-between sm:justify-start gap-x-4 gap-y-0.5 text-[10px] text-stone-500 font-mono">
                            <span>Anggaran: <span x-text="rp(row.anggaran)"></span></span>
                            <span>Langsung: <span x-text="rp(row.langsung)"></span></span>
                        </div>
                    </div>
                </template>

                <p x-show="current.topKaryawan.length === 0" class="text-xs text-stone-400 text-center py-6">
                    Belum ada data pengeluaran karyawan pada periode ini.
                </p>
            </div>

            <!-- List Per Work Order -->
            <div
                x-show="rankingTab === 'work_order'"
                x-transition:enter="transition ease-out duration-250"
                x-transition:enter-start="opacity-0 translate-y-1.5"
                x-transition:enter-end="opacity-100 translate-y-0"
                style="display: none;"
                class="space-y-2.5"
            >
                <template x-for="(row, idx) in current.topWorkOrders" :key="'wo-' + range + '-' + row.id">
                    <div
                        class="p-3 rounded-xl bg-stone-50/70 border border-stone-200/70 space-y-1.5 rnd-row-in"
                        :style="`animation-delay: ${idx * 45}ms;`"
                    >
                        <div class="flex items-center justify-between gap-2 text-xs">
                            <div class="flex items-center gap-1.5 sm:gap-2 min-w-0">
                                <span
                                    class="w-5 h-5 rounded-md font-mono text-[10px] font-extrabold flex items-center justify-center shrink-0"
                                    :class="idx === 0 ? 'bg-[#C89B54] text-white' : 'bg-stone-200 text-stone-700'"
                                    x-text="idx + 1"
                                ></span>
                                <a :href="row.url" wire:navigate class="flex items-center gap-1.5 min-w-0 hover:underline">
                                    <span class="font-mono text-[10px] font-bold text-[#9A6F26] shrink-0" x-text="row.code"></span>
                                    <span class="font-bold text-stone-900 truncate" x-text="row.name"></span>
                                </a>
                            </div>
                            <span class="font-mono text-[11px] sm:text-xs font-extrabold text-stone-900 shrink-0" x-text="rp(row.total)"></span>
                        </div>

                        <div class="w-full h-1.5 rounded-full bg-stone-200/80 overflow-hidden">
                            <div
                                class="h-full rounded-full bg-[#9A6F26]"
                                :style="`width: ${row.bar_pct}%; transition: width 580ms cubic-bezier(0.22, 1, 0.36, 1) ${idx * 45}ms;`"
                            ></div>
                        </div>

                        <div class="flex flex-wrap items-center justify-between sm:justify-start gap-x-4 gap-y-0.5 text-[10px] text-stone-500 font-mono">
                            <span x-show="row.pagu > 0">Pagu: <span x-text="rp(row.pagu)"></span></span>
                            <span>Anggaran: <span x-text="rp(row.anggaran)"></span></span>
                            <span>Langsung: <span x-text="rp(row.langsung)"></span></span>
                        </div>
                    </div>
                </template>

                <p x-show="current.topWorkOrders.length === 0" class="text-xs text-stone-400 text-center py-6">
                    Belum ada pengeluaran yang ditautkan ke Work Order pada periode ini.
                </p>
            </div>
        </div>
    </div>
</div>