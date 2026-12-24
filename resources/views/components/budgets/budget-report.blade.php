<?php

use App\Models\Budget;
use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Title;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

new #[Title('Laporan Keuangan R&D — E-ONE 1Souvenir')] class extends Component
{
    public bool $isWidget = false;
    public int $monthsRange = 6; // 3 | 6 | 12
    public string $filterMode = 'range'; // 'range' | 'month'
    public string $selectedMonth = '';

    public function mount(bool $isWidget = false, int $monthsRange = 6): void
    {
        $this->isWidget = $isWidget;
        $this->monthsRange = in_array($monthsRange, [3, 6, 12], true) ? $monthsRange : 6;
        $this->selectedMonth = now('Asia/Jakarta')->format('Y-m');
    }

    public function selectSingleMonth(string $ym): void
    {
        if (! preg_match('/^\d{4}-\d{2}$/', $ym)) {
            return;
        }

        $this->filterMode = 'month';
        $this->selectedMonth = $ym;
    }

    public function selectRangeMode(int $months): void
    {
        if (! in_array($months, [3, 6, 12], true)) {
            return;
        }

        $this->filterMode = 'range';
        $this->monthsRange = $months;
    }

    protected function buildDatasetForMonths(int $months): array
    {
        $tz = 'Asia/Jakarta';
        $now = now($tz);
        $startMonth = $now->copy()->subMonths($months - 1)->startOfMonth();
        $endMonth = $now->copy()->endOfMonth();

        $budgets = Budget::visibleTo()
            ->with(['peminta', 'workOrder', 'items'])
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

            $spent = (int) $budget->totalUsed();

            if ($budget->type === 'anggaran') {
                $monthlySeries[$key]['pagu'] += (int) $budget->limit_amount;
                $monthlySeries[$key]['realisasi_anggaran'] += $spent;
            } else {
                $monthlySeries[$key]['pembelian_langsung'] += $spent;
            }

            $monthlySeries[$key]['total_keluar'] += $spent;
        }

        return $this->finalizeDataset($budgets, array_values($monthlySeries));
    }

    protected function buildDatasetForSingleMonth(string $yearMonth): array
    {
        $tz = 'Asia/Jakarta';
        $target = Carbon::createFromFormat('Y-m', $yearMonth, $tz);
        $startMonth = $target->copy()->startOfMonth();
        $endMonth = $target->copy()->endOfMonth();

        $budgets = Budget::visibleTo()
            ->with(['peminta', 'workOrder', 'items'])
            ->whereBetween('created_at', [$startMonth->copy()->utc(), $endMonth->copy()->utc()])
            ->get();

        $daysInMonth = $target->daysInMonth;
        $buckets = [
            1 => ['key' => $yearMonth . '-w1', 'label' => '1–7 ' . $target->translatedFormat('M'), 'short_label' => 'Mgg 1', 'pagu' => 0, 'realisasi_anggaran' => 0, 'pembelian_langsung' => 0, 'total_keluar' => 0],
            2 => ['key' => $yearMonth . '-w2', 'label' => '8–14 ' . $target->translatedFormat('M'), 'short_label' => 'Mgg 2', 'pagu' => 0, 'realisasi_anggaran' => 0, 'pembelian_langsung' => 0, 'total_keluar' => 0],
            3 => ['key' => $yearMonth . '-w3', 'label' => '15–21 ' . $target->translatedFormat('M'), 'short_label' => 'Mgg 3', 'pagu' => 0, 'realisasi_anggaran' => 0, 'pembelian_langsung' => 0, 'total_keluar' => 0],
            4 => ['key' => $yearMonth . '-w4', 'label' => '22–28 ' . $target->translatedFormat('M'), 'short_label' => 'Mgg 4', 'pagu' => 0, 'realisasi_anggaran' => 0, 'pembelian_langsung' => 0, 'total_keluar' => 0],
        ];
        if ($daysInMonth > 28) {
            $buckets[5] = ['key' => $yearMonth . '-w5', 'label' => '29–' . $daysInMonth . ' ' . $target->translatedFormat('M'), 'short_label' => 'Mgg 5', 'pagu' => 0, 'realisasi_anggaran' => 0, 'pembelian_langsung' => 0, 'total_keluar' => 0];
        }

        foreach ($budgets as $budget) {
            $day = (int) $budget->created_at->timezone($tz)->format('j');
            $weekIdx = min(count($buckets), (int) ceil($day / 7));
            $spent = (int) $budget->totalUsed();

            if ($budget->type === 'anggaran') {
                $buckets[$weekIdx]['pagu'] += (int) $budget->limit_amount;
                $buckets[$weekIdx]['realisasi_anggaran'] += $spent;
            } else {
                $buckets[$weekIdx]['pembelian_langsung'] += $spent;
            }

            $buckets[$weekIdx]['total_keluar'] += $spent;
        }

        return $this->finalizeDataset($budgets, array_values($buckets));
    }

    protected function finalizeDataset($budgets, array $seriesList): array
    {
        $maxChartValue = max(
            1,
            collect($seriesList)->max(fn ($m) => max($m['pagu'], $m['total_keluar']))
        );

        foreach ($seriesList as &$m) {
            $m['pagu_pct'] = $m['pagu'] > 0 ? max(4, round(($m['pagu'] / $maxChartValue) * 100, 1)) : 0;
            $m['anggaran_pct'] = $m['realisasi_anggaran'] > 0 ? max(4, round(($m['realisasi_anggaran'] / $maxChartValue) * 100, 1)) : 0;
            $m['direct_pct'] = $m['pembelian_langsung'] > 0 ? max(4, round(($m['pembelian_langsung'] / $maxChartValue) * 100, 1)) : 0;
        }
        unset($m);

        $totalPagu = (int) $budgets->where('type', 'anggaran')->sum('limit_amount');
        $totalRealisasiAnggaran = (int) $budgets->where('type', 'anggaran')->sum(fn ($b) => $b->totalUsed());
        $totalPembelianLangsung = (int) $budgets->where('type', 'pembelian_langsung')->sum(fn ($b) => $b->totalUsed());
        $totalSemuaPengeluaran = $totalRealisasiAnggaran + $totalPembelianLangsung;
        $selisihPagu = $totalPagu - $totalRealisasiAnggaran;
        $serapanPersen = $totalPagu > 0 ? round(($totalRealisasiAnggaran / $totalPagu) * 100, 1) : 0;

        $overBudgetCount = $budgets
            ->where('type', 'anggaran')
            ->filter(fn ($b) => (int) $b->limit_amount < (int) $b->totalUsed())
            ->count();

        $anggaranShare = $totalSemuaPengeluaran > 0 ? (int) round(($totalRealisasiAnggaran / $totalSemuaPengeluaran) * 100) : 0;
        $directShare = $totalSemuaPengeluaran > 0 ? (100 - $anggaranShare) : 0;

        $limitRows = $this->isWidget ? 5 : 8;

        $topKaryawan = $budgets
            ->filter(fn ($b) => $b->peminta !== null)
            ->groupBy('peminta_id')
            ->map(function ($group) {
                $peminta = $group->first()->peminta;
                $anggaranSpent = (int) $group->where('type', 'anggaran')->sum(fn ($b) => $b->totalUsed());
                $directSpent = (int) $group->where('type', 'pembelian_langsung')->sum(fn ($b) => $b->totalUsed());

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
                $anggaranSpent = (int) $group->where('type', 'anggaran')->sum(fn ($b) => $b->totalUsed());
                $directSpent = (int) $group->where('type', 'pembelian_langsung')->sum(fn ($b) => $b->totalUsed());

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
            'monthlyList' => $seriesList,
            'maxChartValue' => $maxChartValue,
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

    public function exportCsv(string $mode = 'range', string $value = '6'): StreamedResponse
    {
        $tz = 'Asia/Jakarta';
        $now = now($tz);

        if ($mode === 'month' && preg_match('/^\d{4}-\d{2}$/', $value)) {
            $target = Carbon::createFromFormat('Y-m', $value, $tz);
            $start = $target->copy()->startOfMonth();
            $end = $target->copy()->endOfMonth();
            $periodSlug = $value;
        } else {
            $months = in_array((int) $value, [3, 6, 12], true) ? (int) $value : 6;
            $start = $now->copy()->subMonths($months - 1)->startOfMonth();
            $end = $now->copy()->endOfMonth();
            $periodSlug = $months . '_bulan_terakhir';
        }

        $budgets = Budget::visibleTo()
            ->with(['peminta', 'workOrder', 'items'])
            ->whereBetween('created_at', [$start->copy()->utc(), $end->copy()->utc()])
            ->orderBy('created_at')
            ->get();

        $filename = 'laporan_keuangan_rnd_' . $periodSlug . '_' . $now->format('Ymd_His') . '.csv';

        return response()->streamDownload(function () use ($budgets, $tz) {
            $out = fopen('php://output', 'w');
            fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));

            fputcsv($out, [
                'Tanggal',
                'Kode Dana',
                'Jenis',
                'Judul / Keperluan',
                'Peminta',
                'Tiket Work Order',
                'Nama Produk WO',
                'Batas Pagu (Rp)',
                'Total Realisasi (Rp)',
                'Selisih Pagu (Rp)',
                'Rincian Item',
                'Link Nota',
            ], ';');

            foreach ($budgets as $b) {
                $spent = (int) $b->totalUsed();
                $pagu = $b->type === 'anggaran' ? (int) $b->limit_amount : 0;
                $selisih = $b->type === 'anggaran' ? ($pagu - $spent) : 0;
                $itemsSummary = $b->items
                    ->map(fn ($it) => ($it->item_name ?? 'Item') . ' (Rp ' . number_format((int) $it->amount, 0, ',', '.') . ')')
                    ->implode(' | ');
                $receiptLinks = $b->items
                    ->map(fn ($item) => $item?->receipt_path ? Storage::disk('public')->url($item->receipt_path) : '')
                    ->filter()
                    ->implode(' | ');

                fputcsv($out, [
                    $b->created_at->timezone($tz)->format('Y-m-d H:i'),
                    $b->code ?? '-',
                    $b->type === 'anggaran' ? 'Anggaran' : 'Pembelian Langsung',
                    $b->title ?? '-',
                    $b->peminta?->name ?? '-',
                    $b->workOrder?->ticket_code ?? '-',
                    $b->workOrder?->product_name ?? '-',
                    $pagu,
                    $spent,
                    $selisih,
                    $itemsSummary ?: '-',
                    $receiptLinks,
                ], ';');
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function with(): array
    {
        $tz = 'Asia/Jakarta';
        $now = now($tz)->startOfMonth();

        $earliestRaw = Budget::visibleTo()->min('created_at');
        $earliestMonth = $earliestRaw
            ? Carbon::parse($earliestRaw)->timezone($tz)->startOfMonth()
            : $now->copy()->subMonths(11);

        $floorMonth = $now->copy()->subMonths(23);
        if ($earliestMonth->gt($floorMonth)) {
            $earliestMonth = $floorMonth;
        }

        $groupedMonths = [];
        $flatOptions = [];
        $cursor = $now->copy();

        while ($cursor->gte($earliestMonth)) {
            $year = $cursor->format('Y');
            $ym = $cursor->format('Y-m');
            $item = [
                'value' => $ym,
                'label' => $cursor->translatedFormat('F Y'),
                'short' => $cursor->translatedFormat('M \'y'),
            ];

            $groupedMonths[$year][] = $item;
            $flatOptions[$ym] = $item;
            $cursor->subMonth();
        }

        $validSelectedMonth = isset($flatOptions[$this->selectedMonth])
            ? $this->selectedMonth
            : $now->format('Y-m');

        $selectedMonthDataset = $this->buildDatasetForSingleMonth($validSelectedMonth);

        return [
            'datasets' => [
                3 => $this->buildDatasetForMonths(3),
                6 => $this->buildDatasetForMonths(6),
                12 => $this->buildDatasetForMonths(12),
            ],
            'groupedMonths' => $groupedMonths,
            'flatOptions' => $flatOptions,
            'validSelectedMonth' => $validSelectedMonth,
            'selectedMonthDataset' => $selectedMonthDataset,
        ];
    }
};
?>

<div
    x-data="{
        filterMode: @entangle('filterMode'),
        range: @entangle('monthsRange'),
        selectedMonth: @entangle('selectedMonth'),
        monthDropdownOpen: false,
        rankingTab: 'karyawan',
        hoveredIdx: null,
        lastHoveredIdx: 0,
        datasets: @js($datasets),
        selectedMonthDataset: @js($selectedMonthDataset),
        flatOptions: @js($flatOptions),
        animPagu: 0,
        animRealisasi: 0,
        animTotalOut: 0,
        get activeKey() {
            return this.filterMode === 'month' ? ('m-' + this.selectedMonth) : ('r-' + this.range);
        },
        get current() {
            if (this.filterMode === 'month') {
                return this.selectedMonthDataset || this.datasets[6];
            }
            return this.datasets[this.range] || this.datasets[6];
        },
        get periodHeadingLabel() {
            if (this.filterMode === 'month') {
                return this.flatOptions[this.selectedMonth]?.label || this.selectedMonth;
            }
            return this.range + ' Bulan Terakhir';
        },
        get selectedMonthDisplay() {
            return this.flatOptions[this.selectedMonth]?.label || 'Pilih Bulan';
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

            this.$watch('selectedMonthDataset', () => {
                if (this.filterMode === 'month') {
                    this.applyTransition();
                }
            });
        },
        applyTransition() {
            this.hoveredIdx = null;
            this.lastHoveredIdx = 0;
            this.tweenNumber('animPagu', this.current.totalPagu, 480);
            this.tweenNumber('animRealisasi', this.current.totalRealisasiAnggaran, 480);
            this.tweenNumber('animTotalOut', this.current.totalSemuaPengeluaran, 520);
            this.$nextTick(() => this.scrollChartToLatest());
        },
        switchRange(newRange) {
            this.monthDropdownOpen = false;
            if (this.filterMode === 'range' && this.range === newRange) return;
            this.filterMode = 'range';
            this.range = newRange;
            this.applyTransition();
            $wire.selectRangeMode(newRange);
        },
        switchMonth(ym) {
            this.monthDropdownOpen = false;
            if (!ym) return;
            this.filterMode = 'month';
            this.selectedMonth = ym;
            $wire.selectSingleMonth(ym);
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
        <div class="relative rounded-2xl bg-gradient-to-br from-[#13201B] via-[#1B2E26] to-[#233B31] text-white px-4 sm:px-6 py-4 sm:py-5 shadow-md border border-[#C89B54]/20">
            <div class="absolute inset-0 overflow-hidden rounded-2xl pointer-events-none">
                <div class="absolute -top-16 -right-12 w-72 h-72 rounded-full bg-[#C89B54]/30 blur-3xl"></div>
            </div>
            <div class="relative z-20 flex flex-col lg:flex-row lg:items-center justify-between gap-3.5 sm:gap-4">
                <div>
                    <span class="inline-flex items-center gap-2 px-2.5 py-0.5 rounded-full bg-white/10 border border-white/10 text-[10px] font-mono uppercase tracking-widest text-[#E5C185] font-semibold">
                        <span class="w-1.5 h-1.5 rounded-full bg-[#C89B54]"></span>
                        Analitik Keuangan R&amp;D
                    </span>
                    <h1 class="text-base sm:text-xl font-extrabold tracking-tight text-white mt-1">Laporan &amp; Tren Pengeluaran R&amp;D</h1>
                </div>

                <!-- Kontrol Filter Responsif Mobile & Desktop -->
                <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5 w-full lg:w-auto">
                    <div class="relative grid grid-cols-3 p-1 rounded-xl bg-white/10 border border-white/15 w-full sm:w-[235px]">
                        <div
                            class="absolute top-1 bottom-1 left-1 rounded-lg bg-[#9EE2C4] shadow-xs pointer-events-none"
                            :style="`width: calc(33.333% - 0.25rem); opacity: ${filterMode === 'range' ? 1 : 0}; transition: transform 380ms cubic-bezier(0.34, 1.45, 0.64, 1), opacity 200ms; transform: translateX(${range === 3 ? '0%' : range === 6 ? '100%' : '200%'});`"
                        ></div>
                        @foreach ([3 => '3 Bulan', 6 => '6 Bulan', 12 => '12 Bulan'] as $val => $label)
                            <button
                                type="button"
                                @click="switchRange({{ $val }})"
                                class="relative z-10 py-1.5 px-2 rounded-lg text-xs font-bold transition-colors duration-200 cursor-pointer text-center"
                                :class="(filterMode === 'range' && range === {{ $val }}) ? 'text-[#11241C]' : 'text-white/80 hover:text-white'"
                            >
                                {{ $label }}
                            </button>
                        @endforeach
                    </div>

                    <div class="grid grid-cols-2 sm:flex items-center gap-2">
                        <!-- Custom Dropdown Bulan Lintas Tahun -->
                        <div class="relative min-w-0 sm:w-44" @click.outside="monthDropdownOpen = false">
                            <button
                                type="button"
                                @click="monthDropdownOpen = !monthDropdownOpen"
                                class="w-full h-9 px-3 rounded-xl text-xs font-bold border flex items-center justify-between gap-1.5 transition cursor-pointer"
                                :class="filterMode === 'month'
                                    ? 'bg-[#9EE2C4] text-[#11241C] border-[#9EE2C4]'
                                    : 'bg-[#13201B]/90 text-[#9EE2C4] border-[#9EE2C4]/35 hover:border-[#9EE2C4]/70'"
                            >
                                <span class="truncate" x-text="selectedMonthDisplay"></span>
                                <svg
                                    class="w-3.5 h-3.5 shrink-0 transition-transform duration-200"
                                    :class="monthDropdownOpen ? 'rotate-180' : ''"
                                    fill="none" viewBox="0 0 24 24" stroke-width="2.4" stroke="currentColor"
                                >
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                                </svg>
                            </button>

                            <div
                                x-show="monthDropdownOpen"
                                x-transition:enter="transition ease-out duration-150"
                                x-transition:enter-start="opacity-0 translate-y-1 scale-95"
                                x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                                x-transition:leave="transition ease-in duration-100"
                                x-transition:leave-start="opacity-100 translate-y-0 scale-100"
                                x-transition:leave-end="opacity-0 translate-y-1 scale-95"
                                style="display: none;"
                                class="absolute left-0 sm:right-0 sm:left-auto mt-1.5 w-52 max-h-72 overflow-y-auto rounded-xl bg-[#13201B] border border-[#C89B54]/30 shadow-2xl z-50 py-1.5 text-xs"
                            >
                                @foreach ($groupedMonths as $year => $monthsInYear)
                                    <div class="px-3 py-1 text-[10px] font-mono font-extrabold uppercase tracking-wider text-[#E5C185] bg-white/5 border-y border-white/5 first:border-t-0">
                                        Tahun {{ $year }}
                                    </div>
                                    @foreach ($monthsInYear as $opt)
                                        <button
                                            type="button"
                                            @click="switchMonth('{{ $opt['value'] }}')"
                                            class="w-full px-3 py-2 text-left flex items-center justify-between transition cursor-pointer"
                                            :class="(filterMode === 'month' && selectedMonth === '{{ $opt['value'] }}')
                                                ? 'bg-[#9EE2C4] text-[#11241C] font-extrabold'
                                                : 'text-[#9EE2C4]/90 hover:bg-white/10 hover:text-white font-medium'"
                                        >
                                            <span>{{ $opt['label'] }}</span>
                                            <span x-show="filterMode === 'month' && selectedMonth === '{{ $opt['value'] }}'" class="font-bold">&#10003;</span>
                                        </button>
                                    @endforeach
                                @endforeach
                            </div>
                        </div>

                        <button
                            type="button"
                            @click="$wire.exportCsv(filterMode, filterMode === 'month' ? selectedMonth : String(range))"
                            class="h-9 px-3.5 rounded-xl bg-[#C89B54] hover:bg-[#d5a860] text-[#11241C] text-xs font-extrabold inline-flex items-center justify-center gap-1.5 transition active:scale-95 cursor-pointer shrink-0"
                        >
                            <svg class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3" />
                            </svg>
                            <span>Export Excel</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    <!-- Card Utama Laporan -->
    <div class="bg-white border border-stone-200/90 rounded-2xl shadow-2xs space-y-4 sm:space-y-5 p-3.5 sm:p-6">
        <!-- Header Widget -->
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3 border-b border-stone-100 pb-3.5 sm:pb-4">
            <div class="flex items-start sm:items-center gap-2.5 sm:gap-3 min-w-0">
                <div class="w-8 h-8 sm:w-9 sm:h-9 rounded-xl bg-[#172620] text-[#E5C185] flex items-center justify-center shrink-0 mt-0.5 sm:mt-0">
                    <svg class="w-4 h-4 sm:w-4.5 sm:h-4.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 0 1 3 19.875v-6.75ZM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V8.625ZM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V4.125Z" />
                    </svg>
                </div>
                <div class="min-w-0 flex-1">
                    <div class="flex items-center gap-2">
                        <h2 class="text-sm sm:text-base font-extrabold text-stone-900 leading-snug truncate">
                            Ringkasan Keuangan R&amp;D (<span x-text="periodHeadingLabel"></span>)
                        </h2>
                        <span wire:loading wire:target="selectSingleMonth" class="text-[10px] font-mono text-amber-700 bg-amber-50 border border-amber-200 px-1.5 py-0.5 rounded shrink-0">
                            Memuat...
                        </span>
                    </div>
                    <p class="text-[11px] text-stone-500 leading-relaxed">
                        <span x-show="filterMode === 'range'">Tren pengeluaran bulanan, perbandingan pagu vs realisasi, dan distribusi biaya</span>
                        <span x-show="filterMode === 'month'" style="display: none;">Rincian mingguan tutup buku bulan terpilih &amp; serapan anggaran</span>
                    </p>
                </div>
            </div>

            @if ($isWidget)
                <!-- Toolbar Mobile-First Rapi -->
                <div class="flex flex-col sm:flex-row sm:items-center gap-2 w-full lg:w-auto pt-1 lg:pt-0">
                    <!-- Baris 1 Mobile: Pill 3B/6B/12B + Custom Dropdown Bulan Lintas Tahun -->
                    <div class="flex items-center gap-2 w-full sm:w-auto">
                        <div class="relative grid grid-cols-3 p-0.5 rounded-xl bg-stone-100 border border-stone-200 w-[116px] shrink-0">
                            <div
                                class="absolute top-0.5 bottom-0.5 left-0.5 rounded-lg bg-white border border-stone-200/80 shadow-2xs pointer-events-none"
                                :style="`width: calc(33.333% - 0.16rem); opacity: ${filterMode === 'range' ? 1 : 0}; transition: transform 380ms cubic-bezier(0.34, 1.45, 0.64, 1), opacity 200ms; transform: translateX(${range === 3 ? '0%' : range === 6 ? '100%' : '200%'});`"
                            ></div>
                            @foreach ([3 => '3B', 6 => '6B', 12 => '12B'] as $val => $label)
                                <button
                                    type="button"
                                    @click="switchRange({{ $val }})"
                                    class="relative z-10 py-1.5 rounded-lg text-[11px] font-bold transition-colors duration-200 cursor-pointer text-center"
                                    :class="(filterMode === 'range' && range === {{ $val }}) ? 'text-[#172620]' : 'text-stone-500 hover:text-stone-900'"
                                >
                                    {{ $label }}
                                </button>
                            @endforeach
                        </div>

                        <!-- Custom Dropdown Bulan & Tahun -->
                        <div class="relative flex-1 sm:w-44 min-w-0" @click.outside="monthDropdownOpen = false">
                            <button
                                type="button"
                                @click="monthDropdownOpen = !monthDropdownOpen"
                                class="w-full h-8.5 px-3 rounded-xl text-[11px] font-bold border flex items-center justify-between gap-1.5 transition cursor-pointer"
                                :class="filterMode === 'month'
                                    ? 'bg-[#172620] text-[#9EE2C4] border-[#172620] shadow-2xs'
                                    : 'bg-[#1B2E26] text-[#9EE2C4] border-[#172620]/80 hover:bg-[#13201B]'"
                            >
                                <span class="truncate" x-text="selectedMonthDisplay"></span>
                                <svg
                                    class="w-3.5 h-3.5 text-[#9EE2C4] shrink-0 transition-transform duration-200"
                                    :class="monthDropdownOpen ? 'rotate-180' : ''"
                                    fill="none" viewBox="0 0 24 24" stroke-width="2.4" stroke="currentColor"
                                >
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                                </svg>
                            </button>

                            <div
                                x-show="monthDropdownOpen"
                                x-transition:enter="transition ease-out duration-150"
                                x-transition:enter-start="opacity-0 translate-y-1 scale-95"
                                x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                                x-transition:leave="transition ease-in duration-100"
                                x-transition:leave-start="opacity-100 translate-y-0 scale-100"
                                x-transition:leave-end="opacity-0 translate-y-1 scale-95"
                                style="display: none;"
                                class="absolute right-0 mt-1.5 w-52 max-h-72 overflow-y-auto rounded-xl bg-[#13201B] border border-[#C89B54]/30 shadow-2xl z-50 py-1.5 text-xs"
                            >
                                @foreach ($groupedMonths as $year => $monthsInYear)
                                    <div class="px-3 py-1 text-[10px] font-mono font-extrabold uppercase tracking-wider text-[#E5C185] bg-white/5 border-y border-white/5 first:border-t-0">
                                        Tahun {{ $year }}
                                    </div>
                                    @foreach ($monthsInYear as $opt)
                                        <button
                                            type="button"
                                            @click="switchMonth('{{ $opt['value'] }}')"
                                            class="w-full px-3 py-2 text-left flex items-center justify-between transition cursor-pointer"
                                            :class="(filterMode === 'month' && selectedMonth === '{{ $opt['value'] }}')
                                                ? 'bg-[#9EE2C4] text-[#11241C] font-extrabold'
                                                : 'text-[#9EE2C4]/90 hover:bg-white/10 hover:text-white font-medium'"
                                        >
                                            <span>{{ $opt['label'] }}</span>
                                            <span x-show="filterMode === 'month' && selectedMonth === '{{ $opt['value'] }}'" class="font-bold">&#10003;</span>
                                        </button>
                                    @endforeach
                                @endforeach
                            </div>
                        </div>
                    </div>

                    <!-- Baris 2 Mobile: Tombol CSV + Kelola Dana -->
                    <div class="grid grid-cols-2 sm:flex items-center gap-2 w-full sm:w-auto">
                        <button
                            type="button"
                            @click="$wire.exportCsv(filterMode, filterMode === 'month' ? selectedMonth : String(range))"
                            title="Download Excel / CSV"
                            class="h-8.5 px-3 rounded-xl bg-stone-100 hover:bg-stone-200 text-stone-800 border border-stone-200 text-[11px] font-bold inline-flex items-center justify-center gap-1.5 transition active:scale-95 cursor-pointer"
                        >
                            <svg class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3" />
                            </svg>
                            <span>Export CSV</span>
                        </button>

                        @if (Route::has('budgets.index'))
                            <a href="{{ route('budgets.index') }}" wire:navigate class="h-8.5 px-3 rounded-xl bg-[#172620] hover:bg-[#22362E] text-white text-[11px] font-bold inline-flex items-center justify-center gap-1 transition active:scale-95">
                                <span>Kelola Dana</span>
                                <span class="text-[#E5C185]">&rarr;</span>
                            </a>
                        @endif
                    </div>
                </div>
            @endif
        </div>

        <!-- Baris 1: Grafik Tren & Pagu vs Realisasi -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-3.5 sm:gap-4">
            <!-- Kiri (7 kolom): Grafik Batang -->
            <div class="lg:col-span-7 p-3.5 sm:p-4 rounded-2xl bg-stone-50/80 border border-stone-200/80 flex flex-col justify-between space-y-3 sm:space-y-4">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div>
                        <span class="text-xs font-extrabold text-stone-900 block" x-text="filterMode === 'month' ? 'Tren Mingguan (' + periodHeadingLabel + ')' : 'Tren Pengeluaran Bulanan'"></span>
                        <span class="text-[11px] text-stone-500">
                            <span class="sm:hidden">Ketuk batang grafik untuk rincian nominal</span>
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

                <!-- Area Bar Chart + Floating Tooltip Halus -->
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

                    <!-- Scroll Wrapper di Mobile khusus 12 Bulan -->
                    <div x-ref="chartScrollBox" class="overflow-x-auto rnd-no-scrollbar">
                        <div :style="(filterMode === 'range' && range === 12) ? 'min-width: 500px;' : 'min-width: 100%;'">
                            <!-- Kolom Batang + Garis Grid Horizontal -->
                            <div
                                class="relative grid gap-1.5 sm:gap-3 items-end h-44 sm:h-48 border-b border-stone-200 px-1"
                                :style="`grid-template-columns: repeat(${current.monthlyList.length}, minmax(0, 1fr));`"
                            >
                                <div class="absolute inset-x-0 top-0 border-t border-dashed border-stone-200/80 pointer-events-none flex justify-end">
                                    <span class="text-[9px] font-mono text-stone-400 -mt-3.5 pr-1" x-text="'Maks: ' + rp(current.maxChartValue)"></span>
                                </div>
                                <div class="absolute inset-x-0 top-1/2 border-t border-dashed border-stone-200/60 pointer-events-none"></div>

                                <template x-for="(m, idx) in current.monthlyList" :key="activeKey + '-' + m.key">
                                    <div
                                        @mouseenter="selectBar(idx)"
                                        @click.stop="toggleBarTap(idx)"
                                        class="relative z-10 h-full flex flex-col justify-end items-center group cursor-pointer select-none"
                                    >
                                        <div
                                            class="w-full max-w-[38px] h-full flex items-end justify-center gap-1 rounded-t-lg px-0.5"
                                            :style="`background-color: ${hoveredIdx === idx ? 'rgba(23, 38, 32, 0.06)' : 'transparent'}; transition: background-color 200ms ease;`"
                                        >
                                            <!-- Batang Pagu -->
                                            <div
                                                x-show="m.pagu_pct > 0"
                                                class="w-1/2 rounded-t-md bg-stone-300/90 group-hover:bg-stone-400 rnd-bar-rise"
                                                :style="`height: ${m.pagu_pct}%; animation-delay: ${Math.min(idx * 40, 320)}ms;`"
                                            ></div>

                                            <!-- Batang Stacked Pengeluaran -->
                                            <div
                                                x-show="(m.direct_pct + m.anggaran_pct) > 0"
                                                class="w-1/2 h-full flex flex-col justify-end rnd-bar-rise"
                                                :style="`animation-delay: ${Math.min(idx * 40 + 60, 380)}ms;`"
                                            >
                                                <div
                                                    x-show="m.direct_pct > 0"
                                                    class="w-full bg-[#C89B54] group-hover:brightness-110 rounded-t-md"
                                                    :style="`height: ${m.direct_pct}%;`"
                                                ></div>
                                                <div
                                                    x-show="m.anggaran_pct > 0"
                                                    class="w-full bg-[#172620] group-hover:bg-[#243B32]"
                                                    :class="m.direct_pct <= 0 ? 'rounded-t-md' : ''"
                                                    :style="`height: ${m.anggaran_pct}%;`"
                                                ></div>
                                            </div>
                                        </div>
                                    </div>
                                </template>
                            </div>

                            <!-- Label Sumbu X -->
                            <div
                                class="grid gap-1.5 sm:gap-3 pt-2 px-1"
                                :style="`grid-template-columns: repeat(${current.monthlyList.length}, minmax(0, 1fr));`"
                            >
                                <template x-for="(m, idx) in current.monthlyList" :key="'lbl-' + activeKey + '-' + m.key">
                                    <div
                                        @click.stop="toggleBarTap(idx)"
                                        class="text-center rnd-row-in cursor-pointer"
                                        :style="`animation-delay: ${Math.min(idx * 30, 280)}ms;`"
                                    >
                                        <span
                                            class="font-mono text-[10px] font-bold block truncate transition-colors duration-200"
                                            :class="hoveredIdx === idx ? 'text-[#172620] underline underline-offset-2' : 'text-stone-600'"
                                            x-text="(filterMode === 'range' && range === 12) ? m.short_label : m.label"
                                        ></span>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>

                    <!-- Indikator geser khusus mobile saat 12B -->
                    <div x-show="filterMode === 'range' && range === 12" class="sm:hidden flex items-center justify-end gap-1 text-[10px] text-stone-400 mt-1.5 pr-1">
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

                <!-- Toggle Per Karyawan / Per Work Order -->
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
                <template x-for="(row, idx) in current.topKaryawan" :key="'kar-' + activeKey + '-' + row.id">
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
                <template x-for="(row, idx) in current.topWorkOrders" :key="'wo-' + activeKey + '-' + row.id">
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