<?php

use App\Models\Karyawan;
use App\Models\WorkOrder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Pekerjaan R&D — E-ONE 1Souvenir')] class extends Component
{
    use WithPagination;

    public string $statusFilter = 'all';
    public string $search = '';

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
        session()->flash('success', "Pekerjaan {$workOrder->ticket_code} berhasil dibuat.");
    }

    public function confirmDelete(int $id): void
    {
        $wo = WorkOrder::findOrFail($id);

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

        $wo = WorkOrder::findOrFail($this->deletingId);

        if (! $this->canManage($wo)) {
            abort(403, 'Anda tidak memiliki izin menghapus pekerjaan ini.');
        }

        $code = $wo->ticket_code;
        $wo->delete();

        $this->reset(['showDeleteModal', 'deletingId', 'deletingCode', 'deletingName']);
        session()->flash('success', "Pekerjaan {$code} dihapus.");
    }

    public function with(): array
    {
        $workOrders = WorkOrder::with(['peminta', 'pic'])
            ->when($this->statusFilter !== 'all', function ($q) {
                if ($this->statusFilter === 'prototyping') {
                    return $q->whereIn('status', ['prototyping', 'approval', 'production', 'qc']);
                }

                return $q->where('status', $this->statusFilter);
            })
            ->when($this->search, function ($q) {
                $q->where(function ($sub) {
                    $sub->where('ticket_code', 'like', "%{$this->search}%")
                        ->orWhere('product_name', 'like', "%{$this->search}%")
                        ->orWhere('notes', 'like', "%{$this->search}%")
                        ->orWhereHas('peminta', fn ($k) => $k->where('name', 'like', "%{$this->search}%")->orWhere('inisial', 'like', "%{$this->search}%"))
                        ->orWhereHas('pic', fn ($k) => $k->where('name', 'like', "%{$this->search}%")->orWhere('inisial', 'like', "%{$this->search}%"));
                });
            })
            ->latest()
            ->paginate(9);

        $karyawanOptions = Karyawan::orderBy('name')
            ->get()
            ->map(fn ($k) => [
                'id' => $k->id,
                'inisial' => $k->inisial,
                'name' => $k->name,
                'label' => "{$k->name} ({$k->inisial})",
            ])
            ->values();

        return [
            'workOrders' => $workOrders,
            'karyawanOptions' => $karyawanOptions,
            'picOptions' => $karyawanOptions,
            'totalCount' => WorkOrder::count(),
            'pendingCount' => WorkOrder::where('status', 'draft')->count(),
            'progressCount' => WorkOrder::whereIn('status', ['prototyping', 'approval', 'production', 'qc'])->count(),
            'doneCount' => WorkOrder::where('status', 'completed')->count(),
            'cancelledCount' => WorkOrder::where('status', 'cancelled')->count(),
        ];
    }
};
?>

<div class="p-4 sm:p-6 max-w-7xl mx-auto space-y-5">
    <!-- Hero Banner -->
    <div class="relative rounded-2xl bg-gradient-to-br from-[#13201B] via-[#1B2E26] to-[#233B31] text-white px-6 py-5 overflow-hidden shadow-md border border-[#C89B54]/20 animate-card">
        <div class="absolute -top-16 -right-12 w-72 h-72 rounded-full bg-[#C89B54]/35 blur-3xl pointer-events-none animate-glow"></div>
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
    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3.5">
        <div class="bg-white border border-stone-200/90 rounded-2xl p-5 shadow-2xs animate-card card-hover">
            <span class="text-xs font-semibold text-stone-500 block">Total Pekerjaan</span>
            <p class="text-3xl font-extrabold tracking-tight text-stone-900 mt-2.5">{{ $totalCount }}</p>
        </div>

        <div class="bg-white border border-stone-200/90 rounded-2xl p-5 shadow-2xs animate-card delay-75 card-hover">
            <span class="text-xs font-semibold text-stone-500 block">Menunggu</span>
            <p class="text-3xl font-extrabold tracking-tight text-stone-900 mt-2.5">{{ $pendingCount }}</p>
        </div>

        <div class="bg-white border border-stone-200/90 rounded-2xl p-5 shadow-2xs animate-card delay-150 card-hover">
            <span class="text-xs font-semibold text-stone-500 block">Dikerjakan</span>
            <p class="text-3xl font-extrabold tracking-tight text-stone-900 mt-2.5">{{ $progressCount }}</p>
        </div>

        <div class="bg-white border border-stone-200/90 rounded-2xl p-5 shadow-2xs animate-card delay-225 card-hover">
            <span class="text-xs font-semibold text-stone-500 block">Selesai</span>
            <p class="text-3xl font-extrabold tracking-tight text-emerald-700 mt-2.5">{{ $doneCount }}</p>
        </div>

        <div class="col-span-2 sm:col-span-1 bg-white border border-red-200/80 rounded-2xl p-5 shadow-2xs animate-card delay-300 card-hover">
            <span class="text-xs font-semibold text-red-500 block">Dibatalkan</span>
            <p class="text-3xl font-extrabold tracking-tight text-red-600 mt-2.5">{{ $cancelledCount }}</p>
        </div>
    </div>

    <!-- Notifikasi Pojok Kanan Bawah -->
    @if (session('success'))
        @teleport('body')
            <div
                wire:key="flash-{{ md5(session('success') . microtime()) }}"
                x-data="{ show: true }"
                x-init="setTimeout(() => show = false, 3500)"
                x-show="show"
                x-transition:enter="transition ease-out duration-250"
                x-transition:enter-start="opacity-0 translate-y-4 scale-95"
                x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                x-transition:leave="transition ease-in duration-200"
                x-transition:leave-start="opacity-100 translate-y-0 scale-100"
                x-transition:leave-end="opacity-0 translate-y-3 scale-95"
                style="z-index: 9999;"
                class="fixed bottom-3 right-3 sm:bottom-4 sm:right-4 w-[calc(100%-1.5rem)] sm:w-auto sm:max-w-sm rounded-2xl bg-[#172620] text-white px-4 py-3 flex items-center justify-between gap-4 text-xs font-medium shadow-2xl border border-[#C89B54]/40"
            >
                <div class="flex items-center gap-2.5 min-w-0">
                    <span class="w-5 h-5 rounded-full bg-[#9EE2C4]/20 text-[#9EE2C4] flex items-center justify-center font-bold shrink-0">&#10003;</span>
                    <span class="leading-snug">{{ session('success') }}</span>
                </div>
                <button
                    type="button"
                    @click="show = false"
                    class="text-[#C89B54] hover:text-[#E5C185] font-bold uppercase text-[11px] px-1.5 py-0.5 cursor-pointer shrink-0"
                >
                    OK
                </button>
            </div>
        @endteleport
    @endif

    <!-- Filter & Pencarian -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 animate-card delay-150">
        <div class="inline-flex flex-wrap p-0.5 rounded-xl bg-stone-200/70 border border-stone-200 self-start">
            <button
                type="button"
                wire:click="setStatusFilter('all')"
                class="px-3 py-1.5 rounded-lg text-xs font-bold transition cursor-pointer {{ $statusFilter === 'all' ? 'bg-white text-[#172620] shadow-2xs' : 'text-stone-600' }}"
            >
                Semua
            </button>
            <button
                type="button"
                wire:click="setStatusFilter('draft')"
                class="px-3 py-1.5 rounded-lg text-xs font-bold transition cursor-pointer {{ $statusFilter === 'draft' ? 'bg-white text-[#172620] shadow-2xs' : 'text-stone-600' }}"
            >
                Menunggu
            </button>
            <button
                type="button"
                wire:click="setStatusFilter('prototyping')"
                class="px-3 py-1.5 rounded-lg text-xs font-bold transition cursor-pointer {{ $statusFilter === 'prototyping' ? 'bg-white text-[#172620] shadow-2xs' : 'text-stone-600' }}"
            >
                Dikerjakan
            </button>
            <button
                type="button"
                wire:click="setStatusFilter('completed')"
                class="px-3 py-1.5 rounded-lg text-xs font-bold transition cursor-pointer {{ $statusFilter === 'completed' ? 'bg-white text-[#172620] shadow-2xs' : 'text-stone-600' }}"
            >
                Selesai
            </button>
            <button
                type="button"
                wire:click="setStatusFilter('cancelled')"
                class="px-3 py-1.5 rounded-lg text-xs font-bold transition cursor-pointer {{ $statusFilter === 'cancelled' ? 'bg-white text-red-600 shadow-2xs' : 'text-stone-600' }}"
            >
                Dibatalkan
            </button>
        </div>

        <div class="relative w-full sm:w-72">
            <svg class="w-3.5 h-3.5 text-stone-400 absolute left-3 top-1/2 -translate-y-1/2" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
            </svg>
            <input
                wire:model.live.debounce.300ms="search"
                type="text"
                placeholder="Cari kode, pekerjaan, peminta, PIC..."
                class="w-full h-9 pl-9 pr-3 rounded-xl border border-stone-200 bg-white text-xs text-stone-900 placeholder:text-stone-400 focus:border-[#172620] outline-none"
            >
        </div>
    </div>

    <!-- Grid Kartu Pekerjaan -->
    <div
        id="grid-work-orders"
        wire:loading.class="opacity-50 pointer-events-none transition-opacity duration-200"
        wire:target="search, statusFilter, setStatusFilter, gotoPage, previousPage, nextPage"
        class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 animate-card delay-225"
    >
        @forelse ($workOrders as $wo)
            @php
                $badgeStyle = match ($wo->status) {
                    'prototyping', 'approval', 'production', 'qc' => 'bg-sky-50 text-sky-800 border-sky-200',
                    'completed' => 'bg-emerald-50 text-emerald-800 border-emerald-200',
                    'cancelled' => 'bg-red-50 text-red-800 border-red-200',
                    default => 'bg-amber-50 text-amber-800 border-amber-200',
                };
                $statusLabel = match ($wo->status) {
                    'prototyping' => 'Prototyping',
                    'approval' => 'Persetujuan',
                    'production' => 'Produksi',
                    'qc' => 'QC',
                    'completed' => 'Selesai',
                    'cancelled' => 'Dibatalkan',
                    default => 'Menunggu',
                };
            @endphp

            <div
                wire:key="wo-{{ $wo->id }}"
                data-card="true"
                data-id="{{ $wo->id }}"
                x-data="{ removing: false }"
                @animate-delete-wo.window="if (Number($event.detail.id) === {{ $wo->id }}) removing = true"
                @click="if (!removing) Livewire.navigate('{{ route('work-orders.show', $wo) }}')"
                :class="removing ? 'card-deleting' : 'card-hover'"
                class="group relative bg-white border border-stone-200/90 hover:border-[#13201B]/30 rounded-2xl p-5 flex flex-col justify-between space-y-4 shadow-2xs hover:shadow-md cursor-pointer"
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
                                <span class="text-stone-400 italic">Belum ditentukan</span>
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
            <div class="col-span-full bg-white border border-dashed border-stone-300 rounded-2xl p-10 text-center text-xs text-stone-500">
                Belum ada pekerjaan R&amp;D.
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
                    }, 220);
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
                                options: @js($karyawanOptions),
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
                                options: @js($picOptions ?? $karyawanOptions),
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
                    }, 220);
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
                            window.flipDelete('#grid-work-orders', 'animate-delete-wo', {{ (int) $deletingId }}, () => $wire.executeDelete());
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