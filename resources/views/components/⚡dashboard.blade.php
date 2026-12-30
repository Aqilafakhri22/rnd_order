<?php

use App\Models\Karyawan;
use App\Models\WorkOrder;
use App\Models\WorkOrderLog;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Ringkasan — E-ONE 1Souvenir')] class extends Component
{
    public function with(): array
    {
        $user = Auth::user();
        $isAdmin = ($user?->role ?? null) === 'admin'
            || ($user && method_exists($user, 'isAdmin') && $user->isAdmin());

        // Mapping status biar konsisten sama halaman Work Orders
        $statusGroups = [
            'pending' => ['pending', 'menunggu', 'draft'],
            'in_progress' => ['in_progress', 'progress', 'dikerjakan', 'prototyping', 'production', 'qc'],
            'completed' => ['completed', 'selesai', 'done'],
            'cancelled' => ['cancelled', 'batal', 'dibatalkan'],
        ];

        $baseQuery = fn () => WorkOrder::visibleTo();

        // Hitung per grup Work Order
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

        // Peta Beban Kerja PIC (Karyawan)
        $activeOrdersByPic = $baseQuery()
            ->whereNotNull('pic_id')
            ->whereNotIn('status', array_merge($statusGroups['completed'], $statusGroups['cancelled']))
            ->get(['id', 'pic_id', 'status'])
            ->groupBy('pic_id');

        $completedByPic = $baseQuery()
            ->whereNotNull('pic_id')
            ->whereIn('status', $statusGroups['completed'])
            ->selectRaw('pic_id, COUNT(*) as total')
            ->groupBy('pic_id')
            ->pluck('total', 'pic_id');

        $workloadMatrix = Karyawan::orderBy('name')
            ->get(['id', 'inisial', 'name'])
            ->map(function ($k) use ($activeOrdersByPic, $completedByPic, $statusGroups) {
                $tasks = $activeOrdersByPic->get($k->id, collect());
                $draft = $tasks->whereIn('status', $statusGroups['pending'])->count();
                $inProgress = $tasks->whereIn('status', $statusGroups['in_progress'])->count();
                $review = $tasks->where('status', 'approval')->count();
                $activeTotal = $tasks->count();

                return [
                    'id' => $k->id,
                    'name' => $k->name,
                    'inisial' => $k->inisial,
                    'draft' => $draft,
                    'in_progress' => $inProgress,
                    'review' => $review,
                    'active_total' => $activeTotal,
                    'completed_total' => (int) ($completedByPic[$k->id] ?? 0),
                ];
            })
            ->sortByDesc('active_total')
            ->values();

        $maxActiveLoad = max(1, (int) $workloadMatrix->max('active_total'));

        // Log Aktivitas Terbaru Tim R&D
        $visibleIds = $baseQuery()->pluck('id');
        $recentLogs = class_exists(WorkOrderLog::class)
            ? WorkOrderLog::with(['user', 'workOrder'])
                ->whereIn('work_order_id', $visibleIds)
                ->latest()
                ->take(5)
                ->get()
            : collect();

        // Ringkasan Company Support (mengikuti hak akses admin vs non-admin)
        $hasSupportTable = Schema::hasTable('support_tickets');
        $supportBase = fn () => DB::table('support_tickets')
            ->when(! $isAdmin, fn ($q) => $q->where('support_tickets.user_id', Auth::id()));

        $supportStats = [
            'total' => $hasSupportTable ? $supportBase()->count() : 0,
            'open' => $hasSupportTable ? $supportBase()->where('status', 'open')->count() : 0,
            'in_progress' => $hasSupportTable ? $supportBase()->where('status', 'in_progress')->count() : 0,
            'resolved' => $hasSupportTable ? $supportBase()->where('status', 'resolved')->count() : 0,
            'closed' => $hasSupportTable ? $supportBase()->where('status', 'closed')->count() : 0,
        ];

        $recentSupportTickets = $hasSupportTable
            ? $supportBase()
                ->leftJoin('users', 'support_tickets.user_id', '=', 'users.id')
                ->select('support_tickets.*', 'users.name as requester_name')
                ->orderByDesc('support_tickets.created_at')
                ->take(5)
                ->get()
            : collect();

        $supportUrl = Route::has('support.index') ? route('support.index') : url('/support');

        return [
            'user' => $user,
            'isAdmin' => $isAdmin,
            'activeNotes' => $activeCount,
            'unassignedNotes' => $unassignedCount,
            'inProgressNotes' => $progressCount,
            'completedCount' => $doneCount,
            'cancelledCount' => $cancelledCount,
            'totalActive' => $activeCount,
            'pipeline' => [
                ['label' => 'Belum Diambil', 'count' => $pendingCount, 'color' => 'bg-stone-400'],
                ['label' => 'Sedang Dikerjakan', 'count' => $progressCount, 'color' => 'bg-[#C89B54]'],
                ['label' => 'Menunggu Review', 'count' => $baseQuery()->where('status', 'approval')->count(), 'color' => 'bg-amber-500'],
                ['label' => 'Selesai', 'count' => $doneCount, 'color' => 'bg-[#172620]'],
                ['label' => 'Dibatalkan', 'count' => $cancelledCount, 'color' => 'bg-red-500'],
            ],
            'totalForBar' => $totalNotes,
            'recentNotes' => $baseQuery()->with(['peminta', 'pic'])->latest()->take(6)->get(),
            'workloadMatrix' => $workloadMatrix,
            'maxActiveLoad' => $maxActiveLoad,
            'recentLogs' => $recentLogs,
            'supportStats' => $supportStats,
            'recentSupportTickets' => $recentSupportTickets,
            'supportUrl' => $supportUrl,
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

        <a href="{{ route('work-orders.index', ['onlyAttention' => 1]) }}" wire:navigate class="animate-card delay-75 card-hover bg-white backdrop-blur-xs border border-stone-200/90 rounded-2xl p-5 flex items-start justify-between">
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

    <!-- Grid 2 Kolom: Catatan Terbaru & Status Catatan -->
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
                        $isProgress = in_array($note->status, ['in_progress', 'progress', 'dikerjakan', 'prototyping', 'production', 'qc']);
                        $isDone = in_array($note->status, ['completed', 'selesai', 'done']);
                        $isCancelled = in_array($note->status, ['cancelled', 'batal', 'dibatalkan']);
                        $isReview = $note->status === 'approval';

                        if ($isCancelled) {
                            $badgeStyle = 'bg-red-50 text-red-800 border-red-200';
                            $statusLabel = 'Dibatalkan';
                        } elseif ($isDone) {
                            $badgeStyle = 'bg-emerald-50 text-emerald-800 border-emerald-200';
                            $statusLabel = 'Selesai';
                        } elseif ($isReview) {
                            $badgeStyle = 'bg-purple-50 text-purple-800 border-purple-200';
                            $statusLabel = 'Review';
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

    <!-- Peta Beban Kerja PIC & Log Aktivitas Terbaru Tim R&D -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start animate-card delay-225">
        <!-- Peta Beban Kerja PIC (7 Kolom) -->
        <div class="lg:col-span-7 bg-white backdrop-blur-xs border border-stone-200/90 rounded-2xl p-5 sm:p-6 shadow-2xs space-y-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-stone-100 pb-3.5">
                <div>
                    <h2 class="text-sm font-extrabold text-stone-900">Peta Beban Kerja PIC (Karyawan)</h2>
                    <p class="text-[11px] text-stone-500 mt-0.5">
                        Distribusi proyek aktif yang sedang dipegang masing-masing personel saat ini.
                    </p>
                </div>
                <span class="px-2.5 py-1 rounded-lg bg-stone-100 font-mono text-[11px] font-bold text-stone-700 self-start sm:self-auto">
                    {{ $workloadMatrix->count() }} Personel
                </span>
            </div>

            @if ($workloadMatrix->isNotEmpty())
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 max-h-[340px] overflow-y-auto pr-1">
                    @foreach ($workloadMatrix as $person)
                        @php
                            $active = $person['active_total'];
                            $barPercent = round(($active / $maxActiveLoad) * 100);

                            if ($active >= 4) {
                                $loadBadge = ['label' => 'Padat', 'class' => 'bg-red-50 text-red-700 border-red-200', 'bar' => 'bg-red-500'];
                            } elseif ($active >= 2) {
                                $loadBadge = ['label' => 'Aktif', 'class' => 'bg-sky-50 text-sky-800 border-sky-200', 'bar' => 'bg-[#172620]'];
                            } elseif ($active === 1) {
                                $loadBadge = ['label' => 'Ringan', 'class' => 'bg-emerald-50 text-emerald-800 border-emerald-200', 'bar' => 'bg-emerald-600'];
                            } else {
                                $loadBadge = ['label' => 'Tersedia', 'class' => 'bg-stone-100 text-stone-500 border-stone-200', 'bar' => 'bg-stone-300'];
                            }
                        @endphp

                        <a
                            href="{{ route('work-orders.index', ['search' => $person['inisial'] ?: $person['name']]) }}"
                            wire:navigate
                            class="block p-3 rounded-xl border border-stone-200/80 hover:border-[#172620]/40 bg-stone-50/50 hover:bg-white transition group"
                        >
                            <div class="flex items-center justify-between gap-2">
                                <div class="flex items-center gap-2 min-w-0">
                                    <span class="w-7 h-7 rounded-lg bg-[#172620] text-[#E5C185] font-mono text-[10px] font-extrabold flex items-center justify-center shrink-0">
                                        {{ $person['inisial'] ?: mb_substr($person['name'], 0, 2) }}
                                    </span>
                                    <div class="min-w-0">
                                        <p class="text-xs font-bold text-stone-900 group-hover:text-[#172620] truncate">
                                            {{ $person['name'] }}
                                        </p>
                                        <p class="text-[10px] text-stone-500 truncate">
                                            @if ($active > 0)
                                                {{ $person['in_progress'] }} dikerjakan &middot; {{ $person['draft'] }} menunggu
                                            @else
                                                Kosong &middot; {{ $person['completed_total'] }} selesai
                                            @endif
                                        </p>
                                    </div>
                                </div>

                                <div class="flex items-center gap-1.5 shrink-0">
                                    <span class="px-1.5 py-0.5 rounded text-[9px] font-bold border {{ $loadBadge['class'] }}">
                                        {{ $loadBadge['label'] }}
                                    </span>
                                    <span class="font-mono text-xs font-extrabold text-stone-900 w-5 text-right">
                                        {{ $active }}
                                    </span>
                                </div>
                            </div>

                            <div class="w-full h-1.5 rounded-full bg-stone-200/80 overflow-hidden mt-2">
                                <div
                                    class="h-full rounded-full {{ $loadBadge['bar'] }} transition-all duration-300"
                                    style="width: {{ $active > 0 ? max(8, $barPercent) : 0 }}%;"
                                ></div>
                            </div>
                        </a>
                    @endforeach
                </div>
            @else
                <p class="text-xs text-stone-400 text-center py-6">Data karyawan belum tersedia.</p>
            @endif
        </div>

        <!-- Log Aktivitas Terbaru Tim R&D (5 Kolom) -->
        <div class="lg:col-span-5 bg-white backdrop-blur-xs border border-stone-200/90 rounded-2xl p-5 sm:p-6 shadow-2xs space-y-4">
            <div class="flex items-center justify-between border-b border-stone-100 pb-3.5">
                <div>
                    <h2 class="text-sm font-extrabold text-stone-900">Aktivitas Terbaru Tim R&amp;D</h2>
                    <p class="text-[11px] text-stone-500 mt-0.5">Jejak progres dan perubahan tiket terakhir</p>
                </div>
            </div>

            @if ($recentLogs->isNotEmpty())
                <div class="space-y-3 border-l-2 border-stone-200 ml-2 pl-4">
                    @foreach ($recentLogs as $log)
                        <div class="relative">
                            <span class="w-2.5 h-2.5 rounded-full bg-[#C89B54] ring-4 ring-white absolute -left-[21px] top-1"></span>
                            @if ($log->workOrder)
                                <a
                                    href="{{ route('work-orders.show', $log->workOrder) }}"
                                    wire:navigate
                                    class="font-mono text-[10px] font-bold text-[#9A6F26] hover:underline block truncate"
                                >
                                    {{ $log->workOrder->ticket_code }} &bull; {{ $log->workOrder->product_name }}
                                </a>
                            @endif
                            <p class="text-xs font-semibold text-stone-900 mt-0.5">{{ $log->action }}</p>
                            @if ($log->note)
                                <p class="text-[11px] text-stone-600 line-clamp-1 mt-0.5">{{ $log->note }}</p>
                            @endif
                            <p class="text-[10px] text-stone-400 mt-0.5">
                                {{ $log->user?->name ?? 'Tim' }} &middot; {{ $log->created_at?->timezone('Asia/Jakarta')->diffForHumans() }}
                            </p>
                        </div>
                    @endforeach
                </div>
            @else
                <p class="text-xs text-stone-400 text-center py-6">Belum ada aktivitas tercatat.</p>
            @endif
        </div>
    </div>

    <!-- Ringkasan Company Support -->
    <div class="bg-white backdrop-blur-xs border border-stone-200/90 rounded-2xl shadow-2xs overflow-hidden animate-card delay-225">
        <div class="px-5 sm:px-6 py-4 border-b border-stone-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <div class="w-9 h-9 rounded-xl bg-[#172620] text-[#E5C185] flex items-center justify-center shrink-0">
                    <svg class="w-4.5 h-4.5" fill="none" viewBox="0 0 24 24" stroke-width="1.9" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9.879 7.519c1.171-1.025 3.071-1.025 4.242 0 1.172 1.025 1.172 2.687 0 3.712-.203.179-.43.326-.67.442-.745.361-1.45.999-1.45 1.827v.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 5.25h.008v.008H12v-.008Z" />
                    </svg>
                </div>
                <div>
                    <h2 class="text-sm sm:text-base font-extrabold text-stone-900">
                        Ringkasan Company Support
                    </h2>
                    <p class="text-[11px] text-stone-500">
                        {{ $isAdmin ? 'Pantauan tiket bantuan & kendala teknis seluruh tim.' : 'Status laporan kendala & tiket bantuan yang Anda ajukan.' }}
                    </p>
                </div>
            </div>

            <a href="{{ $supportUrl }}" wire:navigate class="h-9 px-3.5 rounded-xl bg-[#172620] hover:bg-[#21362D] text-white text-xs font-bold inline-flex items-center gap-1.5 transition active:scale-95 self-start sm:self-auto shrink-0">
                <span>Buka Company Support</span>
                <span class="text-[#E5C185]">&rarr;</span>
            </a>
        </div>

        <div class="p-5 sm:p-6 space-y-5">
            <!-- 5 Mini Kartu Statistik Support -->
            <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3">
                <a href="{{ $supportUrl }}" wire:navigate class="p-3.5 rounded-xl bg-stone-50/80 hover:bg-stone-100/80 border border-stone-200/80 transition">
                    <span class="text-[11px] font-semibold text-stone-500 block">Total Tiket</span>
                    <p class="text-xl font-extrabold text-stone-900 mt-1">{{ $supportStats['total'] }}</p>
                </a>

                <a href="{{ $supportUrl }}" wire:navigate class="p-3.5 rounded-xl bg-amber-50/60 hover:bg-amber-50 border border-amber-200/80 transition">
                    <span class="text-[11px] font-semibold text-amber-800 block">Menunggu</span>
                    <p class="text-xl font-extrabold text-amber-700 mt-1">{{ $supportStats['open'] }}</p>
                </a>

                <a href="{{ $supportUrl }}" wire:navigate class="p-3.5 rounded-xl bg-sky-50/60 hover:bg-sky-50 border border-sky-200/80 transition">
                    <span class="text-[11px] font-semibold text-sky-800 block">Diproses</span>
                    <p class="text-xl font-extrabold text-sky-700 mt-1">{{ $supportStats['in_progress'] }}</p>
                </a>

                <a href="{{ $supportUrl }}" wire:navigate class="p-3.5 rounded-xl bg-emerald-50/60 hover:bg-emerald-50 border border-emerald-200/80 transition">
                    <span class="text-[11px] font-semibold text-emerald-800 block">Selesai</span>
                    <p class="text-xl font-extrabold text-emerald-700 mt-1">{{ $supportStats['resolved'] }}</p>
                </a>

                <a href="{{ $supportUrl }}" wire:navigate class="p-3.5 rounded-xl bg-red-50/60 hover:bg-red-50 border border-red-200/80 transition col-span-2 sm:col-span-1">
                    <span class="text-[11px] font-semibold text-red-700 block">Dibatalkan</span>
                    <p class="text-xl font-extrabold text-red-600 mt-1">{{ $supportStats['closed'] }}</p>
                </a>
            </div>

            <!-- Daftar Tiket Support Terbaru -->
            <div class="rounded-xl border border-stone-200/80 overflow-hidden divide-y divide-stone-100">
                @forelse ($recentSupportTickets as $st)
                    @php
                        $stBadge = match ($st->status) {
                            'in_progress' => 'bg-sky-50 text-sky-800 border-sky-200',
                            'resolved' => 'bg-emerald-50 text-emerald-800 border-emerald-200',
                            'closed' => 'bg-red-50 text-red-700 border-red-200',
                            default => 'bg-amber-50 text-amber-800 border-amber-200',
                        };
                        $stLabel = match ($st->status) {
                            'in_progress' => 'Diproses',
                            'resolved' => 'Selesai',
                            'closed' => 'Dibatalkan',
                            default => 'Menunggu',
                        };
                    @endphp
                    <a href="{{ $supportUrl }}" wire:navigate class="px-4 py-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 hover:bg-stone-50/90 transition group">
                        <div class="flex items-center gap-3 min-w-0">
                            <span class="font-mono text-[11px] font-bold px-2 py-0.5 rounded-md bg-amber-50 text-[#9A6F26] border border-amber-200/70 shrink-0">
                                {{ $st->ticket_code }}
                            </span>
                            <div class="min-w-0">
                                <p class="text-xs sm:text-sm font-bold text-stone-900 truncate group-hover:text-[#172620]">
                                    {{ $st->subject }}
                                </p>
                                <p class="text-[11px] text-stone-500 truncate mt-0.5">
                                    @if ($isAdmin)
                                        Pelapor: <strong class="font-semibold text-stone-700">{{ $st->requester_name ?? 'User' }}</strong> &middot;
                                    @endif
                                    {{ \Illuminate\Support\Str::limit($st->message, 80) }}
                                </p>
                            </div>
                        </div>

                        <div class="flex items-center gap-2 shrink-0">
                            @if ($st->priority === 'mendesak')
                                <span class="px-2 py-0.5 rounded-md text-[10px] font-bold bg-red-50 text-red-700 border border-red-200">
                                    Mendesak
                                </span>
                            @endif
                            <span class="text-[11px] font-mono text-stone-400">
                                {{ \Carbon\Carbon::parse($st->created_at)->timezone('Asia/Jakarta')->format('d M • H:i') }} WIB
                            </span>
                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-lg text-[11px] font-semibold border {{ $stBadge }}">
                                {{ $stLabel }}
                            </span>
                        </div>
                    </a>
                @empty
                    <div class="px-4 py-8 text-center text-xs text-stone-500">
                        Belum ada tiket bantuan. <a href="{{ $supportUrl }}" wire:navigate class="text-[#172620] font-bold underline">Buat tiket bantuan</a>.
                    </div>
                @endforelse
            </div>
        </div>
    </div>

    <!-- Widget Laporan Keuangan R&D (Lebar Penuh) -->
    <div class="w-full">
        <livewire:budgets.budget-report :is-widget="true" :months-range="6" />
    </div>
</div>