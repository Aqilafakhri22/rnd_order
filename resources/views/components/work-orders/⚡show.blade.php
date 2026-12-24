<?php

use App\Models\Budget;
use App\Models\WorkOrder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Title('Detail Catatan — E-ONE 1Souvenir')] class extends Component
{
    use WithFileUploads;

    public WorkOrder $workOrder;

    // Upload Gambar / Lampiran
    #[Validate('required|image|mimes:jpg,jpeg,png,webp|max:4096')]
    public $designFile;

    #[Validate('nullable|string|max:150')]
    public string $caption = '';

    // Update Status & Catatan Progres
    #[Validate('required|in:draft,prototyping,approval,completed,cancelled')]
    public string $newStatus = '';

    #[Validate('nullable|string|max:500')]
    public string $logNote = '';

    #[Computed]
    public function isAdmin(): bool
    {
        $user = Auth::user();

        return ($user?->role ?? null) === 'admin'
            || ($user && method_exists($user, 'isAdmin') && $user->isAdmin());
    }

    #[Computed]
    public function canManage(): bool
    {
        if (! Auth::check()) {
            return false;
        }

        return $this->isAdmin || (int) $this->workOrder->user_id === (int) Auth::id();
    }

    public function mount(WorkOrder $workOrder): void
    {
        if (! $workOrder->isAccessibleBy()) {
            abort(403, 'Anda tidak memiliki akses ke catatan pekerjaan ini.');
        }

        $this->workOrder = $workOrder->load([
            'peminta',
            'pic',
            'user',
            'attachments' => fn ($q) => $q->with('user')->latest(),
            'logs' => fn ($q) => $q->with('user')->latest(),
        ]);

        $this->newStatus = $workOrder->status;
    }

    public function uploadDesign(): void
    {
        if (! $this->canManage) {
            abort(403, 'Anda tidak memiliki izin mengunggah lampiran pada pekerjaan ini.');
        }

        $this->validateOnly('designFile');
        $this->validateOnly('caption');

        $path = $this->designFile->store('designs', 'public');
        $originalName = $this->designFile->getClientOriginalName();

        $this->workOrder->attachments()->create([
            'user_id' => Auth::id(),
            'file_name' => $originalName,
            'file_path' => $path,
            'caption' => $this->caption ?: null,
        ]);

        $this->workOrder->logs()->create([
            'user_id' => Auth::id(),
            'action' => 'Mengunggah lampiran / referensi',
            'note' => $this->caption ?: $originalName,
        ]);

        $this->reset(['designFile', 'caption']);
        $this->refreshRelations();
        session()->flash('success', 'Lampiran berhasil diunggah.');
    }

    public function deleteAttachment(int $id): void
    {
        if (! $this->canManage) {
            abort(403, 'Anda tidak memiliki izin menghapus lampiran pada pekerjaan ini.');
        }

        $attachment = $this->workOrder->attachments()->findOrFail($id);
        $label = $attachment->caption ?: $attachment->file_name;

        Storage::disk('public')->delete($attachment->file_path);
        $attachment->delete();

        $this->workOrder->logs()->create([
            'user_id' => Auth::id(),
            'action' => 'Menghapus lampiran / referensi',
            'note' => $label,
        ]);

        $this->refreshRelations();
        session()->flash('success', 'Lampiran berhasil dihapus.');
    }

    public function updateProgress(): void
    {
        if (! $this->canManage) {
            abort(403, 'Anda tidak memiliki izin mengubah status atau progres pekerjaan ini.');
        }

        $this->validateOnly('newStatus');
        $this->validateOnly('logNote');

        $oldLabel = $this->workOrder->statusLabel();
        $statusChanged = $this->newStatus !== $this->workOrder->status;

        if (! $statusChanged && blank($this->logNote)) {
            return;
        }

        if ($statusChanged) {
            $this->workOrder->update(['status' => $this->newStatus]);
        }

        $newLabel = $this->workOrder->fresh()->statusLabel();
        $actionText = $statusChanged
            ? "Status diubah: {$oldLabel} → {$newLabel}"
            : 'Menambahkan catatan progres';

        $this->workOrder->logs()->create([
            'user_id' => Auth::id(),
            'action' => $actionText,
            'note' => $this->logNote ?: null,
        ]);

        $this->reset('logNote');
        $this->refreshRelations();
        session()->flash('success', 'Progres catatan berhasil diperbarui.');
    }

    protected function refreshRelations(): void
    {
        $this->workOrder->load([
            'peminta',
            'pic',
            'attachments' => fn ($q) => $q->with('user')->latest(),
            'logs' => fn ($q) => $q->with('user')->latest(),
        ]);
    }

    public function with(): array
    {
        $relatedBudgets = class_exists(Budget::class)
            ? Budget::with(['peminta', 'items'])
                ->where('work_order_id', $this->workOrder->id)
                ->latest('updated_at')
                ->get()
            : collect();

        $totalPagu = (int) $relatedBudgets->where('type', 'anggaran')->sum('limit_amount');
        $totalAnggaran = (int) $relatedBudgets->where('type', 'anggaran')->sum(fn ($b) => $b->totalUsed());
        $totalLangsung = (int) $relatedBudgets->where('type', 'pembelian_langsung')->sum(fn ($b) => $b->totalUsed());
        $totalBiayaRnd = $totalAnggaran + $totalLangsung;
        $sisaPagu = $totalPagu - $totalAnggaran;
        $serapanPersen = $totalPagu > 0 ? round(($totalAnggaran / $totalPagu) * 100, 1) : 0;

        $rawQty = (int) ($this->workOrder->quantity ?? $this->workOrder->qty ?? 0);
        $estimasiHppUnit = $rawQty > 0 ? (int) round($totalBiayaRnd / $rawQty) : null;

        return [
            'relatedBudgets' => $relatedBudgets,
            'budgetSummary' => [
                'totalPagu' => $totalPagu,
                'totalAnggaran' => $totalAnggaran,
                'totalLangsung' => $totalLangsung,
                'totalBiayaRnd' => $totalBiayaRnd,
                'sisaPagu' => $sisaPagu,
                'serapanPersen' => $serapanPersen,
                'rawQty' => $rawQty,
                'estimasiHppUnit' => $estimasiHppUnit,
            ],
        ];
    }
};
?>

<div class="p-4 sm:p-8 lg:p-10 max-w-6xl mx-auto space-y-6">
    <!-- Breadcrumb & Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 border-b border-stone-200 pb-6 animate-card">
        <div>
            <div class="flex flex-wrap items-center gap-3 mb-3">
                <a
                    href="{{ route('work-orders.index') }}"
                    wire:navigate
                    class="inline-flex items-center gap-2 px-3 py-1.5 rounded-lg bg-white hover:bg-stone-50 active:scale-95 border border-stone-200/90 hover:border-stone-300 text-xs font-bold text-stone-700 hover:text-[#13201B] shadow-2xs transition-all duration-200 group"
                >
                    <svg class="w-3.5 h-3.5 text-stone-500 group-hover:text-[#13201B] group-hover:-translate-x-0.5 transition-all" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M10.5 19.5 3 12m0 0 7.5-7.5M3 12h18" />
                    </svg>
                    <span>Kembali ke Daftar</span>
                </a>

                <span class="text-stone-300 font-light">/</span>

                <span class="px-2.5 py-1 rounded-md bg-stone-100 border border-stone-200/70 font-mono text-[11px] font-bold text-stone-600 tracking-wide">
                    {{ $workOrder->ticket_code }}
                </span>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-stone-900">
                    {{ $workOrder->product_name }}
                </h1>
                <span class="inline-flex items-center px-2.5 py-0.5 rounded-md text-xs font-medium border {{ $workOrder->statusBadgeClass() }}">
                    {{ $workOrder->statusLabel() }}
                </span>
            </div>
            <p class="text-xs text-stone-500 mt-1.5">
                Dicatat oleh <strong class="text-stone-700">{{ $workOrder->user?->name ?? 'Sistem' }}</strong>
                @if ($workOrder->created_at)
                    &middot; {{ $workOrder->created_at->timezone('Asia/Jakarta')->locale('id')->translatedFormat('d M Y, H:i') }} WIB
                @endif
            </p>
        </div>

        <a
            href="{{ route('work-orders.index') }}"
            wire:navigate
            class="h-10 px-4 rounded-xl border border-stone-300 bg-white hover:bg-stone-50 hover:-translate-y-0.5 text-stone-800 text-xs font-semibold inline-flex items-center gap-2 transition-all duration-200 self-start sm:self-auto shadow-2xs"
        >
            <span>Lihat Semua Catatan</span>
        </a>
    </div>

    <!-- Banner Notifikasi -->
    @if (session('success'))
        <div
            wire:key="flash-{{ md5(session('success') . microtime()) }}"
            x-data="{ show: true }"
            x-init="setTimeout(() => show = false, 3500)"
            x-show="show"
            x-transition:enter="transition ease-out duration-300"
            x-transition:enter-start="opacity-0 -translate-y-2"
            x-transition:enter-end="opacity-100 translate-y-0"
            x-transition:leave="transition ease-in duration-200"
            x-transition:leave-start="opacity-100 translate-y-0"
            x-transition:leave-end="opacity-0 -translate-y-2"
            class="rounded-xl bg-[#172620] text-white px-4 py-3 flex items-center justify-between gap-4 text-xs font-medium shadow-sm"
        >
            <div class="flex items-center gap-2.5">
                <span class="text-[#9EE2C4] font-bold">&#10003;</span>
                <span>{{ session('success') }}</span>
            </div>
            <button
                type="button"
                @click="show = false"
                class="text-[#C89B54] hover:text-[#e0b670] font-bold uppercase tracking-wider text-[11px] px-2.5 py-1 rounded-lg hover:bg-white/10 transition cursor-pointer shrink-0"
            >
                OK
            </button>
        </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6">
        <!-- Kolom Kiri (7 Kolom) -->
        <div class="lg:col-span-7 space-y-6">
            <div class="bg-white border border-stone-200/90 rounded-2xl p-5 sm:p-6 space-y-4 shadow-2xs animate-card delay-75 card-hover">
                <h2 class="text-xs font-mono uppercase tracking-wider text-stone-500 font-semibold">
                    Detail Catatan Pekerjaan
                </h2>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 border-y border-stone-100 py-4 text-sm">
                    <div>
                        <span class="text-xs text-stone-400 block">Peminta (Karyawan)</span>
                        @if ($workOrder->peminta)
                            <span class="font-semibold text-stone-800 mt-0.5 block">
                                {{ $workOrder->peminta->name }}
                                <span class="font-mono text-xs text-stone-500">({{ $workOrder->peminta->inisial }})</span>
                            </span>
                        @else
                            <span class="font-semibold text-stone-800 mt-0.5 block">{{ $workOrder->client_name ?: '—' }}</span>
                        @endif
                    </div>

                    <div>
                        <span class="text-xs text-stone-400 block">Penanggung Jawab</span>
                        @if ($workOrder->pic)
                            <span class="font-semibold text-stone-800 mt-0.5 block">
                                {{ $workOrder->pic->name }}
                                <span class="font-mono text-xs text-stone-500">({{ $workOrder->pic->inisial }})</span>
                            </span>
                        @else
                            <span class="text-sm italic text-stone-400 mt-0.5 block">Belum ditentukan</span>
                        @endif
                    </div>
                </div>

                <div>
                    <span class="text-xs text-stone-400 block mb-1">Keterangan Pekerjaan</span>
                    <p class="text-sm text-stone-700 whitespace-pre-line leading-relaxed">
                        {{ $workOrder->notes ?: 'Tidak ada keterangan tambahan.' }}
                    </p>
                </div>
            </div>

            <!-- Kartu Lampiran Gambar -->
            <div class="bg-white border border-stone-200/90 rounded-2xl p-5 sm:p-6 space-y-5 shadow-2xs animate-card delay-150">
                <div>
                    <h2 class="text-sm font-semibold text-stone-900">Lampiran &amp; Referensi</h2>
                    <p class="text-xs text-stone-500">Unggah gambar pendukung atau catatan visual (JPG, PNG, WEBP, maks 4MB)</p>
                </div>

                @if ($this->canManage)
                    <form wire:submit="uploadDesign" class="bg-stone-50 border border-stone-200/80 rounded-xl p-4 space-y-3">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <input type="file" wire:model="designFile" accept="image/jpeg,image/png,image/webp" class="block w-full text-xs text-stone-600 file:mr-3 file:py-2 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-[#172620] file:text-white hover:file:bg-[#21362D] cursor-pointer">
                                @error('designFile') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <input type="text" wire:model="caption" placeholder="Keterangan gambar (opsional)" class="w-full h-9 px-3 rounded-lg border border-stone-300 bg-white text-xs outline-none focus:border-[#172620] transition">
                                @error('caption') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                            </div>
                        </div>
                        <div class="flex items-center justify-between">
                            <span wire:loading wire:target="designFile" class="text-xs text-amber-700 font-medium">Mengunggah pratinjau...</span>
                            <button type="submit" wire:loading.attr="disabled" wire:target="uploadDesign, designFile" class="ml-auto h-9 px-4 rounded-lg bg-[#172620] hover:bg-[#21362D] active:scale-95 text-white text-xs font-semibold cursor-pointer transition disabled:opacity-60">
                                <span wire:loading.remove wire:target="uploadDesign">Simpan Lampiran</span>
                                <span wire:loading wire:target="uploadDesign">Menyimpan...</span>
                            </button>
                        </div>
                    </form>
                @endif

                @if ($workOrder->attachments->isNotEmpty())
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 pt-2">
                        @foreach ($workOrder->attachments as $file)
                            @php $fileUrl = Storage::disk('public')->url($file->file_path); @endphp
                            <div wire:key="attachment-{{ $file->id }}" class="group border border-stone-200 rounded-xl overflow-hidden bg-stone-50 card-hover">
                                <a href="{{ $fileUrl }}" target="_blank" rel="noopener noreferrer" class="block aspect-video bg-stone-200 overflow-hidden">
                                    <img src="{{ $fileUrl }}" alt="{{ $file->file_name }}" class="w-full h-full object-cover group-hover:scale-105 transition duration-300">
                                </a>
                                <div class="p-3 flex items-start justify-between gap-2">
                                    <div class="min-w-0">
                                        <p class="text-xs font-semibold text-stone-800 truncate">{{ $file->caption ?: $file->file_name }}</p>
                                        <p class="text-[11px] text-stone-400 mt-0.5">{{ $file->user?->name ?? 'Tim' }} &middot; {{ $file->created_at?->timezone('Asia/Jakarta')->diffForHumans() }}</p>
                                    </div>
                                    @if ($this->canManage)
                                        <button type="button" wire:click="deleteAttachment({{ $file->id }})" wire:confirm="Hapus gambar ini?" class="text-xs text-red-600 hover:underline shrink-0 cursor-pointer">
                                            Hapus
                                        </button>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                @else
                    <p class="text-xs text-stone-400 text-center py-6 border border-dashed border-stone-200 rounded-xl">
                        Belum ada lampiran gambar yang diunggah.
                    </p>
                @endif
            </div>
        </div>

        <!-- Kolom Kanan (5 Kolom): Update Progres, Anggaran Terkait & Log Riwayat -->
        <div class="lg:col-span-5 space-y-6">
            <!-- Kartu Update Status & Catatan -->
            <div class="bg-white border border-stone-200/90 rounded-2xl p-5 sm:p-6 space-y-4 shadow-2xs animate-card delay-150">
                <h2 class="text-sm font-semibold text-stone-900">Perbarui Status &amp; Catatan</h2>

                @if ($this->canManage)
                    <form wire:submit="updateProgress" class="space-y-3">
                        <div>
                            <label class="block text-xs font-semibold text-stone-700 mb-1">Status Pekerjaan</label>
                            <select wire:model="newStatus" class="w-full h-10 px-3 rounded-xl border border-stone-300 bg-white text-sm outline-none focus:border-[#172620] transition">
                                <option value="draft">Belum Diambil</option>
                                <option value="prototyping">Sedang Dikerjakan</option>
                                <option value="approval">Menunggu Review</option>
                                <option value="completed">Selesai</option>
                                <option value="cancelled">Dibatalkan</option>
                            </select>
                            @error('newStatus') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label class="block text-xs font-semibold text-stone-700 mb-1">Catatan Progres</label>
                            <textarea wire:model="logNote" rows="3" placeholder="Tulis perkembangan terbaru atau catatan hasil..." class="w-full p-3 rounded-xl border border-stone-300 bg-white text-sm outline-none focus:border-[#172620] transition"></textarea>
                            @error('logNote') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                        </div>

                        <button type="submit" wire:loading.attr="disabled" wire:target="updateProgress" class="w-full h-10 rounded-xl bg-[#172620] hover:bg-[#21362D] active:scale-[0.98] text-white text-xs font-semibold cursor-pointer transition disabled:opacity-60">
                            <span wire:loading.remove wire:target="updateProgress">Catat Progres</span>
                            <span wire:loading wire:target="updateProgress">Menyimpan...</span>
                        </button>
                    </form>
                @else
                    <div class="rounded-xl border border-stone-200 bg-stone-50 px-4 py-3.5 text-xs text-stone-600 leading-relaxed">
                        Hanya <strong>Admin</strong> atau pembuat pekerjaan (<strong class="text-stone-800">{{ $workOrder->user?->name ?? 'Pembuat' }}</strong>) yang dapat mengubah status atau menambahkan progres pada pekerjaan ini.
                    </div>
                @endif
            </div>

            <!-- Info Anggaran & Belanja Terkait + Ringkasan Total Biaya R&D -->
            @if (Route::has('budgets.index'))
                <div class="bg-white border border-stone-200/90 rounded-2xl p-5 sm:p-6 space-y-4 shadow-2xs animate-card delay-225">
                    <div class="flex items-center justify-between">
                        <h2 class="text-xs font-mono uppercase tracking-wider text-stone-500 font-semibold">
                            Anggaran &amp; Belanja Terkait
                        </h2>
                        <a href="{{ route('budgets.index') }}" wire:navigate class="text-xs font-bold text-[#172620] hover:underline">
                            Kelola di Anggaran &rarr;
                        </a>
                    </div>

                    @if ($relatedBudgets->isNotEmpty())
                        <!-- Ringkasan Total Biaya R&D Produk -->
                        <div class="rounded-xl bg-[#172620] text-white p-3.5 space-y-3 relative overflow-hidden">
                            <div class="absolute -right-6 -bottom-6 w-24 h-24 rounded-full bg-[#C89B54]/20 blur-xl pointer-events-none"></div>
                            <div class="relative z-10 flex items-start justify-between gap-2">
                                <div>
                                    <span class="text-[10px] uppercase tracking-wider font-mono text-[#A8B5AF] block">Total Biaya R&amp;D Produk</span>
                                    <p class="font-mono text-base sm:text-lg font-extrabold text-[#9EE2C4] mt-0.5">
                                        Rp {{ number_format($budgetSummary['totalBiayaRnd'], 0, ',', '.') }}
                                    </p>
                                </div>
                                @if ($budgetSummary['estimasiHppUnit'] !== null)
                                    <span class="px-2 py-0.5 rounded-md bg-white/10 border border-white/10 font-mono text-[10px] font-bold text-[#E5C185] shrink-0">
                                        ~Rp {{ number_format($budgetSummary['estimasiHppUnit'], 0, ',', '.') }}/pcs
                                    </span>
                                @endif
                            </div>

                            <div class="relative z-10 grid grid-cols-3 gap-2 pt-2 border-t border-white/10 text-[10px]">
                                <div class="min-w-0">
                                    <span class="text-[#A8B5AF] block">Pagu</span>
                                    <span class="font-mono font-bold text-white truncate block">
                                        Rp {{ number_format($budgetSummary['totalPagu'], 0, ',', '.') }}
                                    </span>
                                </div>
                                <div class="min-w-0">
                                    <span class="text-[#A8B5AF] block">Anggaran</span>
                                    <span class="font-mono font-bold text-[#9EE2C4] truncate block">
                                        Rp {{ number_format($budgetSummary['totalAnggaran'], 0, ',', '.') }}
                                    </span>
                                </div>
                                <div class="min-w-0">
                                    <span class="text-[#A8B5AF] block">Langsung</span>
                                    <span class="font-mono font-bold text-[#E5C185] truncate block">
                                        Rp {{ number_format($budgetSummary['totalLangsung'], 0, ',', '.') }}
                                    </span>
                                </div>
                            </div>

                            @if ($budgetSummary['totalPagu'] > 0)
                                <div class="relative z-10 space-y-1 pt-0.5">
                                    <div class="w-full h-1.5 rounded-full bg-white/10 overflow-hidden">
                                        <div
                                            class="h-full rounded-full {{ $budgetSummary['sisaPagu'] < 0 ? 'bg-red-400' : 'bg-[#9EE2C4]' }}"
                                            style="width: {{ min(100, $budgetSummary['serapanPersen']) }}%;"
                                        ></div>
                                    </div>
                                    <div class="flex items-center justify-between text-[10px] font-mono">
                                        <span class="text-stone-300">Serapan {{ $budgetSummary['serapanPersen'] }}%</span>
                                        <span class="{{ $budgetSummary['sisaPagu'] < 0 ? 'text-red-300 font-bold' : 'text-[#9EE2C4]' }}">
                                            {{ $budgetSummary['sisaPagu'] < 0 ? 'Over: -Rp ' . number_format(abs($budgetSummary['sisaPagu']), 0, ',', '.') : 'Sisa: Rp ' . number_format($budgetSummary['sisaPagu'], 0, ',', '.') }}
                                        </span>
                                    </div>
                                </div>
                            @endif
                        </div>

                        <!-- Daftar Rincian Pengajuan & Belanja -->
                        <div class="space-y-2.5">
                            @foreach ($relatedBudgets as $b)
                                @php
                                    $isEdited = $b->updated_at && $b->created_at && $b->updated_at->gt($b->created_at);
                                    $displayTime = ($b->updated_at ?? $b->created_at)?->timezone('Asia/Jakarta')->format('d M Y, H:i');
                                    $spentVal = $b->totalUsed();
                                    $isOverBudget = $b->type === 'anggaran' && (int) $b->limit_amount < $spentVal;
                                @endphp
                                <div wire:key="related-budget-{{ $b->id }}" class="p-3.5 rounded-xl bg-stone-50 border border-stone-200/80 space-y-2 text-xs card-hover">
                                    <div class="flex items-start justify-between gap-2">
                                        <div class="min-w-0">
                                            <div class="flex items-center gap-1.5">
                                                <span class="font-mono text-[10px] font-bold text-[#9A6F26]">{{ $b->code }}</span>
                                                <span class="px-1.5 py-0.5 rounded text-[9px] font-bold {{ $b->type === 'anggaran' ? 'bg-[#172620]/10 text-[#172620]' : 'bg-[#C89B54]/20 text-[#8A611C]' }}">
                                                    {{ $b->type === 'anggaran' ? 'Anggaran' : 'Langsung' }}
                                                </span>
                                            </div>
                                            <p class="font-bold text-stone-900 truncate mt-0.5">{{ $b->title }}</p>
                                            <p class="text-[11px] text-stone-500 mt-0.5">
                                                Peminta: <strong class="text-stone-700">{{ $b->peminta?->name ?? '—' }}</strong>
                                                &middot;
                                                <span class="font-mono">{{ $displayTime }} WIB</span>
                                                @if ($isEdited)
                                                    <span class="text-[10px] text-amber-700 font-semibold">(diedit)</span>
                                                @endif
                                            </p>
                                        </div>
                                        <span class="font-mono font-extrabold shrink-0 {{ $isOverBudget ? 'text-red-600' : 'text-stone-900' }}">
                                            Rp {{ number_format($spentVal, 0, ',', '.') }}
                                        </span>
                                    </div>

                                    @if ($b->items->isNotEmpty())
                                        <div class="pt-2 border-t border-stone-200/70 space-y-1">
                                            @foreach ($b->items as $item)
                                                @php
                                                    $itemTime = ($item->updated_at ?? $item->created_at)?->timezone('Asia/Jakarta')->format('d M Y, H:i');
                                                @endphp
                                                <div wire:key="related-budget-item-{{ $item->id }}" class="flex items-center justify-between gap-2 text-[11px] text-stone-600">
                                                    <div class="min-w-0">
                                                        <div class="flex items-center gap-1.5 min-w-0">
                                                            <span class="text-stone-700 truncate">&bull; {{ $item->item_name }}</span>
                                                            @if ($item->receipt_path)
                                                                <a
                                                                    href="{{ Storage::disk('public')->url($item->receipt_path) }}"
                                                                    target="_blank"
                                                                    rel="noopener noreferrer"
                                                                    class="inline-flex items-center gap-0.5 px-1.5 py-0.5 rounded bg-emerald-50 hover:bg-emerald-100 border border-emerald-200 text-[10px] font-bold text-emerald-800 shrink-0 transition"
                                                                    title="Lihat bukti nota"
                                                                >
                                                                    🧾 Nota
                                                                </a>
                                                            @endif
                                                        </div>
                                                        <span class="font-mono text-[10px] text-stone-400">
                                                            Dipakai: {{ $itemTime }} WIB
                                                        </span>
                                                    </div>
                                                    <span class="font-mono font-semibold text-stone-700 shrink-0">
                                                        Rp {{ number_format($item->amount, 0, ',', '.') }}
                                                    </span>
                                                </div>
                                            @endforeach
                                        </div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @else
                        <p class="text-xs text-stone-400">
                            Belum ada pengajuan anggaran atau pembelian langsung yang ditautkan ke tugas ini.
                        </p>
                    @endif
                </div>
            @endif

            <!-- Timeline Riwayat -->
            <div class="bg-white border border-stone-200/90 rounded-2xl p-5 sm:p-6 space-y-4 shadow-2xs animate-card delay-300">
                <h2 class="text-xs font-mono uppercase tracking-wider text-stone-500 font-semibold">
                    Riwayat Aktivitas ({{ $workOrder->logs->count() }})
                </h2>

                <div class="space-y-4 border-l-2 border-stone-200 ml-2 pl-4">
                    @forelse ($workOrder->logs as $log)
                        <div wire:key="log-{{ $log->id }}" class="relative">
                            <span class="w-2.5 h-2.5 rounded-full bg-[#C89B54] ring-4 ring-white absolute -left-[21px] top-1"></span>
                            <p class="text-xs font-semibold text-stone-900">{{ $log->action }}</p>
                            @if ($log->note)
                                <p class="text-xs text-stone-600 mt-1 bg-stone-50 p-2.5 rounded-lg border border-stone-100">
                                    {{ $log->note }}
                                </p>
                            @endif
                            <p class="text-[11px] text-stone-400 mt-1">
                                {{ $log->user?->name ?? 'Tim' }} &middot; {{ $log->created_at?->timezone('Asia/Jakarta')->format('d M Y, H:i') }} WIB
                            </p>
                        </div>
                    @empty
                        <p class="text-xs text-stone-400">Belum ada riwayat perubahan.</p>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</div>