<?php

use App\Models\WorkOrder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Ringkasan — E-ONE 1Souvenir')] class extends Component
{
    public function with(): array
    {
        // Mapping status biar konsisten sama halaman Work Orders
        $statusGroups = [
            'pending' => ['pending', 'menunggu', 'draft'],
            'in_progress' => ['in_progress', 'progress', 'dikerjakan', 'prototyping'],
            'completed' => ['completed', 'selesai', 'done'],
            'cancelled' => ['cancelled', 'batal', 'dibatalkan'],
        ];

        $baseQuery = fn () => WorkOrder::visibleTo();

        // Hitung per grup
        $pendingCount = $baseQuery()->whereIn('status', $statusGroups['pending'])->count();
        $progressCount = $baseQuery()->whereIn('status', $statusGroups['in_progress'])->count();
        $doneCount = $baseQuery()->whereIn('status', $statusGroups['completed'])->count();
        $cancelledCount = $baseQuery()->whereIn('status', $statusGroups['cancelled'])->count();
        $unassignedCount = $baseQuery()->whereIn('status', $statusGroups['pending'])->whereNull('pic_id')->count();

        // Total aktif = yang belum selesai/batal
        $activeCount = $baseQuery()
            ->whereNotIn('status', array_merge($statusGroups['completed'], $statusGroups['cancelled']))
            ->count();

        // Total data buat persentase bar chart
        $totalNotes = max(1, $baseQuery()->count());

        return [
            'user' => Auth::user(),
            'activeNotes' => $activeCount,
            'unassignedNotes' => $unassignedCount,
            'inProgressNotes' => $progressCount,
            'completedCount' => $doneCount,
            'cancelledCount' => $cancelledCount,
            'totalActive' => $activeCount,
            'pipeline' => [
                ['label' => 'Belum Diambil', 'count' => $unassignedCount, 'color' => 'bg-stone-400'],
                ['label' => 'Sedang Dikerjakan', 'count' => $progressCount, 'color' => 'bg-[#C89B54]'],
                ['label' => 'Menunggu Review', 'count' => $baseQuery()->where('status', 'approval')->count(), 'color' => 'bg-amber-500'],
                ['label' => 'Selesai', 'count' => $doneCount, 'color' => 'bg-[#172620]'],
                ['label' => 'Dibatalkan', 'count' => $cancelledCount, 'color' => 'bg-red-500'],
            ],
            'totalForBar' => $totalNotes,
            'recentNotes' => $baseQuery()->with(['peminta', 'pic'])->latest()->take(6)->get(),
        ];
    }
};
?>

<div class="p-6 sm:p-8 max-w-7xl mx-auto space-y-6">
    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 animate-card">
        <div>
            <h1 class="text-2xl font-extrabold tracking-tight text-stone-900">
                Halo, {{ $user->name }}
            </h1>
            <p class="text-xs text-stone-500 mt-0.5">
                Ringkasan catatan pekerjaan &amp; tugas internal tim.
            </p>
        </div>

        <a href="{{ route('work-orders.index') }}" wire:navigate class="h-10 px-4 rounded-xl bg-[#172620] hover:bg-[#21362D] text-white text-xs font-semibold inline-flex items-center gap-2 transition-all duration-200 hover:-translate-y-0.5 shadow-xs self-start sm:self-auto">
            <span>Kelola Catatan</span>
            <span class="text-[#C89B54]">&rarr;</span>
        </a>
    </div>

    <!-- 5 Kartu Metrik (Staggered Animation + Hover Lift) -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-4">
        <a href="{{ route('work-orders.index') }}" wire:navigate class="animate-card card-hover bg-white backdrop-blur-xs border border-stone-200/90 rounded-2xl p-5 flex items-start justify-between">
            <div>
                <span class="text-xs font-semibold text-stone-500 block">Catatan Aktif</span>
                <p class="text-3xl font-extrabold tracking-tight text-stone-900 mt-2.5">{{ $activeNotes }}</p>
            </div>
            <div class="w-10 h-10 rounded-xl bg-[#C89B54]/15 text-[#8C6628] flex items-center justify-center shrink-0">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M16.862 4.487 18.55 2.8a1.875 1.875 0 1 1 2.652 2.652L10.582 16.07a4.5 4.5 0 0 1-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 0 1 1.13-1.897l8.932-8.931Z" />
                </svg>
            </div>
        </a>

        <a href="{{ route('work-orders.index') }}" wire:navigate class="animate-card delay-75 card-hover bg-white backdrop-blur-xs border border-stone-200/90 rounded-2xl p-5 flex items-start justify-between">
            <div>
                <span class="text-xs font-semibold text-stone-500 block">Belum Diambil</span>
                <p class="text-3xl font-extrabold tracking-tight text-stone-900 mt-2.5">{{ $unassignedNotes }}</p>
            </div>
            <div class="w-10 h-10 rounded-xl bg-amber-500/15 text-amber-700 flex items-center justify-center shrink-0">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v6h4.5m4.5 0a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                </svg>
            </div>
        </a>

        <a href="{{ route('work-orders.index') }}" wire:navigate class="animate-card delay-150 card-hover bg-white backdrop-blur-xs border border-stone-200/90 rounded-2xl p-5 flex items-start justify-between">
            <div>
                <span class="text-xs font-semibold text-stone-500 block">Sedang Berjalan</span>
                <p class="text-3xl font-extrabold tracking-tight text-stone-900 mt-2.5">{{ $inProgressNotes }}</p>
            </div>
            <div class="w-10 h-10 rounded-xl bg-emerald-700/12 text-emerald-800 flex items-center justify-center shrink-0">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 12h16.5m-16.5 3.75h16.5M3.75 19.5h16.5M5.625 4.5h12.75a1.875 1.875 0 0 1 0 3.75H5.625a1.875 1.875 0 0 1 0-3.75Z" />
                </svg>
            </div>
        </a>

        <a href="{{ route('work-orders.index') }}" wire:navigate class="animate-card delay-225 card-hover bg-[#172620] text-white border border-transparent rounded-2xl p-5 flex items-start justify-between shadow-xs relative overflow-hidden">
            <div class="absolute -top-8 -right-8 w-24 h-24 rounded-full bg-[#C89B54]/25 blur-2xl pointer-events-none animate-glow"></div>
            <div class="relative z-10">
                <span class="text-xs font-medium text-[#A8B5AF] block">Tugas Selesai</span>
                <p class="text-3xl font-extrabold tracking-tight text-white mt-2.5">{{ $completedCount }}</p>
            </div>
            <div class="relative z-10 w-10 h-10 rounded-xl bg-[#C89B54]/20 text-[#C89B54] flex items-center justify-center shrink-0">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                </svg>
            </div>
        </a>

        <!-- Card Dibatalkan -->
        <a href="{{ route('work-orders.index') }}" wire:navigate class="animate-card delay-300 card-hover bg-white backdrop-blur-xs border border-red-200/90 rounded-2xl p-5 flex items-start justify-between">
            <div>
                <span class="text-xs font-semibold text-red-500 block">Dibatalkan</span>
                <p class="text-3xl font-extrabold tracking-tight text-red-700 mt-2.5">{{ $cancelledCount }}</p>
            </div>
            <div class="w-10 h-10 rounded-xl bg-red-500/15 text-red-700 flex items-center justify-center shrink-0">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m9.75 9.75 4.5 4.5m0-4.5-4.5 4.5M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                </svg>
            </div>
        </a>
    </div>

    <!-- Grid 2 Kolom -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
        <!-- Kiri: Daftar Catatan Terbaru -->
        <div class="lg:col-span-8 bg-white backdrop-blur-xs border border-stone-200/90 rounded-2xl overflow-hidden shadow-2xs animate-card delay-150">
            <div class="px-6 py-4 border-b border-stone-200/80 flex items-center justify-between">
                <h2 class="text-sm font-bold text-stone-900">Catatan Pekerjaan Terbaru</h2>
                <a href="{{ route('work-orders.index') }}" wire:navigate class="text-xs font-semibold text-[#172620] hover:underline underline-offset-4">
                    Semua catatan &rarr;
                </a>
            </div>

            <div class="divide-y divide-stone-100">
                @forelse ($recentNotes as $note)
                    @php
                        $isProgress = in_array($note->status, ['in_progress', 'progress', 'dikerjakan', 'prototyping']);
                        $isDone = in_array($note->status, ['completed', 'selesai', 'done']);
                        $isCancelled = in_array($note->status, ['cancelled', 'batal', 'dibatalkan']);

                        if ($isCancelled) {
                            $badgeStyle = 'bg-red-50 text-red-800 border-red-200';
                            $statusLabel = 'Dibatalkan';
                        } elseif ($isDone) {
                            $badgeStyle = 'bg-emerald-50 text-emerald-800 border-emerald-200';
                            $statusLabel = 'Selesai';
                        } elseif ($isProgress) {
                            $badgeStyle = 'bg-sky-50 text-sky-800 border-sky-200';
                            $statusLabel = 'Dikerjakan';
                        } else {
                            $badgeStyle = 'bg-amber-50 text-amber-800 border-amber-200';
                            $statusLabel = 'Menunggu';
                        }
                    @endphp

                    <a href="{{ route('work-orders.show', $note) }}" wire:navigate class="px-6 py-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 hover:bg-stone-50/90 transition-all duration-200 hover:pl-7 group">
                        <div class="flex items-center gap-3.5 min-w-0">
                            <span class="font-mono text-xs font-semibold px-2.5 py-1 rounded-lg bg-stone-100 group-hover:bg-[#172620] group-hover:text-white transition-colors text-stone-800 shrink-0">
                                {{ $note->ticket_code }}
                            </span>
                            <div class="min-w-0">
                                <p class="text-sm font-bold text-stone-900 truncate">
                                    {{ $note->product_name }}
                                </p>
                                <p class="text-xs text-stone-500 truncate mt-0.5">
                                    Peminta: {{ $note->peminta?->name ?? ($note->client_name ?: '—') }}
                                    @if ($note->pic)
                                        &middot; PIC: {{ $note->pic->name }} ({{ $note->pic->inisial }})
                                    @endif
                                </p>
                            </div>
                        </div>

                        <div class="flex items-center gap-2.5 shrink-0">
                            <span class="text-[11px] font-mono text-stone-400">
                                {{ $note->created_at?->timezone('Asia/Jakarta')->format('d M • H:i') }} WIB
                            </span>
                            <span class="inline-flex items-center px-2.5 py-1 rounded-lg text-[11px] font-semibold border {{ $badgeStyle }}">
                                {{ $statusLabel }}
                            </span>
                        </div>
                    </a>
                @empty
                    <div class="px-6 py-12 text-center text-sm text-stone-500">
                        Belum ada catatan pekerjaan. <a href="{{ route('work-orders.index') }}" wire:navigate class="text-[#172620] font-semibold underline">Buat catatan pertama</a>.
                    </div>
                @endforelse
            </div>
        </div>

        <!-- Kanan: Ringkasan Status Catatan -->
        <div class="lg:col-span-4 bg-white backdrop-blur-xs border border-stone-200/90 rounded-2xl p-6 space-y-5 shadow-2xs animate-card delay-225">
            <div class="flex items-center justify-between">
                <h2 class="text-sm font-bold text-stone-900">Status Catatan</h2>
                <span class="font-mono text-xs font-semibold px-2 py-0.5 rounded-md bg-stone-100 text-stone-700">
                    {{ $totalActive }} Aktif
                </span>
            </div>

            <div class="space-y-4">
                @foreach ($pipeline as $stage)
                    @php $pct = min(100, round(($stage['count'] / $totalForBar) * 100)); @endphp
                    <div class="space-y-1.5">
                        <div class="flex items-center justify-between text-xs">
                            <span class="font-medium text-stone-700">{{ $stage['label'] }}</span>
                            <span class="font-mono font-bold text-stone-900">{{ $stage['count'] }}</span>
                        </div>
                        <div class="h-2 w-full rounded-full bg-stone-100 overflow-hidden">
                            <div class="h-full rounded-full {{ $stage['color'] }} transition-all duration-700 ease-out" style="width: {{ $pct }}%"></div>
                        </div>
                    </div>
                @endforeach
            </div>

            <div class="pt-4 border-t border-stone-100">
                <a href="{{ route('work-orders.index') }}" wire:navigate class="w-full h-9 rounded-xl border border-stone-200 hover:border-[#172620] bg-stone-50/70 hover:bg-white text-xs font-semibold text-stone-800 flex items-center justify-center gap-1.5 transition-all duration-200 hover:-translate-y-0.5">
                    <span>+ Tambah Catatan Kerja</span>
                </a>
            </div>
        </div>
    </div>

    <!-- Widget Laporan Keuangan R&D (Lebar Penuh) -->
    <div class="w-full">
        <livewire:budgets.budget-report :is-widget="true" :months-range="6" />
    </div>
</div>