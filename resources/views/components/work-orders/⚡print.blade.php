<?php

use App\Models\WorkOrder;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Cetak SPK — E-ONE 1Souvenir')] class extends Component
{
    public WorkOrder $workOrder;

    public function mount(WorkOrder $workOrder): void
    {
        abort_unless($workOrder->isAccessibleBy(), 403, 'Anda tidak memiliki akses untuk mencetak tiket ini.');

        $this->workOrder = $workOrder->load(['user', 'attachments']);
    }
};
?>

<div class="max-w-3xl mx-auto p-6 sm:p-10">
    <!-- Bar Kontrol (Hilang saat diprint) -->
    <div class="no-print mb-6 flex items-center justify-between bg-white border border-stone-200 rounded-xl px-5 py-3.5 shadow-xs">
        <a href="{{ route('work-orders.show', $workOrder) }}" wire:navigate class="text-xs font-semibold text-stone-600 hover:text-stone-900">
            &larr; Kembali ke Detail Tiket
        </a>
        <button
            type="button"
            onclick="window.print()"
            class="h-9 px-4 rounded-lg bg-[#172620] hover:bg-[#21362D] text-white text-xs font-semibold inline-flex items-center gap-2 cursor-pointer"
        >
            <span>Cetak Dokumen (A4)</span>
        </button>
    </div>

    <!-- Lembar Dokumen SPK -->
    <div class="bg-white border border-stone-300 rounded-xl p-8 sm:p-10 space-y-6 text-stone-900">
        <!-- Kop SPK -->
        <div class="flex items-start justify-between border-b-2 border-stone-900 pb-5">
            <div>
                <div class="flex items-center gap-2.5">
                    <span class="px-2 py-0.5 rounded bg-[#172620] text-[#C89B54] font-extrabold text-xs">E1</span>
                    <span class="font-bold text-base tracking-tight">1SOUVENIR WORKSHOP</span>
                </div>
                <p class="text-xs text-stone-500 mt-1">
                    {{ $workOrder->type === 'rnd' ? 'LEMBAR KERJA PURWARUPA & SAMPEL R&D' : 'SURAT PERINTAH KERJA (SPK) PRODUKSI' }}
                </p>
            </div>
            <div class="text-right">
                <span class="text-[10px] font-mono uppercase text-stone-400 block">Nomor Tiket</span>
                <span class="font-mono text-lg font-bold tracking-tight">{{ $workOrder->ticket_code }}</span>
                <span class="text-[11px] font-mono text-stone-500 block mt-0.5">
                    Terbit: {{ $workOrder->created_at->format('d/m/Y') }}
                </span>
            </div>
        </div>

        <!-- Informasi Utama -->
        <div class="grid grid-cols-2 gap-4 text-sm border-b border-stone-200 pb-5">
            <div>
                <span class="text-[11px] font-mono uppercase text-stone-400 block">Klien / Instansi</span>
                <p class="font-bold text-stone-900 mt-0.5">{{ $workOrder->client_name }}</p>
            </div>
            <div>
                <span class="text-[11px] font-mono uppercase text-stone-400 block">Target Selesai (Deadline)</span>
                <p class="font-mono font-bold text-stone-900 mt-0.5">
                    {{ $workOrder->deadline ? $workOrder->deadline->format('d F Y') : 'Menyesuaikan' }}
                </p>
            </div>
            <div>
                <span class="text-[11px] font-mono uppercase text-stone-400 block">Nama Produk</span>
                <p class="font-semibold text-stone-900 mt-0.5">{{ $workOrder->product_name }}</p>
            </div>
            <div>
                <span class="text-[11px] font-mono uppercase text-stone-400 block">Material &amp; Kuantitas</span>
                <p class="font-semibold text-stone-900 mt-0.5">
                    {{ $workOrder->material ?: '—' }} &middot; <span class="font-mono">{{ number_format($workOrder->quantity) }} pcs</span>
                </p>
            </div>
        </div>

        <!-- Instruksi & Catatan Teknis -->
        <div class="space-y-2">
            <span class="text-[11px] font-mono uppercase text-stone-500 font-semibold block">
                Instruksi Teknis &amp; Finishing
            </span>
            <div class="p-4 rounded-lg border border-stone-200 bg-stone-50/60 text-sm whitespace-pre-line min-h-24 leading-relaxed">
                {{ $workOrder->notes ?: 'Sesuai standar spesifikasi desain terlampir.' }}
            </div>
        </div>

        <!-- Lampiran Visual (Jika Ada) -->
        @if ($workOrder->attachments->isNotEmpty())
            <div class="space-y-2.5">
                <span class="text-[11px] font-mono uppercase text-stone-500 font-semibold block">
                    Referensi Desain / Mockup ({{ $workOrder->attachments->count() }})
                </span>
                <div class="grid grid-cols-2 gap-4">
                    @foreach ($workOrder->attachments->take(2) as $file)
                        <div class="border border-stone-200 rounded-lg overflow-hidden">
                            <img src="{{ Storage::url($file->file_path) }}" alt="{{ $file->file_name }}" class="w-full h-44 object-contain bg-stone-50">
                            <p class="px-3 py-1.5 text-[11px] text-stone-600 border-t border-stone-200 truncate">
                                {{ $file->caption ?: $file->file_name }}
                            </p>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        <!-- Kolom Paraf / Tanda Tangan Workshop -->
        <div class="pt-6 grid grid-cols-3 gap-6 text-center text-xs">
            <div>
                <p class="text-stone-500 mb-14">Dibuat Oleh (Admin / CS)</p>
                <div class="border-t border-stone-400 pt-1.5 font-semibold">{{ $workOrder->user->name }}</div>
            </div>
            <div>
                <p class="text-stone-500 mb-14">Kepala R&amp;D / Produksi</p>
                <div class="border-t border-stone-400 pt-1.5 text-stone-400">( .................................... )</div>
            </div>
            <div>
                <p class="text-stone-500 mb-14">Quality Control (QC)</p>
                <div class="border-t border-stone-400 pt-1.5 text-stone-400">( .................................... )</div>
            </div>
        </div>
    </div>
</div>