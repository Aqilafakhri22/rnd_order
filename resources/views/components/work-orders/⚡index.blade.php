<?php

use App\Models\Karyawan;
use App\Models\WorkOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Pekerjaan R&D — E-ONE 1Souvenir')] class extends Component
{
    use WithPagination;

    #[Url(except: 'all')]
    public string $statusFilter = 'all';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: false)]
    public bool $onlyAttention = false;

    // Form Modal
    public bool $showModal = false;
    public ?int $editingId = null;

    public string $product_name = '';
    public string $description = '';
    public ?int $peminta_id = null;
    public ?int $pic_id = null;

    // Modal Konfirmasi Hapus
    public bool $showDeleteModal = false;
    public ?int $deletingId = null;
    public string $deletingCode = '';
    public string $deletingName = '';

    #[Computed]
    public function isAdmin(): bool
    {
        $user = Auth::user();

        return ($user?->role ?? null) === 'admin'
            || ($user && method_exists($user, 'isAdmin') && $user->isAdmin());
    }

    #[Computed]
    public function deadlineColumn(): ?string
    {
        foreach (['deadline', 'due_date', 'target_date'] as $col) {
            if (Schema::hasColumn('work_orders', $col)) {
                return $col;
            }
        }

        return null;
    }

    #[Computed]
    public function karyawanOptions()
    {
        return Karyawan::orderBy('name')
            ->get(['id', 'inisial', 'name'])
            ->map(fn ($k) => [
                'id' => $k->id,
                'inisial' => $k->inisial,
                'name' => $k->name,
                'label' => "{$k->name} ({$k->inisial})",
            ])
            ->values();
    }

    public function canManage(?WorkOrder $wo): bool
    {
        if (! $wo || ! Auth::check()) {
            return false;
        }

        return $this->isAdmin || (int) $wo->user_id === (int) Auth::id();
    }

    public function setStatusFilter(string $status): void
    {
        $this->statusFilter = $status;
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedOnlyAttention(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->reset(['statusFilter', 'search', 'onlyAttention']);
        $this->resetPage();
    }

    public function openCreateModal(): void
    {
        $this->resetValidation();
        $this->reset(['editingId', 'product_name', 'description', 'peminta_id', 'pic_id']);
        $this->showModal = true;
    }

    public function save(): void
    {
        $this->validate([
            'product_name' => 'required|string|max:200',
            'description' => 'nullable|string|max:2000',
            'peminta_id' => 'required|exists:tb_karyawan,id',
            'pic_id' => 'nullable|exists:tb_karyawan,id',
        ], [
            'product_name.required' => 'Nama pekerjaan wajib diisi.',
            'peminta_id.required' => 'Peminta pekerjaan wajib dipilih.',
        ]);

        $workOrder = DB::transaction(function () {
            $prefix = 'RND-' . date('Y') . '-';

            $lastCode = WorkOrder::where('ticket_code', 'like', "{$prefix}%")
                ->lockForUpdate()
                ->orderByDesc('ticket_code')
                ->value('ticket_code');

            $nextNum = $lastCode ? ((int) substr($lastCode, strlen($prefix))) + 1 : 1;
            $ticketCode = sprintf('%s%03d', $prefix, $nextNum);

            $peminta = Karyawan::find($this->peminta_id);

            $wo = WorkOrder::create([
                'ticket_code' => $ticketCode,
                'type' => 'rnd',
                'client_name' => $peminta?->name ?? 'Internal R&D',
                'product_name' => $this->product_name,
                'notes' => $this->description ?: null,
                'peminta_id' => $this->peminta_id,
                'pic_id' => $this->pic_id ?: null,
                'status' => 'draft',
                'user_id' => Auth::id(),
            ]);

            $pemintaName = $wo->peminta?->name ?? 'Tim';
            $picName = $wo->pic?->name ?? 'Belum ditentukan';

            $wo->logs()->create([
                'user_id' => Auth::id(),
                'action' => "Pekerjaan R&D [{$ticketCode}] dibuat: {$this->product_name}",
                'note' => "Peminta: {$pemintaName} • PIC: {$picName}",
            ]);

            return $wo;
        });

        $this->showModal = false;
        $this->dispatch('notify', message: "Pekerjaan {$workOrder->ticket_code} berhasil dibuat.");
    }

    public function confirmDelete(int $id): void
    {
        $wo = WorkOrder::visibleTo()->findOrFail($id);

        if (! $this->canManage($wo)) {
            abort(403, 'Anda hanya dapat menghapus pekerjaan yang Anda buat sendiri.');
        }

        $this->deletingId = $wo->id;
        $this->deletingCode = $wo->ticket_code;
        $this->deletingName = $wo->product_name;
        $this->showDeleteModal = true;
    }

    public function executeDelete(): void
    {
        if (! $this->deletingId) {
            return;
        }

        $wo = WorkOrder::visibleTo()->findOrFail($this->deletingId);

        if (! $this->canManage($wo)) {
            abort(403, 'Anda tidak memiliki izin menghapus pekerjaan ini.');
        }

        $code = $wo->ticket_code;
        $wo->delete();

        $this->reset(['showDeleteModal', 'deletingId', 'deletingCode', 'deletingName']);
        $this->dispatch('notify', message: "Pekerjaan {$code} dihapus.");
    }

    public function with(): array
    {
        $deadlineCol = $this->deadlineColumn;
        $todayWib = now('Asia/Jakarta')->startOfDay();
        $staleThreshold = now()->subDays(7);

        $workOrders = WorkOrder::visibleTo()
            ->with(['peminta', 'pic'])
            ->when($this->statusFilter !== 'all', function ($q) {
                if ($this->statusFilter === 'prototyping') {
                    return $q->whereIn('status', ['prototyping', 'production', 'qc']);
                }

                return $q->where('status', $this->statusFilter);
            })
            ->when($this->onlyAttention, function ($q) use ($deadlineCol, $todayWib, $staleThreshold) {
                $q->whereNotIn('status', ['completed', 'cancelled'])
                    ->where(function ($sub) use ($deadlineCol, $todayWib, $staleThreshold) {
                        $sub->whereNull('pic_id');
                        if ($deadlineCol) {
                            $sub->orWhereDate($deadlineCol, '<', $todayWib);
                        } else {
                            $sub->orWhere('updated_at', '<', $staleThreshold);
                        }
                    });
            })
            ->when(filled($this->search), function ($q) {
                $term = '%' . trim($this->search) . '%';
                $q->where(function ($sub) use ($term) {
                    $sub->where('ticket_code', 'like', $term)
                        ->orWhere('product_name', 'like', $term)
                        ->orWhere('notes', 'like', $term)
                        ->orWhereHas('peminta', fn ($k) => $k->where('name', 'like', $term)->orWhere('inisial', 'like', $term))
                        ->orWhereHas('pic', fn ($k) => $k->where('name', 'like', $term)->orWhere('inisial', 'like', $term));
                });
            })
            ->latest()
            ->paginate(9);

        $counts = WorkOrder::visibleTo()->selectRaw("
            COUNT(*) as total,
            SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) as pending,
            SUM(CASE WHEN status IN ('prototyping', 'production', 'qc') THEN 1 ELSE 0 END) as progress,
            SUM(CASE WHEN status = 'approval' THEN 1 ELSE 0 END) as review,
            SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as done,
            SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled
        ")->first();

        $attentionCount = WorkOrder::visibleTo()
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->where(function ($sub) use ($deadlineCol, $todayWib, $staleThreshold) {
                $sub->whereNull('pic_id');
                if ($deadlineCol) {
                    $sub->orWhereDate($deadlineCol, '<', $todayWib);
                } else {
                    $sub->orWhere('updated_at', '<', $staleThreshold);
                }
            })
            ->count();

        return [
            'workOrders' => $workOrders,
            'deadlineCol' => $deadlineCol,
            'todayWib' => $todayWib,
            'totalCount' => (int) ($counts->total ?? 0),
            'pendingCount' => (int) ($counts->pending ?? 0),
            'progressCount' => (int) ($counts->progress ?? 0),
            'reviewCount' => (int) ($counts->review ?? 0),
            'doneCount' => (int) ($counts->done ?? 0),
            'cancelledCount' => (int) ($counts->cancelled ?? 0),
            'attentionCount' => $attentionCount,
        ];
    }
};
?>

<div class="p-4 sm:p-6 pb-24 max-w-7xl mx-auto space-y-5">
    <!-- Hero Banner -->
    <div class="relative rounded-2xl bg-gradient-to-br from-[#13201B] via-[#1B2E26] to-[#233B31] text-white px-6 py-5 overflow-hidden shadow-md border border-[#C89B54]/20 animate-card">
        <div
            class="absolute -top-16 -right-12 w-72 h-72 rounded-full pointer-events-none opacity-45"
            style="background: radial-gradient(circle, rgba(200,155,84,0.55) 0%, transparent 70%);"
        ></div>
        <div
            class="absolute inset-0 opacity-15 pointer-events-none"
            style="background-image: radial-gradient(#C89B54 1px, transparent 1px); background-size: 18px 18px;"
        ></div>

        <div class="relative z-10 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
            <div>
                <span class="inline-flex items-center gap-2 px-2.5 py-0.5 rounded-full bg-white/10 border border-white/10 text-[10px] font-mono uppercase tracking-widest text-[#E5C185] font-semibold">
                    <span class="w-1.5 h-1.5 rounded-full bg-[#9EE2C4]"></span>
                    Studio R&amp;D {{ $this->isAdmin ? '• Mode Admin' : '' }}
                </span>
                <h1 class="text-lg sm:text-xl font-extrabold tracking-tight text-white mt-1">
                    Daftar Pekerjaan R&amp;D
                </h1>
            </div>

            <button
                type="button"
                wire:click="openCreateModal"
                class="h-10 px-4 rounded-xl bg-[#9EE2C4] hover:bg-[#b0ebd1] text-[#11241C] text-xs font-extrabold flex items-center gap-2 transition active:scale-95 shadow-lg shadow-black/20 self-start lg:self-auto cursor-pointer hover:-translate-y-0.5"
            >
                <span>+ Buat Pekerjaan R&amp;D</span>
            </button>
        </div>
    </div>

    <!-- Ringkasan Status -->
    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
        <button type="button" wire:click="setStatusFilter('all')" class="text-left bg-white border {{ $statusFilter === 'all' ? 'border-[#172620] ring-2 ring-[#172620]/10' : 'border-stone-200/90' }} rounded-2xl p-4 shadow-2xs animate-card card-hover cursor-pointer">
            <span class="text-[11px] font-semibold text-stone-500 block">Total</span>
            <p class="text-2xl font-extrabold tracking-tight text-stone-900 mt-1.5">{{ $totalCount }}</p>
        </button>

        <button type="button" wire:click="setStatusFilter('draft')" class="text-left bg-white border {{ $statusFilter === 'draft' ? 'border-amber-500 ring-2 ring-amber-500/15' : 'border-stone-200/90' }} rounded-2xl p-4 shadow-2xs animate-card delay-75 card-hover cursor-pointer">
            <span class="text-[11px] font-semibold text-stone-500 block">Belum Diambil</span>
            <p class="text-2xl font-extrabold tracking-tight text-amber-700 mt-1.5">{{ $pendingCount }}</p>
        </button>

        <button type="button" wire:click="setStatusFilter('prototyping')" class="text-left bg-white border {{ $statusFilter === 'prototyping' ? 'border-sky-500 ring-2 ring-sky-500/15' : 'border-stone-200/90' }} rounded-2xl p-4 shadow-2xs animate-card delay-150 card-hover cursor-pointer">
            <span class="text-[11px] font-semibold text-stone-500 block">Sedang Dikerjakan</span>
            <p class="text-2xl font-extrabold tracking-tight text-sky-700 mt-1.5">{{ $progressCount }}</p>
        </button>

        <button type="button" wire:click="setStatusFilter('approval')" class="text-left bg-white border {{ $statusFilter === 'approval' ? 'border-purple-500 ring-2 ring-purple-500/15' : 'border-stone-200/90' }} rounded-2xl p-4 shadow-2xs animate-card delay-225 card-hover cursor-pointer">
            <span class="text-[11px] font-semibold text-stone-500 block">Menunggu Review</span>
            <p class="text-2xl font-extrabold tracking-tight text-purple-700 mt-1.5">{{ $reviewCount }}</p>
        </button>

        <button type="button" wire:click="setStatusFilter('completed')" class="text-left bg-white border {{ $statusFilter === 'completed' ? 'border-emerald-600 ring-2 ring-emerald-600/15' : 'border-stone-200/90' }} rounded-2xl p-4 shadow-2xs animate-card delay-300 card-hover cursor-pointer">
            <span class="text-[11px] font-semibold text-stone-500 block">Selesai</span>
            <p class="text-2xl font-extrabold tracking-tight text-emerald-700 mt-1.5">{{ $doneCount }}</p>
        </button>

        <button type="button" wire:click="setStatusFilter('cancelled')" class="text-left bg-white border {{ $statusFilter === 'cancelled' ? 'border-red-500 ring-2 ring-red-500/15' : 'border-red-200/80' }} rounded-2xl p-4 shadow-2xs animate-card delay-300 card-hover cursor-pointer">
            <span class="text-[11px] font-semibold text-red-500 block">Dibatalkan</span>
            <p class="text-2xl font-extrabold tracking-tight text-red-600 mt-1.5">{{ $cancelledCount }}</p>
        </button>
    </div>

    <!-- Filter & Pencarian -->
    <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3 animate-card delay-150">
        <div class="flex flex-wrap items-center gap-2">
            <div class="inline-flex flex-wrap p-0.5 rounded-xl bg-stone-200/70 border border-stone-200">
                @php
                    $filterTabs = [
                        ['key' => 'all', 'label' => 'Semua', 'count' => $totalCount, 'activeClass' => 'bg-white text-[#172620] shadow-2xs'],
                        ['key' => 'draft', 'label' => 'Belum Diambil', 'count' => $pendingCount, 'activeClass' => 'bg-white text-[#172620] shadow-2xs'],
                        ['key' => 'prototyping', 'label' => 'Sedang Dikerjakan', 'count' => $progressCount, 'activeClass' => 'bg-white text-[#172620] shadow-2xs'],
                        ['key' => 'approval', 'label' => 'Menunggu Review', 'count' => $reviewCount, 'activeClass' => 'bg-white text-purple-800 shadow-2xs'],
                        ['key' => 'completed', 'label' => 'Selesai', 'count' => $doneCount, 'activeClass' => 'bg-white text-emerald-800 shadow-2xs'],
                        ['key' => 'cancelled', 'label' => 'Dibatalkan', 'count' => $cancelledCount, 'activeClass' => 'bg-white text-red-600 shadow-2xs'],
                    ];
                @endphp

                @foreach ($filterTabs as $tab)
                    <button
                        type="button"
                        wire:click="setStatusFilter('{{ $tab['key'] }}')"
                        class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg text-xs font-bold transition cursor-pointer {{ $statusFilter === $tab['key'] ? $tab['activeClass'] : 'text-stone-600 hover:text-stone-900' }}"
                    >
                        <span>{{ $tab['label'] }}</span>
                        <span class="px-1.5 py-0.2 rounded bg-stone-100 text-[10px] font-mono text-stone-600">{{ $tab['count'] }}</span>
                    </button>
                @endforeach
            </div>

            <!-- Filter Perlu Perhatian (Tanpa PIC / Lewat Tenggat) -->
            <button
                type="button"
                wire:click="$toggle('onlyAttention')"
                class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-bold border transition cursor-pointer {{ $onlyAttention ? 'bg-amber-600 text-white border-amber-600 shadow-2xs' : 'bg-amber-50/80 hover:bg-amber-100 text-amber-800 border-amber-200' }}"
                title="Tampilkan pekerjaan aktif yang belum memiliki PIC atau melewati tenggat"
            >
                <span class="w-1.5 h-1.5 rounded-full {{ $onlyAttention ? 'bg-white' : 'bg-amber-600 animate-pulse' }}"></span>
                <span>Perlu Perhatian</span>
                <span class="px-1.5 py-0.2 rounded font-mono text-[10px] {{ $onlyAttention ? 'bg-black/20 text-white' : 'bg-white text-amber-900' }}">
                    {{ $attentionCount }}
                </span>
            </button>
        </div>

        <div class="flex items-center gap-2 w-full lg:w-auto">
            <div class="relative flex-1 lg:w-72">
                <svg class="w-3.5 h-3.5 text-stone-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                </svg>
                <input
                    wire:model.live.debounce.300ms="search"
                    type="text"
                    placeholder="Cari kode, pekerjaan, peminta, PIC..."
                    class="w-full h-9 pl-9 pr-8 rounded-xl border border-stone-200 bg-white text-xs text-stone-900 placeholder:text-stone-400 focus:border-[#172620] outline-none"
                >
                @if (filled($search))
                    <button
                        type="button"
                        wire:click="$set('search', '')"
                        class="absolute right-2 top-1/2 -translate-y-1/2 w-5 h-5 rounded-md bg-stone-100 hover:bg-stone-200 text-stone-600 text-xs font-bold flex items-center justify-center cursor-pointer"
                        title="Hapus pencarian"
                    >
                        &times;
                    </button>
                @endif
            </div>

            @if ($statusFilter !== 'all' || filled($search) || $onlyAttention)
                <button
                    type="button"
                    wire:click="resetFilters"
                    class="h-9 px-3 rounded-xl border border-stone-200 bg-white hover:bg-stone-100 text-xs font-bold text-stone-700 shrink-0 cursor-pointer transition"
                >
                    Reset
                </button>
            @endif
        </div>
    </div>

    <!-- Grid Kartu Pekerjaan -->
    <div
        id="grid-work-orders"
        x-data="{ deletingId: null }"
        @animate-delete-wo.window="deletingId = Number($event.detail.id)"
        @animate-delete-wo-reset.window="deletingId = null"
        wire:ignore.self
        wire:loading.class="opacity-50 pointer-events-none transition-opacity duration-200"
        wire:target="search, statusFilter, setStatusFilter, onlyAttention, resetFilters, gotoPage, previousPage, nextPage"
        class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 animate-card delay-225"
    >
        @forelse ($workOrders as $wo)
            @php
                $badgeStyle = match ($wo->status) {
                    'prototyping', 'production', 'qc' => 'bg-sky-50 text-sky-800 border-sky-200',
                    'approval' => 'bg-purple-50 text-purple-800 border-purple-200',
                    'completed' => 'bg-emerald-50 text-emerald-800 border-emerald-200',
                    'cancelled' => 'bg-red-50 text-red-800 border-red-200',
                    default => 'bg-amber-50 text-amber-800 border-amber-200',
                };
                $statusLabel = match ($wo->status) {
                    'prototyping' => 'Sedang Dikerjakan',
                    'approval' => 'Menunggu Review',
                    'production' => 'Produksi',
                    'qc' => 'QC',
                    'completed' => 'Selesai',
                    'cancelled' => 'Dibatalkan',
                    default => 'Belum Diambil',
                };

                $isFinished = in_array($wo->status, ['completed', 'cancelled'], true);
                $hasNoPic = ! $isFinished && is_null($wo->pic_id);

                $rawDeadline = $deadlineCol ? $wo->{$deadlineCol} : null;
                $deadlineDate = $rawDeadline ? Carbon::parse($rawDeadline)->timezone('Asia/Jakarta')->startOfDay() : null;
                $isOverdue = ! $isFinished && $deadlineDate && $deadlineDate->lt($todayWib);
                $isDueSoon = ! $isFinished && $deadlineDate && ! $isOverdue && $deadlineDate->diffInDays($todayWib) <= 2;
                $isStale = ! $isFinished && ! $deadlineDate && $wo->updated_at && $wo->updated_at->lt(now()->subDays(7));

                $cardAlertBorder = $isOverdue
                    ? 'border-red-300/90 bg-red-50/15'
                    : ($hasNoPic ? 'border-amber-300/90 bg-amber-50/15' : 'border-stone-200/90 bg-white');
            @endphp

            <div
                wire:key="wo-{{ $wo->id }}"
                data-card="true"
                data-id="{{ $wo->id }}"
                @click="if (deletingId !== {{ $wo->id }}) Livewire.navigate('{{ route('work-orders.show', $wo) }}')"
                :class="deletingId === {{ $wo->id }} ? 'card-deleting' : 'card-hover'"
                class="group relative {{ $cardAlertBorder }} border hover:border-[#13201B]/30 rounded-2xl p-5 flex flex-col justify-between space-y-4 shadow-2xs hover:shadow-md cursor-pointer"
            >
                <div class="space-y-3">
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-mono text-[11px] font-bold text-[#9A6F26]">{{ $wo->ticket_code }}</span>
                        <span class="px-2 py-0.5 rounded-md text-[10px] font-bold border {{ $badgeStyle }}">
                            {{ $statusLabel }}
                        </span>
                    </div>

                    <div class="space-y-1.5">
                        <h3 class="text-sm font-extrabold text-stone-900 group-hover:text-[#13201B] leading-snug transition-colors">
                            {{ $wo->product_name }}
                        </h3>

                        @if ($wo->notes)
                            <p class="text-xs text-stone-500 line-clamp-2 leading-relaxed">
                                {{ $wo->notes }}
                            </p>
                        @endif
                    </div>

                    <!-- Indikator Visual Peringatan -->
                    @if ($isOverdue || $hasNoPic || $isDueSoon || $isStale)
                        <div class="flex flex-wrap items-center gap-1.5">
                            @if ($isOverdue)
                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-red-100 border border-red-200 text-[10px] font-bold text-red-800">
                                    <span>&#9888;</span>
                                    <span>Lewat Tenggat ({{ $deadlineDate->format('d M') }})</span>
                                </span>
                            @elseif ($isDueSoon)
                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-orange-100 border border-orange-200 text-[10px] font-bold text-orange-800">
                                    <span>Tenggat {{ $deadlineDate->isToday() ? 'Hari Ini' : $deadlineDate->format('d M') }}</span>
                                </span>
                            @endif

                            @if ($hasNoPic)
                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-amber-100 border border-amber-200 text-[10px] font-bold text-amber-800">
                                    <span class="w-1.5 h-1.5 rounded-full bg-amber-600"></span>
                                    <span>Tanpa PIC</span>
                                </span>
                            @endif

                            @if ($isStale)
                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-stone-100 border border-stone-200 text-[10px] font-semibold text-stone-600">
                                    <span>Belum di-update &gt;7 hari</span>
                                </span>
                            @endif
                        </div>
                    @endif

                    <div class="p-3 rounded-xl bg-stone-50 border border-stone-200/70 space-y-1.5 text-xs">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-stone-500">Peminta</span>
                            @if ($wo->peminta)
                                <span class="flex items-center gap-1.5 font-semibold text-stone-800">
                                    <span class="px-1.5 py-0.5 rounded bg-white border border-stone-200 font-mono text-[10px] font-bold text-stone-700">{{ $wo->peminta->inisial }}</span>
                                    <span>{{ $wo->peminta->name }}</span>
                                </span>
                            @else
                                <span class="text-stone-400">—</span>
                            @endif
                        </div>

                        <div class="flex items-center justify-between gap-2">
                            <span class="text-stone-500">PIC</span>
                            @if ($wo->pic)
                                <span class="flex items-center gap-1.5 font-semibold text-stone-800">
                                    <span class="px-1.5 py-0.5 rounded bg-amber-50 border border-amber-200/70 font-mono text-[10px] font-bold text-[#9A6F26]">{{ $wo->pic->inisial }}</span>
                                    <span>{{ $wo->pic->name }}</span>
                                </span>
                            @else
                                <span class="text-amber-700 font-semibold italic">Belum ditentukan</span>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="pt-3.5 border-t border-stone-100 flex items-center justify-between gap-2">
                    <span class="text-[11px] text-stone-400 font-mono">
                        {{ $wo->created_at->timezone('Asia/Jakarta')->format('d M Y • H:i') }} WIB
                    </span>

                    <div class="flex items-center gap-2">
                        @if ($this->canManage($wo))
                            <button
                                type="button"
                                @click.stop
                                wire:click.stop="confirmDelete({{ $wo->id }})"
                                class="relative z-10 inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg bg-red-50/70 hover:bg-red-100 border border-transparent hover:border-red-200 text-[11px] font-bold text-red-600 transition-all active:scale-95 cursor-pointer"
                                title="Hapus Pekerjaan"
                            >
                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                                </svg>
                                <span>Hapus</span>
                            </button>
                        @endif

                        <a
                            href="{{ route('work-orders.show', $wo) }}"
                            @click.stop
                            wire:navigate
                            class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-[#13201B] hover:bg-[#1E332B] text-[11px] font-bold text-white shadow-2xs transition-all active:scale-95"
                        >
                            <span>Detail</span>
                            <svg class="w-3.5 h-3.5 text-[#E5C185] group-hover:translate-x-0.5 transition-transform" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 4.5 21 12m0 0-7.5 7.5M21 12H3" />
                            </svg>
                        </a>
                    </div>
                </div>
            </div>
        @empty
            <div class="col-span-full bg-white border border-dashed border-stone-300 rounded-2xl p-10 text-center space-y-2.5">
                <p class="text-sm font-bold text-stone-800">Tidak ada pekerjaan R&amp;D yang cocok</p>
                <p class="text-xs text-stone-500">Coba ubah filter status atau kata kunci pencarian Anda.</p>
                @if ($statusFilter !== 'all' || filled($search) || $onlyAttention)
                    <div class="pt-1">
                        <button
                            type="button"
                            wire:click="resetFilters"
                            class="h-8 px-3.5 rounded-xl bg-[#172620] text-[#9EE2C4] text-xs font-bold cursor-pointer hover:bg-[#21362D] transition"
                        >
                            Reset Filter
                        </button>
                    </div>
                @endif
            </div>
        @endforelse
    </div>

    @if ($workOrders->hasPages())
        <div>{{ $workOrders->links() }}</div>
    @endif

    <!-- MODAL BUAT PEKERJAAN R&D -->
    @if ($showModal)
        @teleport('body')
        <div
            x-data="{
                closing: false,
                closeModal() {
                    if (this.closing) return;
                    this.closing = true;
                    setTimeout(() => {
                        $wire.set('showModal', false);
                    }, 180);
                }
            }"
            @keydown.escape.window="closeModal()"
            @click.self="closeModal()"
            :class="closing ? 'modal-backdrop-leave' : 'modal-backdrop-enter'"
            class="fixed inset-0 z-[100] flex items-center justify-center bg-stone-950/60 p-4 overflow-y-auto"
        >
            <div
                :class="closing ? 'modal-card-leave' : 'modal-card-enter'"
                class="bg-white border border-stone-200/90 rounded-3xl w-full max-w-xl shadow-[0_25px_65px_-15px_rgba(19,32,27,0.35)] overflow-visible my-auto"
            >
                <!-- Header Modal -->
                <div class="px-6 py-5 border-b border-stone-100 flex items-start justify-between gap-4 bg-gradient-to-r from-stone-50/90 via-white to-emerald-50/40 rounded-t-3xl">
                    <div class="flex items-center gap-3.5">
                        <div class="w-10 h-10 rounded-2xl bg-[#172620] text-[#9EE2C4] flex items-center justify-center shrink-0 shadow-sm">
                            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m21 7.5-9-5.25L3 7.5m18 0-9 5.25m9-5.25v9l-9 5.25M3 7.5l9 5.25M3 7.5v9l9 5.25m0-9v9" />
                            </svg>
                        </div>
                        <div>
                            <h3 class="text-base font-extrabold text-stone-900 tracking-tight">
                                Buat Pekerjaan R&amp;D
                            </h3>
                            <p class="text-xs text-stone-500 mt-0.5">
                                Tambahkan tugas riset, prototipe, atau pengembangan produk baru.
                            </p>
                        </div>
                    </div>

                    <button
                        type="button"
                        @click="closeModal()"
                        class="group w-8 h-8 rounded-xl border border-stone-200 bg-white text-stone-400 hover:text-stone-900 hover:border-stone-300 hover:bg-stone-50 active:scale-90 flex items-center justify-center transition-all duration-200 cursor-pointer shrink-0"
                        title="Tutup"
                    >
                        <svg class="w-4 h-4 transition-transform duration-300 group-hover:rotate-90" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <form wire:submit="save" class="p-6 space-y-5">
                    <!-- Nama Pekerjaan -->
                    <div>
                        <label class="block text-xs font-bold text-stone-800 mb-1.5">
                            Nama pekerjaan <span class="text-red-500">*</span>
                        </label>
                        <input
                            wire:model="product_name"
                            type="text"
                            placeholder="Contoh: Perbaikan desain miniatur excavator"
                            class="w-full h-10 px-3.5 rounded-xl border border-stone-300/90 bg-white text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 transition"
                        >
                        @error('product_name') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                    </div>

                    <!-- Keterangan -->
                    <div>
                        <label class="block text-xs font-bold text-stone-800 mb-1.5">
                            Keterangan <span class="text-stone-400 font-normal">(opsional)</span>
                        </label>
                        <textarea
                            wire:model="description"
                            rows="3"
                            placeholder="Jelaskan spesifikasi, target hasil, atau hal yang perlu dikerjakan..."
                            class="w-full p-3.5 rounded-xl border border-stone-300/90 bg-white text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 resize-none transition"
                        ></textarea>
                        @error('description') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                    </div>

                    <!-- Peminta & Penanggung Jawab -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <!-- Peminta Pekerjaan -->
                        <div
                            class="relative"
                            x-data="{
                                open: false,
                                search: '',
                                selectedId: @entangle('peminta_id'),
                                options: @js($this->karyawanOptions),
                                get selectedItem() {
                                    return this.options.find(o => Number(o.id) === Number(this.selectedId)) || null;
                                },
                                get filtered() {
                                    const q = this.search.trim().toLowerCase();
                                    if (!q) return this.options;
                                    return this.options.filter(o =>
                                        o.name.toLowerCase().includes(q) ||
                                        (o.inisial && o.inisial.toLowerCase().includes(q))
                                    );
                                },
                                choose(opt) {
                                    this.selectedId = opt.id;
                                    this.search = '';
                                    this.open = false;
                                }
                            }"
                            @click.outside="open = false"
                        >
                            <label class="block text-xs font-bold text-stone-800 mb-1.5">
                                Peminta pekerjaan <span class="text-red-500">*</span>
                            </label>

                            <button
                                type="button"
                                @click="open = !open; $nextTick(() => { if (open) $refs.reqSearch?.focus() })"
                                class="w-full h-10 px-3.5 rounded-xl border border-stone-300/90 bg-white text-xs text-left flex items-center justify-between gap-2 hover:border-stone-400 focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 outline-none transition cursor-pointer"
                            >
                                <template x-if="selectedItem">
                                    <span class="flex items-center gap-2 min-w-0">
                                        <span x-show="selectedItem.inisial" class="px-1.5 py-0.5 rounded-md bg-[#172620]/10 font-mono text-[10px] font-bold text-[#172620] shrink-0" x-text="selectedItem.inisial"></span>
                                        <span class="truncate font-semibold text-stone-900" x-text="selectedItem.name"></span>
                                    </span>
                                </template>
                                <template x-if="!selectedItem">
                                    <span class="text-stone-400 truncate">Pilih peminta...</span>
                                </template>

                                <svg class="w-4 h-4 text-stone-400 shrink-0 transition-transform duration-200" :class="open ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                                </svg>
                            </button>

                            <div
                                x-show="open"
                                x-transition:enter="transition ease-out duration-200"
                                x-transition:enter-start="opacity-0 -translate-y-1.5 scale-98"
                                x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                                x-transition:leave="transition ease-in duration-150"
                                x-transition:leave-start="opacity-100 translate-y-0 scale-100"
                                x-transition:leave-end="opacity-0 -translate-y-1.5 scale-98"
                                class="absolute left-0 right-0 top-full mt-1.5 bg-white border border-stone-200 rounded-2xl shadow-xl z-50 overflow-hidden"
                            >
                                <div class="p-2 border-b border-stone-100 bg-stone-50">
                                    <input
                                        x-ref="reqSearch"
                                        x-model="search"
                                        type="text"
                                        placeholder="Cari nama atau inisial..."
                                        class="w-full h-8 px-2.5 rounded-lg border border-stone-200 bg-white text-xs text-stone-900 placeholder:text-stone-400 focus:border-[#172620] outline-none"
                                    >
                                </div>

                                <ul class="max-h-44 overflow-y-auto divide-y divide-stone-50 text-xs">
                                    <template x-for="opt in filtered" :key="opt.id">
                                        <li>
                                            <button
                                                type="button"
                                                @click="choose(opt)"
                                                class="w-full px-3.5 py-2.5 text-left flex items-center justify-between gap-2 hover:bg-stone-100/80 transition cursor-pointer"
                                                :class="Number(selectedId) === Number(opt.id) ? 'bg-[#172620]/8 text-[#172620] font-bold' : 'text-stone-700'"
                                            >
                                                <div class="flex items-center gap-2 min-w-0">
                                                    <span x-show="opt.inisial" class="px-1.5 py-0.5 rounded bg-stone-100 font-mono text-[10px] font-bold text-stone-700 shrink-0" x-text="opt.inisial"></span>
                                                    <span class="truncate" x-text="opt.name"></span>
                                                </div>
                                                <span x-show="Number(selectedId) === Number(opt.id)" class="text-[#172620] font-bold shrink-0">&#10003;</span>
                                            </button>
                                        </li>
                                    </template>
                                    <li x-show="filtered.length === 0" class="px-3 py-4 text-center text-stone-400">
                                        Karyawan tidak ditemukan
                                    </li>
                                </ul>
                            </div>

                            @error('peminta_id') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                        </div>

                        <!-- Penanggung Jawab -->
                        <div
                            class="relative"
                            x-data="{
                                open: false,
                                search: '',
                                selectedId: @entangle('pic_id'),
                                options: @js($this->karyawanOptions),
                                get selectedItem() {
                                    return this.options.find(o => Number(o.id) === Number(this.selectedId)) || null;
                                },
                                get filtered() {
                                    const q = this.search.trim().toLowerCase();
                                    if (!q) return this.options;
                                    return this.options.filter(o =>
                                        o.name.toLowerCase().includes(q) ||
                                        (o.inisial && o.inisial.toLowerCase().includes(q))
                                    );
                                },
                                choose(opt) {
                                    this.selectedId = opt.id;
                                    this.search = '';
                                    this.open = false;
                                },
                                clear() {
                                    this.selectedId = null;
                                    this.search = '';
                                    this.open = false;
                                }
                            }"
                            @click.outside="open = false"
                        >
                            <label class="block text-xs font-bold text-stone-800 mb-1.5">
                                Penanggung jawab <span class="text-stone-400 font-normal">(opsional)</span>
                            </label>

                            <button
                                type="button"
                                @click="open = !open; $nextTick(() => { if (open) $refs.picSearch?.focus() })"
                                class="w-full h-10 px-3.5 rounded-xl border border-stone-300/90 bg-white text-xs text-left flex items-center justify-between gap-2 hover:border-stone-400 focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 outline-none transition cursor-pointer"
                            >
                                <template x-if="selectedItem">
                                    <span class="flex items-center gap-2 min-w-0">
                                        <span x-show="selectedItem.inisial" class="px-1.5 py-0.5 rounded-md bg-amber-50 border border-amber-200/70 font-mono text-[10px] font-bold text-[#9A6F26] shrink-0" x-text="selectedItem.inisial"></span>
                                        <span class="truncate font-semibold text-stone-900" x-text="selectedItem.name"></span>
                                    </span>
                                </template>
                                <template x-if="!selectedItem">
                                    <span class="text-stone-400 truncate">Pilih penanggung jawab...</span>
                                </template>

                                <svg class="w-4 h-4 text-stone-400 shrink-0 transition-transform duration-200" :class="open ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                                </svg>
                            </button>

                            <div
                                x-show="open"
                                x-transition:enter="transition ease-out duration-200"
                                x-transition:enter-start="opacity-0 -translate-y-1.5 scale-98"
                                x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                                x-transition:leave="transition ease-in duration-150"
                                x-transition:leave-start="opacity-100 translate-y-0 scale-100"
                                x-transition:leave-end="opacity-0 -translate-y-1.5 scale-98"
                                class="absolute left-0 right-0 top-full mt-1.5 bg-white border border-stone-200 rounded-2xl shadow-xl z-50 overflow-hidden"
                            >
                                <div class="p-2 border-b border-stone-100 bg-stone-50 flex items-center gap-1.5">
                                    <input
                                        x-ref="picSearch"
                                        x-model="search"
                                        type="text"
                                        placeholder="Cari PIC..."
                                        class="w-full h-8 px-2.5 rounded-lg border border-stone-200 bg-white text-xs text-stone-900 placeholder:text-stone-400 focus:border-[#172620] outline-none"
                                    >
                                    <button
                                        type="button"
                                        x-show="selectedId"
                                        @click="clear()"
                                        class="h-8 px-2 rounded-lg text-[11px] font-semibold text-stone-500 hover:bg-stone-200/70 cursor-pointer"
                                    >
                                        Reset
                                    </button>
                                </div>

                                <ul class="max-h-44 overflow-y-auto divide-y divide-stone-50 text-xs">
                                    <template x-for="opt in filtered" :key="opt.id">
                                        <li>
                                            <button
                                                type="button"
                                                @click="choose(opt)"
                                                class="w-full px-3.5 py-2.5 text-left flex items-center justify-between gap-2 hover:bg-stone-100/80 transition cursor-pointer"
                                                :class="Number(selectedId) === Number(opt.id) ? 'bg-[#172620]/8 text-[#172620] font-bold' : 'text-stone-700'"
                                            >
                                                <div class="flex items-center gap-2 min-w-0">
                                                    <span x-show="opt.inisial" class="px-1.5 py-0.5 rounded bg-stone-100 font-mono text-[10px] font-bold text-stone-700 shrink-0" x-text="opt.inisial"></span>
                                                    <span class="truncate" x-text="opt.name"></span>
                                                </div>
                                                <span x-show="Number(selectedId) === Number(opt.id)" class="text-[#172620] font-bold shrink-0">&#10003;</span>
                                            </button>
                                        </li>
                                    </template>
                                    <li x-show="filtered.length === 0" class="px-3 py-4 text-center text-stone-400">
                                        PIC tidak ditemukan
                                    </li>
                                </ul>
                            </div>

                            @error('pic_id') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <!-- Footer Modal -->
                    <div class="pt-4 flex items-center justify-end gap-2.5 border-t border-stone-100">
                        <button
                            type="button"
                            @click="closeModal()"
                            class="h-10 px-4 rounded-xl border border-stone-300 bg-white hover:bg-stone-50 active:scale-95 text-xs font-bold text-stone-700 transition cursor-pointer"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            wire:loading.attr="disabled"
                            class="h-10 px-5 rounded-xl bg-[#172620] hover:bg-[#21362D] active:scale-95 text-white text-xs font-bold flex items-center gap-2 shadow-sm transition cursor-pointer disabled:opacity-60"
                        >
                            <span wire:loading.remove wire:target="save">Simpan Pekerjaan</span>
                            <span wire:loading wire:target="save">Menyimpan...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
        @endteleport
    @endif

    <!-- MODAL KONFIRMASI HAPUS -->
    @if ($showDeleteModal)
        @teleport('body')
        <div
            x-data="{
                closing: false,
                closeDelete() {
                    if (this.closing) return;
                    this.closing = true;
                    setTimeout(() => {
                        $wire.set('showDeleteModal', false);
                    }, 180);
                }
            }"
            @keydown.escape.window="closeDelete()"
            @click.self="closeDelete()"
            :class="closing ? 'modal-backdrop-leave' : 'modal-backdrop-enter'"
            class="fixed inset-0 z-[100] flex items-center justify-center bg-stone-950/60 p-4 overflow-y-auto"
        >
            <div
                :class="closing ? 'modal-card-leave' : 'modal-card-enter'"
                class="bg-white border border-stone-200 rounded-3xl w-full max-w-sm shadow-2xl overflow-hidden my-auto"
            >
                <div class="p-6 text-center space-y-2.5">
                    <div class="w-11 h-11 rounded-2xl bg-red-50 border border-red-200/80 text-red-600 flex items-center justify-center mx-auto">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                        </svg>
                    </div>

                    <h3 class="text-base font-extrabold text-stone-900">Hapus Pekerjaan Ini?</h3>
                    <p class="text-xs text-stone-500 leading-relaxed">
                        <span class="font-mono font-bold text-stone-800">{{ $deletingCode }}</span> — {{ $deletingName }} akan dihapus permanen beserta seluruh riwayat lognya.
                    </p>
                </div>

                <div class="px-6 py-3.5 bg-stone-50 border-t border-stone-100 flex items-center justify-end gap-2">
                    <button
                        type="button"
                        @click="closeDelete()"
                        class="h-9 px-4 rounded-xl border border-stone-300 bg-white hover:bg-stone-50 active:scale-95 text-xs font-semibold text-stone-700 transition cursor-pointer"
                    >
                        Batal
                    </button>
                    <button
                        type="button"
                        @click="
                            closing = true;
                            window.flipDelete('#grid-work-orders', 'animate-delete-wo', {{ (int) $deletingId }}, async () => {
                                await $wire.executeDelete();
                                window.dispatchEvent(new CustomEvent('animate-delete-wo-reset'));
                            });
                        "
                        class="h-9 px-4 rounded-xl bg-red-600 hover:bg-red-700 active:scale-95 text-white text-xs font-semibold shadow-xs transition cursor-pointer"
                    >
                        Ya, Hapus
                    </button>
                </div>
            </div>
        </div>
        @endteleport
    @endif
</div>