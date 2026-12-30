<?php

use App\Models\Budget;
use App\Models\Karyawan;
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

    // Modal Edit Detail & Penunjukan Ulang PIC
    public bool $showEditModal = false;
    public string $editProductName = '';
    public string $editDescription = '';
    public ?int $editPemintaId = null;
    public ?int $editPicId = null;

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

    public function openEditModal(): void
    {
        if (! $this->canManage) {
            abort(403, 'Anda tidak memiliki izin mengubah detail pekerjaan ini.');
        }

        $this->resetValidation();
        $this->editProductName = $this->workOrder->product_name;
        $this->editDescription = (string) ($this->workOrder->notes ?? '');
        $this->editPemintaId = $this->workOrder->peminta_id ? (int) $this->workOrder->peminta_id : null;
        $this->editPicId = $this->workOrder->pic_id ? (int) $this->workOrder->pic_id : null;
        $this->showEditModal = true;
    }

    public function saveEdit(): void
    {
        if (! $this->canManage) {
            abort(403, 'Anda tidak memiliki izin mengubah detail pekerjaan ini.');
        }

        $this->validate([
            'editProductName' => 'required|string|max:200',
            'editDescription' => 'nullable|string|max:2000',
            'editPemintaId' => 'required|exists:tb_karyawan,id',
            'editPicId' => 'nullable|exists:tb_karyawan,id',
        ], [
            'editProductName.required' => 'Nama pekerjaan wajib diisi.',
            'editPemintaId.required' => 'Peminta pekerjaan wajib dipilih.',
        ]);

        $oldProductName = $this->workOrder->product_name;
        $oldNotes = (string) ($this->workOrder->notes ?? '');
        $oldPemintaName = $this->workOrder->peminta?->name ?? ($this->workOrder->client_name ?: '-');
        $oldPicName = $this->workOrder->pic?->name ?? 'Belum ditentukan';

        $newPeminta = Karyawan::find($this->editPemintaId);
        $newPic = $this->editPicId ? Karyawan::find($this->editPicId) : null;
        $newNotes = trim($this->editDescription);

        $changes = [];

        if ($oldProductName !== trim($this->editProductName)) {
            $changes[] = "Judul: \"{$oldProductName}\" → \"" . trim($this->editProductName) . "\"";
        }

        if ((int) $this->workOrder->peminta_id !== (int) $this->editPemintaId) {
            $newPemintaLabel = $newPeminta?->name ?? '-';
            $changes[] = "Peminta: {$oldPemintaName} → {$newPemintaLabel}";
        }

        if ((int) ($this->workOrder->pic_id ?? 0) !== (int) ($this->editPicId ?? 0)) {
            $newPicLabel = $newPic?->name ?? 'Belum ditentukan';
            $changes[] = "PIC: {$oldPicName} → {$newPicLabel}";
        }

        if ($oldNotes !== $newNotes) {
            $changes[] = 'Keterangan spesifikasi diperbarui';
        }

        if (empty($changes)) {
            $this->showEditModal = false;
            return;
        }

        $this->workOrder->update([
            'product_name' => trim($this->editProductName),
            'notes' => $newNotes !== '' ? $newNotes : null,
            'peminta_id' => $this->editPemintaId,
            'client_name' => $newPeminta?->name ?? $this->workOrder->client_name,
            'pic_id' => $this->editPicId ?: null,
        ]);

        $this->workOrder->logs()->create([
            'user_id' => Auth::id(),
            'action' => 'Memperbarui detail pekerjaan / penugasan PIC',
            'note' => implode(' • ', $changes),
        ]);

        $this->showEditModal = false;
        $this->refreshRelations();
        session()->flash('success', 'Detail pekerjaan dan penugasan PIC berhasil diperbarui.');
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
        $this->workOrder->refresh()->load([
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

        $galleryItems = $this->workOrder->attachments->map(fn ($file) => [
            'id' => $file->id,
            'url' => Storage::disk('public')->url($file->file_path),
            'title' => $file->caption ?: $file->file_name,
            'uploader' => $file->user?->name ?? 'Tim',
            'time' => $file->created_at?->timezone('Asia/Jakarta')->format('d M Y, H:i') . ' WIB',
        ])->values()->all();

        $latestLog = $this->workOrder->logs->first();
        $pemintaText = $this->workOrder->peminta
            ? "{$this->workOrder->peminta->name} ({$this->workOrder->peminta->inisial})"
            : ($this->workOrder->client_name ?: '-');
        $picText = $this->workOrder->pic
            ? "{$this->workOrder->pic->name} ({$this->workOrder->pic->inisial})"
            : 'Belum ditentukan';

        $waLines = [
            "*UPDATE R&D — E-ONE 1SOUVENIR*",
            "Kode: *{$this->workOrder->ticket_code}*",
            "Produk: *{$this->workOrder->product_name}*",
            "Status: *{$this->workOrder->statusLabel()}*",
            "Peminta: {$pemintaText}",
            "PIC: {$picText}",
        ];

        if ($totalBiayaRnd > 0) {
            $biayaFmt = number_format($totalBiayaRnd, 0, ',', '.');
            $waLines[] = "Total Biaya R&D: *Rp {$biayaFmt}*";
        }

        if ($latestLog) {
            $logTime = $latestLog->created_at?->timezone('Asia/Jakarta')->format('d/m H:i');
            $waLines[] = "\nProgres Terakhir ({$logTime}):\n_{$latestLog->action}_" . ($latestLog->note ? " — {$latestLog->note}" : '');
        }

        $waLines[] = "\nLink Detail: " . url()->current();

        return [
            'relatedBudgets' => $relatedBudgets,
            'galleryItems' => $galleryItems,
            'waReportText' => implode("\n", $waLines),
            'budgetSummary' => [
                'totalPagu' => $totalPagu,
                'totalAnggaran' => $totalAnggaran,
                'totalLangsung' => $totalLangsung,
                'totalBiayaRnd' => $totalBiayaRnd,
                'sisaPagu' => $sisaPagu,
                'serapanPersen' => $serapanPersen,
            ],
        ];
    }
};
?>

<div
    x-data="{
        copied: false,
        printing: false,
        async copyReport(text) {
            try {
                await navigator.clipboard.writeText(text);
            } catch (e) {
                const ta = document.createElement('textarea');
                ta.value = text;
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                document.body.removeChild(ta);
            }
            this.copied = true;
            setTimeout(() => this.copied = false, 2600);
        },
        printSpk() {
            if (this.printing) return;
            this.printing = true;
            const iframe = this.$refs.printFrame;
            iframe.onload = () => {
                setTimeout(() => {
                    iframe.contentWindow.focus();
                    iframe.contentWindow.print();
                    this.printing = false;
                }, 450);
            };
            iframe.src = '{{ route('work-orders.print', $workOrder) }}?t=' + Date.now();
        }
    }"
    class="p-4 sm:p-8 lg:p-10 max-w-6xl mx-auto space-y-6"
>
    <!-- Frame tersembunyi untuk cetak SPK langsung tanpa tab baru -->
    <iframe x-ref="printFrame" class="hidden" title="SPK Print Frame"></iframe>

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

        <div class="flex flex-wrap items-center gap-2.5 self-start sm:self-auto">
            @if ($this->canManage)
                <!-- Tombol Edit Detail & PIC -->
                <button
                    type="button"
                    wire:click="openEditModal"
                    class="h-10 px-4 rounded-xl border border-stone-300 bg-white hover:bg-stone-50 hover:-translate-y-0.5 active:scale-95 text-stone-800 text-xs font-semibold inline-flex items-center gap-2 transition-all duration-200 shadow-2xs cursor-pointer"
                    title="Ubah nama pekerjaan, spesifikasi, peminta, atau PIC"
                >
                    <svg class="w-3.5 h-3.5 text-[#9A6F26]" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L10.582 16.07a4.5 4.5 0 0 1-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 0 1 1.13-1.897l8.932-8.931Zm0 0L19.5 7.125M18 14v4.75A2.25 2.25 0 0 1 15.75 21H5.25A2.25 2.25 0 0 1 3 18.75V8.25A2.25 2.25 0 0 1 5.25 6H10" />
                    </svg>
                    <span>Edit Detail</span>
                </button>
            @endif

            <!-- Tombol Salin Laporan WA 1-Klik -->
            <button
                type="button"
                @click="copyReport(@js($waReportText))"
                :class="copied ? 'bg-[#172620] text-[#9EE2C4] border-[#172620]' : 'bg-white hover:bg-stone-50 text-stone-800 border-stone-300'"
                class="h-10 px-4 rounded-xl border hover:-translate-y-0.5 text-xs font-semibold inline-flex items-center gap-2 transition-all duration-200 shadow-2xs cursor-pointer"
                title="Salin ringkasan progres & biaya ke format WhatsApp"
            >
                <template x-if="!copied">
                    <span class="inline-flex items-center gap-1.5">
                        <svg class="w-3.5 h-3.5 text-emerald-700" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 17.25v3.375c0 .621-.504 1.125-1.125 1.125h-9.75a1.125 1.125 0 0 1-1.125-1.125V7.875c0-.621.504-1.125 1.125-1.125H6.75a9.06 9.06 0 0 1 1.5.124m7.5 10.376h3.375c.621 0 1.125-.504 1.125-1.125V11.25c0-4.46-3.243-8.161-7.5-8.876a9.06 9.06 0 0 0-1.5-.124H9.375c-.621 0-1.125.504-1.125 1.125v3.5m7.5 10.375H9.375a1.125 1.125 0 0 1-1.125-1.125v-9.25m12 6.625v-1.875a3.375 3.375 0 0 0-3.375-3.375h-1.5a1.125 1.125 0 0 1-1.125-1.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H9.75" />
                        </svg>
                        <span>Salin Laporan</span>
                    </span>
                </template>
                <template x-if="copied">
                    <span class="inline-flex items-center gap-1.5 font-bold">
                        <span>&#10003; Tersalin untuk WA</span>
                    </span>
                </template>
            </button>

            <!-- Tombol Cetak SPK R&D -->
            <button
                type="button"
                @click="printSpk()"
                :disabled="printing"
                class="h-10 px-4 rounded-xl bg-[#172620] hover:bg-[#21362D] hover:-translate-y-0.5 active:scale-95 text-[#9EE2C4] text-xs font-bold inline-flex items-center gap-2 transition-all duration-200 shadow-2xs cursor-pointer disabled:opacity-60"
                title="Cetak langsung lembar SPK A4 dengan QR Code"
            >
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6.72 13.829c-.24.03-.48.062-.72.096m.72-.096a42.415 42.415 0 0 1 10.56 0m-10.56 0L6.34 18m10.94-4.171c.24.03.48.062.72.096m-.72-.096L17.66 18m0 0 .229 2.523a1.125 1.125 0 0 1-1.12 1.227H7.231c-.662 0-1.18-.568-1.12-1.227L6.34 18m11.318 0h1.091A2.25 2.25 0 0 0 21 15.75V9.456c0-1.081-.768-2.015-1.837-2.175a48.055 48.055 0 0 0-1.913-.247M6.34 18H5.25A2.25 2.25 0 0 1 3 15.75V9.456c0-1.081.768-2.015 1.837-2.175a48.041 48.041 0 0 1 1.913-.247m10.5 0a48.536 48.536 0 0 0-10.5 0m10.5 0V3.375c0-.621-.504-1.125-1.125-1.125h-8.25c-.621 0-1.125.504-1.125 1.125v3.659M18 10.5h.008v.008H18V10.5Zm-3 0h.008v.008H15V10.5Z" />
                </svg>
                <span x-text="printing ? 'Menyiapkan SPK...' : 'Cetak SPK'"></span>
            </button>
        </div>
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
                <div class="flex items-center justify-between">
                    <h2 class="text-xs font-mono uppercase tracking-wider text-stone-500 font-semibold">
                        Detail Catatan Pekerjaan
                    </h2>
                    @if ($this->canManage)
                        <button
                            type="button"
                            wire:click="openEditModal"
                            class="text-[11px] font-bold text-[#9A6F26] hover:text-[#7c581c] hover:underline cursor-pointer"
                        >
                            Ubah Detail &rarr;
                        </button>
                    @endif
                </div>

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
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-xs text-stone-400 block">Penanggung Jawab</span>
                            @if ($this->canManage)
                                <button
                                    type="button"
                                    wire:click="openEditModal"
                                    class="text-[11px] font-semibold text-emerald-700 hover:underline cursor-pointer"
                                >
                                    {{ $workOrder->pic ? 'Ganti PIC' : '+ Tunjuk PIC' }}
                                </button>
                            @endif
                        </div>
                        @if ($workOrder->pic)
                            <span class="font-semibold text-stone-800 mt-0.5 block">
                                {{ $workOrder->pic->name }}
                                <span class="font-mono text-xs text-stone-500">({{ $workOrder->pic->inisial }})</span>
                            </span>
                        @else
                            <span class="text-sm italic text-amber-700 font-medium mt-0.5 block">Belum ditentukan</span>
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

            <!-- Kartu Lampiran Gambar + Design Inspector & Custom Confirm Modal -->
            <div
                x-data="{
                    items: @js($galleryItems),
                    open: false,
                    activeIndex: 0,
                    zoomed: false,
                    confirmDeleteOpen: false,
                    deleteTargetId: null,
                    deleteTargetTitle: '',
                    askDelete(id, title) {
                        this.deleteTargetId = id;
                        this.deleteTargetTitle = title;
                        this.confirmDeleteOpen = true;
                    },
                    confirmDelete() {
                        if (this.deleteTargetId) {
                            $wire.deleteAttachment(this.deleteTargetId);
                        }
                        this.confirmDeleteOpen = false;
                        this.deleteTargetId = null;
                    },
                    openViewer(idx) {
                        this.activeIndex = idx;
                        this.zoomed = false;
                        this.open = true;
                    },
                    next() {
                        if (!this.items.length) return;
                        this.zoomed = false;
                        this.activeIndex = (this.activeIndex + 1) % this.items.length;
                    },
                    prev() {
                        if (!this.items.length) return;
                        this.zoomed = false;
                        this.activeIndex = (this.activeIndex - 1 + this.items.length) % this.items.length;
                    }
                }"
                @keydown.escape.window="open = false; confirmDeleteOpen = false"
                @keydown.arrow-right.window="if (open) next()"
                @keydown.arrow-left.window="if (open) prev()"
                class="bg-white border border-stone-200/90 rounded-2xl p-5 sm:p-6 space-y-5 shadow-2xs animate-card delay-150"
            >
                <div>
                    <h2 class="text-sm font-semibold text-stone-900">Lampiran &amp; Referensi</h2>
                    <p class="text-xs text-stone-500">Klik gambar untuk melihat detail (JPG, PNG, WEBP, maks 4MB)</p>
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
                        @foreach ($workOrder->attachments as $idx => $file)
                            @php $fileUrl = Storage::disk('public')->url($file->file_path); @endphp
                            <div wire:key="attachment-{{ $file->id }}" class="group border border-stone-200 rounded-xl overflow-hidden bg-stone-50 card-hover">
                                <button
                                    type="button"
                                    @click="openViewer({{ $idx }})"
                                    class="relative block w-full aspect-video bg-stone-200 overflow-hidden cursor-zoom-in text-left"
                                >
                                    <img src="{{ $fileUrl }}" alt="{{ $file->file_name }}" class="w-full h-full object-cover group-hover:scale-105 transition duration-300">
                                    <span class="absolute bottom-2 right-2 px-2 py-0.5 rounded-md bg-black/65 backdrop-blur-xs text-[10px] font-semibold text-white opacity-0 group-hover:opacity-100 transition">
                                        Perbesar
                                    </span>
                                </button>
                                <div class="p-3 flex items-start justify-between gap-2">
                                    <div class="min-w-0">
                                        <p class="text-xs font-semibold text-stone-800 truncate">{{ $file->caption ?: $file->file_name }}</p>
                                        <p class="text-[11px] text-stone-400 mt-0.5">{{ $file->user?->name ?? 'Tim' }} &middot; {{ $file->created_at?->timezone('Asia/Jakarta')->diffForHumans() }}</p>
                                    </div>
                                    @if ($this->canManage)
                                        <button
                                            type="button"
                                            @click="askDelete({{ $file->id }}, @js($file->caption ?: $file->file_name))"
                                            class="text-xs font-medium text-red-600 hover:text-red-700 hover:underline shrink-0 cursor-pointer"
                                        >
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

                <!-- MODAL DESIGN INSPECTOR (FULLSCREEN) -->
                <template x-teleport="body">
                    <div
                        x-show="open"
                        x-cloak
                        x-transition.opacity.duration.200ms
                        class="fixed inset-0 z-[999] bg-stone-950/95 backdrop-blur-md flex flex-col justify-between p-4 sm:p-6 text-white"
                    >
                        <div class="max-w-6xl mx-auto w-full flex flex-wrap items-center justify-between gap-3">
                            <div class="min-w-0">
                                <div class="flex items-center gap-2">
                                    <span class="px-2 py-0.5 rounded bg-white/10 font-mono text-[11px] text-[#9EE2C4]" x-text="`${activeIndex + 1} / ${items.length}`"></span>
                                    <h3 class="text-sm font-bold truncate" x-text="items[activeIndex]?.title"></h3>
                                </div>
                                <p class="text-[11px] text-stone-400 mt-0.5" x-text="`Diunggah oleh ${items[activeIndex]?.uploader} • ${items[activeIndex]?.time}`"></p>
                            </div>

                            <div class="flex items-center gap-2">
                                <button
                                    type="button"
                                    @click="zoomed = !zoomed"
                                    class="px-3 py-1.5 rounded-lg bg-white/10 hover:bg-white/20 text-xs font-semibold transition cursor-pointer"
                                    x-text="zoomed ? 'Reset Zoom' : 'Zoom 1.75x'"
                                ></button>

                                <a
                                    :href="items[activeIndex]?.url"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="px-3 py-1.5 rounded-lg bg-white/10 hover:bg-white/20 text-xs font-semibold transition"
                                >
                                    Buka Asli ↗
                                </a>

                                <button
                                    type="button"
                                    @click="open = false"
                                    class="px-3 py-1.5 rounded-lg bg-red-500/25 hover:bg-red-500/40 text-red-200 text-xs font-bold transition cursor-pointer"
                                >
                                    Tutup (Esc)
                                </button>
                            </div>
                        </div>

                        <div class="relative flex-1 my-4 flex items-center justify-center overflow-hidden select-none">
                            <template x-if="items[activeIndex]">
                                <div class="relative max-w-5xl max-h-[75vh] flex items-center justify-center">
                                    <img
                                        :src="items[activeIndex].url"
                                        :alt="items[activeIndex].title"
                                        @click="zoomed = !zoomed"
                                        :class="zoomed ? 'scale-175 cursor-zoom-out' : 'scale-100 cursor-zoom-in'"
                                        class="max-h-[75vh] max-w-full rounded-xl object-contain shadow-2xl transition-transform duration-300"
                                    >
                                </div>
                            </template>

                            <template x-if="items.length > 1">
                                <div>
                                    <button
                                        type="button"
                                        @click="prev()"
                                        class="absolute left-2 sm:left-6 top-1/2 -translate-y-1/2 w-10 h-10 rounded-full bg-white/10 hover:bg-white/25 text-white font-bold flex items-center justify-center transition cursor-pointer"
                                    >&larr;</button>
                                    <button
                                        type="button"
                                        @click="next()"
                                        class="absolute right-2 sm:right-6 top-1/2 -translate-y-1/2 w-10 h-10 rounded-full bg-white/10 hover:bg-white/25 text-white font-bold flex items-center justify-center transition cursor-pointer"
                                    >&rarr;</button>
                                </div>
                            </template>
                        </div>

                        <div class="max-w-4xl mx-auto flex items-center justify-center gap-2 overflow-x-auto py-1">
                            <template x-for="(thumb, tIdx) in items" :key="thumb.id">
                                <button
                                    type="button"
                                    @click="activeIndex = tIdx; zoomed = false"
                                    :class="activeIndex === tIdx ? 'ring-2 ring-[#9EE2C4] opacity-100' : 'opacity-45 hover:opacity-80'"
                                    class="w-14 h-10 rounded-lg overflow-hidden shrink-0 transition cursor-pointer"
                                >
                                    <img :src="thumb.url" class="w-full h-full object-cover">
                                </button>
                            </template>
                        </div>
                    </div>
                </template>

                <!-- MODAL KONFIRMASI HAPUS LAMPIRAN -->
                <template x-teleport="body">
                    <div
                        x-show="confirmDeleteOpen"
                        x-cloak
                        x-transition.opacity.duration.200ms
                        class="fixed inset-0 z-[999] bg-stone-950/60 backdrop-blur-xs flex items-center justify-center p-4"
                    >
                        <div
                            @click.outside="confirmDeleteOpen = false"
                            x-transition:enter="transition ease-out duration-200"
                            x-transition:enter-start="opacity-0 scale-95 translate-y-2"
                            x-transition:enter-end="opacity-100 scale-100 translate-y-0"
                            class="w-full max-w-sm rounded-2xl bg-white border border-stone-200 shadow-2xl overflow-hidden"
                        >
                            <div class="p-5 sm:p-6 space-y-3">
                                <div class="w-10 h-10 rounded-xl bg-red-50 border border-red-100 text-red-600 flex items-center justify-center">
                                    <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                                    </svg>
                                </div>

                                <div>
                                    <h3 class="text-base font-bold text-stone-900">Hapus Lampiran?</h3>
                                    <p class="text-xs text-stone-500 mt-1 leading-relaxed">
                                        File <strong class="text-stone-800 break-all" x-text="deleteTargetTitle"></strong> akan dihapus permanen dari catatan pekerjaan ini.
                                    </p>
                                </div>
                            </div>

                            <div class="px-5 py-3.5 bg-stone-50 border-t border-stone-200/80 flex items-center justify-end gap-2.5">
                                <button
                                    type="button"
                                    @click="confirmDeleteOpen = false"
                                    class="h-9 px-4 rounded-xl border border-stone-300 bg-white hover:bg-stone-100 text-stone-700 text-xs font-semibold transition cursor-pointer"
                                >
                                    Batal
                                </button>
                                <button
                                    type="button"
                                    @click="confirmDelete()"
                                    class="h-9 px-4 rounded-xl bg-red-600 hover:bg-red-700 active:scale-95 text-white text-xs font-semibold transition cursor-pointer shadow-2xs"
                                >
                                    Ya, Hapus
                                </button>
                            </div>
                        </div>
                    </div>
                </template>
            </div>
        </div>

        <!-- Kolom Kanan (5 Kolom): Update Progres, Anggaran Terkait & Log Riwayat -->
        <div class="lg:col-span-5 space-y-6">
            <!-- Kartu Update Status & Catatan -->
            <div class="bg-white border border-stone-200/90 rounded-2xl p-5 sm:p-6 space-y-4 shadow-2xs animate-card delay-150">
                <div class="flex items-center justify-between">
                    <h2 class="text-sm font-semibold text-stone-900">Perbarui Status &amp; Catatan</h2>
                    @if ($this->canManage)
                        <span class="text-[10px] font-mono text-stone-400">Ctrl + Enter untuk simpan</span>
                    @endif
                </div>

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
                            <textarea
                                wire:model="logNote"
                                @keydown.ctrl.enter="$wire.updateProgress()"
                                @keydown.meta.enter="$wire.updateProgress()"
                                rows="3"
                                placeholder="Tulis perkembangan terbaru atau catatan hasil..."
                                class="w-full p-3 rounded-xl border border-stone-300 bg-white text-sm outline-none focus:border-[#172620] transition"
                            ></textarea>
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
                        <div class="rounded-xl bg-[#172620] text-white p-3.5 space-y-3 relative overflow-hidden">
                            <div class="absolute -right-6 -bottom-6 w-24 h-24 rounded-full bg-[#C89B54]/20 blur-xl pointer-events-none"></div>
                            <div class="relative z-10 flex items-start justify-between gap-2">
                                <div>
                                    <span class="text-[10px] uppercase tracking-wider font-mono text-[#A8B5AF] block">Total Biaya R&amp;D Produk</span>
                                    <p class="font-mono text-base sm:text-lg font-extrabold text-[#9EE2C4] mt-0.5">
                                        Rp {{ number_format($budgetSummary['totalBiayaRnd'], 0, ',', '.') }}
                                    </p>
                                </div>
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

    <!-- MODAL EDIT PEKERJAAN & PENUNJUKAN ULANG PIC -->
    @if ($showEditModal)
        @teleport('body')
        <div
            x-data="{
                closing: false,
                closeModal() {
                    if (this.closing) return;
                    this.closing = true;
                    setTimeout(() => {
                        $wire.set('showEditModal', false);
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
                <div class="px-6 py-5 border-b border-stone-100 flex items-start justify-between gap-4 bg-gradient-to-r from-stone-50/90 via-white to-amber-50/40 rounded-t-3xl">
                    <div class="flex items-center gap-3.5">
                        <div class="w-10 h-10 rounded-2xl bg-[#172620] text-[#E5C185] flex items-center justify-center shrink-0 shadow-sm">
                            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L10.582 16.07a4.5 4.5 0 0 1-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 0 1 1.13-1.897l8.932-8.931Zm0 0L19.5 7.125" />
                            </svg>
                        </div>
                        <div>
                            <div class="flex items-center gap-2">
                                <h3 class="text-base font-extrabold text-stone-900 tracking-tight">
                                    Edit Detail Pekerjaan
                                </h3>
                                <span class="px-2 py-0.5 rounded bg-stone-100 border border-stone-200 font-mono text-[10px] font-bold text-stone-700">
                                    {{ $workOrder->ticket_code }}
                                </span>
                            </div>
                            <p class="text-xs text-stone-500 mt-0.5">
                                Perbarui nama pekerjaan, spesifikasi, peminta, atau tunjuk ulang PIC.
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

                <form wire:submit="saveEdit" class="p-6 space-y-5">
                    <!-- Nama Pekerjaan -->
                    <div>
                        <label class="block text-xs font-bold text-stone-800 mb-1.5">
                            Nama pekerjaan <span class="text-red-500">*</span>
                        </label>
                        <input
                            wire:model="editProductName"
                            type="text"
                            placeholder="Nama produk atau pekerjaan R&D..."
                            class="w-full h-10 px-3.5 rounded-xl border border-stone-300/90 bg-white text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 transition"
                        >
                        @error('editProductName') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                    </div>

                    <!-- Keterangan Spesifikasi -->
                    <div>
                        <label class="block text-xs font-bold text-stone-800 mb-1.5">
                            Keterangan &amp; spesifikasi <span class="text-stone-400 font-normal">(opsional)</span>
                        </label>
                        <textarea
                            wire:model="editDescription"
                            rows="3"
                            placeholder="Jelaskan spesifikasi, ukuran, bahan, atau instruksi finishing..."
                            class="w-full p-3.5 rounded-xl border border-stone-300/90 bg-white text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 resize-none transition"
                        ></textarea>
                        @error('editDescription') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                    </div>

                    <!-- Peminta & Penanggung Jawab (PIC) -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <!-- Peminta Pekerjaan -->
                        <div
                            class="relative"
                            x-data="{
                                open: false,
                                search: '',
                                selectedId: @entangle('editPemintaId'),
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
                                @click="open = !open; $nextTick(() => { if (open) $refs.editReqSearch?.focus() })"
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
                                        x-ref="editReqSearch"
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

                            @error('editPemintaId') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                        </div>

                        <!-- Penanggung Jawab (PIC) -->
                        <div
                            class="relative"
                            x-data="{
                                open: false,
                                search: '',
                                selectedId: @entangle('editPicId'),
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
                                Penanggung jawab (PIC) <span class="text-stone-400 font-normal">(opsional)</span>
                            </label>

                            <button
                                type="button"
                                @click="open = !open; $nextTick(() => { if (open) $refs.editPicSearch?.focus() })"
                                class="w-full h-10 px-3.5 rounded-xl border border-stone-300/90 bg-white text-xs text-left flex items-center justify-between gap-2 hover:border-stone-400 focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 outline-none transition cursor-pointer"
                            >
                                <template x-if="selectedItem">
                                    <span class="flex items-center gap-2 min-w-0">
                                        <span x-show="selectedItem.inisial" class="px-1.5 py-0.5 rounded-md bg-amber-50 border border-amber-200/70 font-mono text-[10px] font-bold text-[#9A6F26] shrink-0" x-text="selectedItem.inisial"></span>
                                        <span class="truncate font-semibold text-stone-900" x-text="selectedItem.name"></span>
                                    </span>
                                </template>
                                <template x-if="!selectedItem">
                                    <span class="text-stone-400 truncate">Belum ditentukan...</span>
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
                                        x-ref="editPicSearch"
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

                            @error('editPicId') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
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
                            wire:target="saveEdit"
                            class="h-10 px-5 rounded-xl bg-[#172620] hover:bg-[#21362D] active:scale-95 text-white text-xs font-bold flex items-center gap-2 shadow-sm transition cursor-pointer disabled:opacity-60"
                        >
                            <span wire:loading.remove wire:target="saveEdit">Simpan Perubahan</span>
                            <span wire:loading wire:target="saveEdit">Menyimpan...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
        @endteleport
    @endif
</div>