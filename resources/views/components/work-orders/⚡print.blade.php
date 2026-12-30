<?php

use App\Models\Budget;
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

        $this->workOrder = $workOrder->load([
            'user',
            'peminta',
            'pic',
            'attachments' => fn ($q) => $q->latest(),
        ]);
    }

    public function with(): array
    {
        $relatedBudgets = class_exists(Budget::class)
            ? Budget::with(['items'])
                ->where('work_order_id', $this->workOrder->id)
                ->get()
            : collect();

        $budgetItems = $relatedBudgets->flatMap(fn ($b) => $b->items->map(fn ($item) => [
            'code' => $b->code,
            'name' => $item->item_name,
            'amount' => (int) $item->amount,
        ]))->values();

        $totalBiaya = (int) $relatedBudgets->sum(fn ($b) => $b->totalUsed());

        return [
            'detailUrl' => route('work-orders.show', $this->workOrder),
            'budgetItems' => $budgetItems,
            'totalBiaya' => $totalBiaya,
            'printedAt' => now('Asia/Jakarta')->locale('id')->translatedFormat('d M Y, H:i') . ' WIB',
        ];
    }
};
?>

<div class="max-w-3xl mx-auto p-6 sm:p-10 print:p-0 print:max-w-none">
    <!-- Aturan CSS Khusus Cetak A4 -->
    <style>
        @page {
            size: A4 portrait;
            margin: 12mm;
        }
        @media print {
            body * {
                visibility: hidden;
            }
            #spk-sheet,
            #spk-sheet * {
                visibility: visible;
            }
            #spk-sheet {
                position: fixed;
                inset: 0;
                width: 100%;
                border: none !important;
                border-radius: 0 !important;
                box-shadow: none !important;
                padding: 0 !important;
                margin: 0 !important;
            }
            .no-print {
                display: none !important;
            }
        }
    </style>

    <!-- Bar Kontrol (Hilang saat diprint) -->
    <div class="no-print mb-6 flex flex-wrap items-center justify-between gap-3 bg-[#172620] text-white rounded-2xl px-5 py-3.5 shadow-md">
        <a href="{{ route('work-orders.show', $workOrder) }}" wire:navigate class="text-xs font-bold text-stone-200 hover:text-white inline-flex items-center gap-1.5 transition">
            <span>&larr; Kembali ke Detail Tiket</span>
        </a>
        <div class="flex items-center gap-2.5">
            <span class="text-[11px] text-stone-300 hidden sm:inline">Format A4 &bull; Dilengkapi QR Workshop</span>
            <button
                type="button"
                onclick="window.print()"
                class="h-9 px-4 rounded-xl bg-[#9EE2C4] hover:bg-[#b5ebd3] active:scale-95 text-[#11241C] text-xs font-extrabold inline-flex items-center gap-2 cursor-pointer transition"
            >
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6.72 13.829c-.24.03-.48.062-.72.096m.72-.096a42.415 42.415 0 0 1 10.56 0m-10.56 0L6.34 18m10.94-4.171c.24.03.48.062.72.096m-.72-.096L17.66 18m0 0 .229 2.523a1.125 1.125 0 0 1-1.12 1.227H7.231c-.662 0-1.18-.568-1.12-1.227L6.34 18m11.318 0h1.091A2.25 2.25 0 0 0 21 15.75V9.456c0-1.081-.768-2.015-1.837-2.175a48.055 48.055 0 0 0-1.913-.247M6.34 18H5.25A2.25 2.25 0 0 1 3 15.75V9.456c0-1.081.768-2.015 1.837-2.175a48.041 48.041 0 0 1 1.913-.247m10.5 0a48.536 48.536 0 0 0-10.5 0m10.5 0V3.375c0-.621-.504-1.125-1.125-1.125h-8.25c-.621 0-1.125.504-1.125 1.125v3.659M18 10.5h.008v.008H18V10.5Zm-3 0h.008v.008H15V10.5Z" />
                </svg>
                <span>Cetak Dokumen (A4)</span>
            </button>
        </div>
    </div>

    <!-- Lembar Dokumen SPK -->
    <div id="spk-sheet" class="bg-white border border-stone-300 rounded-2xl p-8 sm:p-10 space-y-5 text-stone-900 shadow-xs">
        <!-- Kop SPK + QR Code -->
        <div class="flex items-start justify-between gap-4 border-b-2 border-stone-900 pb-4">
            <div>
                <div class="flex items-center gap-2.5">
                    <span class="px-2 py-0.5 rounded bg-[#172620] text-[#C89B54] font-extrabold text-xs">E1</span>
                    <span class="font-extrabold text-base tracking-tight">1SOUVENIR WORKSHOP</span>
                </div>
                <p class="text-xs font-semibold text-stone-600 mt-1">
                    {{ $workOrder->type === 'rnd' ? 'LEMBAR KERJA PURWARUPA & SAMPEL R&D' : 'SURAT PERINTAH KERJA (SPK) PRODUKSI' }}
                </p>
                <div class="mt-2 inline-flex items-center gap-2 px-2.5 py-0.5 rounded border border-stone-300 bg-stone-50 text-[10px] font-mono uppercase font-bold text-stone-700">
                    <span>Status: {{ $workOrder->statusLabel() }}</span>
                </div>
            </div>

            <div class="flex items-center gap-3.5 text-right">
                <div>
                    <span class="text-[10px] font-mono uppercase text-stone-400 block">Nomor Tiket</span>
                    <span class="font-mono text-lg font-extrabold tracking-tight block">{{ $workOrder->ticket_code }}</span>
                    @if ($workOrder->created_at)
                        <span class="text-[11px] font-mono text-stone-500 block">
                            Terbit: {{ $workOrder->created_at->timezone('Asia/Jakarta')->format('d/m/Y') }}
                        </span>
                    @endif
                    <span class="text-[9px] text-stone-400 block mt-0.5">Scan QR untuk foto HD</span>
                </div>

                <!-- QR Code Otomatis ke Halaman Detail -->
                <div
                    x-data
                    x-init="
                        const renderQr = () => {
                            $refs.qrTarget.innerHTML = '';
                            new QRCode($refs.qrTarget, {
                                text: @js($detailUrl),
                                width: 68,
                                height: 68,
                                colorDark: '#172620',
                                colorLight: '#ffffff',
                                correctLevel: QRCode.CorrectLevel.M
                            });
                        };
                        if (window.QRCode) {
                            renderQr();
                        } else {
                            const s = document.createElement('script');
                            s.src = 'https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js';
                            s.onload = renderQr;
                            document.head.appendChild(s);
                        }
                    "
                    x-ref="qrTarget"
                    class="w-[76px] h-[76px] p-1 rounded-lg border border-stone-300 bg-white flex items-center justify-center shrink-0"
                ></div>
            </div>
        </div>

        <!-- Informasi Utama (Murni Kolom yang Ada di Database) -->
        <div class="grid grid-cols-2 gap-x-6 gap-y-3.5 text-sm border-b border-stone-200 pb-4">
            <div>
                <span class="text-[10px] font-mono uppercase text-stone-400 block">Nama Pekerjaan / Produk</span>
                <p class="font-bold text-stone-900 mt-0.5">{{ $workOrder->product_name }}</p>
            </div>
            <div>
                <span class="text-[10px] font-mono uppercase text-stone-400 block">Dicatat Oleh &amp; Waktu</span>
                <p class="font-semibold text-stone-900 mt-0.5">
                    {{ $workOrder->user?->name ?? 'Sistem' }}
                    @if ($workOrder->created_at)
                        <span class="font-mono text-xs text-stone-500">
                            &middot; {{ $workOrder->created_at->timezone('Asia/Jakarta')->format('d M Y, H:i') }} WIB
                        </span>
                    @endif
                </p>
            </div>
            <div>
                <span class="text-[10px] font-mono uppercase text-stone-400 block">Peminta Pekerjaan</span>
                <p class="font-semibold text-stone-900 mt-0.5">
                    @if ($workOrder->peminta)
                        {{ $workOrder->peminta->name }} <span class="font-mono text-xs text-stone-500">({{ $workOrder->peminta->inisial }})</span>
                    @else
                        {{ $workOrder->client_name ?: '—' }}
                    @endif
                </p>
            </div>
            <div>
                <span class="text-[10px] font-mono uppercase text-stone-400 block">Penanggung Jawab (PIC)</span>
                <p class="font-semibold text-stone-900 mt-0.5">
                    @if ($workOrder->pic)
                        {{ $workOrder->pic->name }} <span class="font-mono text-xs text-stone-500">({{ $workOrder->pic->inisial }})</span>
                    @else
                        <span class="italic text-stone-400">Belum ditentukan</span>
                    @endif
                </p>
            </div>
        </div>

        <!-- Keterangan & Spesifikasi Teknis -->
        <div class="space-y-1.5">
            <span class="text-[10px] font-mono uppercase text-stone-500 font-bold block">
                Keterangan &amp; Instruksi Pengerjaan
            </span>
            <div class="p-3.5 rounded-lg border border-stone-200 bg-stone-50/70 text-xs sm:text-sm whitespace-pre-line min-h-24 leading-relaxed">
                {{ $workOrder->notes ?: 'Tidak ada keterangan tambahan.' }}
            </div>
        </div>

        <!-- Lampiran Visual (Jika Ada) -->
        @if ($workOrder->attachments->isNotEmpty())
            <div class="space-y-2">
                <span class="text-[10px] font-mono uppercase text-stone-500 font-bold block">
                    Referensi Desain / Lampiran ({{ $workOrder->attachments->count() }})
                </span>
                <div class="grid grid-cols-2 gap-3.5">
                    @foreach ($workOrder->attachments->take(2) as $file)
                        <div class="border border-stone-200 rounded-lg overflow-hidden">
                            <img src="{{ Storage::disk('public')->url($file->file_path) }}" alt="{{ $file->file_name }}" class="w-full h-44 object-contain bg-stone-50">
                            <p class="px-3 py-1.5 text-[10px] text-stone-600 border-t border-stone-200 truncate">
                                {{ $file->caption ?: $file->file_name }}
                            </p>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        <!-- Rincian Realisasi Biaya / Material R&D (Jika Ada) -->
        @if ($budgetItems->isNotEmpty())
            <div class="space-y-1.5">
                <div class="flex items-center justify-between">
                    <span class="text-[10px] font-mono uppercase text-stone-500 font-bold">
                        Realisasi Biaya Bahan &amp; Sampel R&amp;D
                    </span>
                    <span class="font-mono text-xs font-extrabold text-stone-900">
                        Total: Rp {{ number_format($totalBiaya, 0, ',', '.') }}
                    </span>
                </div>
                <div class="border border-stone-200 rounded-lg overflow-hidden">
                    <table class="w-full text-xs text-left">
                        <thead class="bg-stone-50 border-b border-stone-200 text-[10px] font-mono uppercase text-stone-500">
                            <tr>
                                <th class="py-1.5 px-3 w-28">Kode</th>
                                <th class="py-1.5 px-3">Uraian Item / Belanja</th>
                                <th class="py-1.5 px-3 text-right w-32">Nominal</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-stone-100">
                            @foreach ($budgetItems as $item)
                                <tr>
                                    <td class="py-1.5 px-3 font-mono text-[11px] font-semibold text-stone-700">{{ $item['code'] }}</td>
                                    <td class="py-1.5 px-3 text-stone-800">{{ $item['name'] }}</td>
                                    <td class="py-1.5 px-3 text-right font-mono font-semibold text-stone-900">
                                        Rp {{ number_format($item['amount'], 0, ',', '.') }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        <!-- Kolom Paraf / Tanda Tangan Workshop -->
        <div class="pt-4 grid grid-cols-3 gap-6 text-center text-xs">
            <div>
                <p class="text-stone-500 mb-12">Peminta / Admin</p>
                <div class="border-t border-stone-400 pt-1.5 font-semibold truncate">
                    {{ $workOrder->peminta?->name ?? $workOrder->user?->name ?? '........................' }}
                </div>
            </div>
            <div>
                <p class="text-stone-500 mb-12">PIC R&amp;D / Produksi</p>
                <div class="border-t border-stone-400 pt-1.5 font-semibold truncate {{ $workOrder->pic ? 'text-stone-900' : 'text-stone-400' }}">
                    {{ $workOrder->pic?->name ?? '( .................................... )' }}
                </div>
            </div>
            <div>
                <p class="text-stone-500 mb-12">Quality Control (QC)</p>
                <div class="border-t border-stone-400 pt-1.5 text-stone-400">( .................................... )</div>
            </div>
        </div>

        <div class="flex items-center justify-between text-[10px] font-mono text-stone-400 border-t border-stone-200 pt-2">
            <span>E-ONE 1Souvenir &bull; Dokumen Workshop</span>
            <span>Dicetak: {{ $printedAt }}</span>
        </div>
    </div>
</div>