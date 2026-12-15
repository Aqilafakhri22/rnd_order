<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Company Support — E-ONE 1Souvenir')] class extends Component
{
    public string $category = 'teknis';
    public string $priority = 'normal';
    public string $subject = '';
    public string $message = '';

    public string $statusFilter = 'all';
    public ?int $selectedTicketId = null;
    public string $adminNote = '';

    public ?int $deletingTicketId = null;
    public string $deletingTicketCode = '';

    public function submitTicket(): void
    {
        $validated = $this->validate([
            'category' => ['required', 'in:teknis,akses,anggaran,operasional,lainnya'],
            'priority' => ['required', 'in:rendah,normal,mendesak'],
            'subject' => ['required', 'string', 'min:5', 'max:150'],
            'message' => ['required', 'string', 'min:10', 'max:2000'],
        ], [
            'subject.required' => 'Judul kendala wajib diisi.',
            'subject.min' => 'Judul minimal 5 karakter.',
            'message.required' => 'Deskripsi kendala wajib diisi.',
            'message.min' => 'Jelaskan kendala minimal 10 karakter.',
        ]);

        $user = Auth::user();
        if (! $user) {
            abort(403);
        }

        $ticketCode = 'SUP-' . now()->timezone('Asia/Jakarta')->format('Ymd') . '-' . strtoupper(substr(uniqid(), -4));

        DB::table('support_tickets')->insert([
            'ticket_code' => $ticketCode,
            'user_id' => $user->id,
            'category' => $validated['category'],
            'priority' => $validated['priority'],
            'status' => 'open',
            'subject' => $validated['subject'],
            'message' => $validated['message'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->reset(['subject', 'message']);
        $this->category = 'teknis';
        $this->priority = 'normal';

        unset($this->tickets);
        session()->flash('success', "Laporan [{$ticketCode}] berhasil disimpan dan bisa dipantau di daftar tiket.");
    }

    public function openTicket(int $ticketId): void
    {
        $ticket = $this->findAccessibleTicket($ticketId);
        if (! $ticket) {
            abort(403);
        }

        $this->selectedTicketId = $ticket->id;
        $this->adminNote = (string) ($ticket->admin_note ?? '');
    }

    public function closeTicketModal(): void
    {
        $this->selectedTicketId = null;
        $this->adminNote = '';
    }

    public function updateStatus(int $ticketId, string $status): void
    {
        $this->ensureAdmin();

        if (! in_array($status, ['open', 'proses', 'selesai'], true)) {
            return;
        }

        $updated = DB::table('support_tickets')
            ->where('id', $ticketId)
            ->update([
                'status' => $status,
                'admin_note' => trim($this->adminNote) !== '' ? trim($this->adminNote) : null,
                'updated_at' => now(),
            ]);

        if ($updated) {
            $this->closeTicketModal();
            unset($this->tickets, $this->selectedTicket);
            session()->flash('success', 'Status laporan berhasil diperbarui.');
        }
    }

    public function confirmDelete(int $ticketId): void
    {
        $ticket = $this->findDeletableTicket($ticketId);
        if (! $ticket) {
            abort(403);
        }

        $this->deletingTicketId = $ticket->id;
        $this->deletingTicketCode = (string) $ticket->ticket_code;
    }

    public function cancelDelete(): void
    {
        $this->deletingTicketId = null;
        $this->deletingTicketCode = '';
    }

    public function deleteTicket(): void
    {
        if (! $this->deletingTicketId) {
            return;
        }

        $ticket = $this->findDeletableTicket($this->deletingTicketId);
        if (! $ticket) {
            abort(403);
        }

        $code = $ticket->ticket_code;
        DB::table('support_tickets')->where('id', $ticket->id)->delete();

        if ($this->selectedTicketId === $ticket->id) {
            $this->closeTicketModal();
        }

        $this->deletingTicketId = null;
        $this->deletingTicketCode = '';

        unset($this->tickets, $this->selectedTicket);
        session()->flash('success', "Laporan [{$code}] berhasil dihapus.");
    }

    #[Computed]
    public function isAdmin(): bool
    {
        $user = Auth::user();

        return ($user?->role ?? null) === 'admin'
            || ($user && method_exists($user, 'isAdmin') && $user->isAdmin());
    }

    #[Computed]
    public function tickets()
    {
        $user = Auth::user();
        if (! $user) {
            return collect();
        }

        $query = DB::table('support_tickets as t')
            ->join('users as u', 'u.id', '=', 't.user_id')
            ->select([
                't.*',
                'u.name as sender_name',
                'u.email as sender_email',
                'u.role as sender_role',
            ]);

        if (! $this->isAdmin) {
            $query->where('t.user_id', $user->id);
        }

        if (in_array($this->statusFilter, ['open', 'proses', 'selesai'], true)) {
            $query->where('t.status', $this->statusFilter);
        }

        return $query->orderByDesc('t.created_at')->limit(50)->get();
    }

    #[Computed]
    public function selectedTicket()
    {
        if (! $this->selectedTicketId) {
            return null;
        }

        return $this->findAccessibleTicket($this->selectedTicketId);
    }

    private function findAccessibleTicket(int $ticketId): ?object
    {
        $user = Auth::user();
        if (! $user) {
            return null;
        }

        $query = DB::table('support_tickets as t')
            ->join('users as u', 'u.id', '=', 't.user_id')
            ->select([
                't.*',
                'u.name as sender_name',
                'u.email as sender_email',
                'u.role as sender_role',
            ])
            ->where('t.id', $ticketId);

        if (! $this->isAdmin) {
            $query->where('t.user_id', $user->id);
        }

        return $query->first();
    }

    private function findDeletableTicket(int $ticketId): ?object
    {
        $user = Auth::user();
        if (! $user) {
            return null;
        }

        $query = DB::table('support_tickets')->where('id', $ticketId);

        if (! $this->isAdmin) {
            $query->where('user_id', $user->id);
        }

        return $query->first();
    }

    private function ensureAdmin(): void
    {
        if (! $this->isAdmin) {
            abort(403, 'Hanya Administrator yang dapat mengubah status tiket.');
        }
    }
};
?>

<div class="p-4 sm:p-6 max-w-6xl mx-auto space-y-5">
    <style>
        @keyframes ticketRowIn {
            from {
                opacity: 0;
                transform: translateY(6px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
        .ticket-row-anim {
            animation: ticketRowIn 0.26s cubic-bezier(0.16, 1, 0.3, 1) both;
        }
    </style>

    <!-- Hero Banner Company Support -->
    <div class="relative rounded-2xl bg-gradient-to-br from-[#13201B] via-[#1B2E26] to-[#233B31] text-white px-5 sm:px-6 py-5 overflow-hidden shadow-md border border-[#C89B54]/20">
        <div class="absolute -top-16 -right-12 w-72 h-72 rounded-full bg-[#C89B54]/20 blur-3xl pointer-events-none"></div>
        <div class="absolute -bottom-20 left-1/3 w-72 h-48 rounded-full bg-[#9EE2C4]/10 blur-3xl pointer-events-none"></div>
        <div
            class="absolute inset-0 opacity-15 pointer-events-none"
            style="background-image: radial-gradient(#C89B54 1px, transparent 1px); background-size: 18px 18px;"
        ></div>

        <div class="relative z-10 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div class="space-y-1">
                <span class="inline-flex items-center gap-2 px-2.5 py-0.5 rounded-full bg-white/10 border border-white/10 text-[10px] font-mono uppercase tracking-widest text-[#E5C185] font-semibold">
                    <span class="w-1.5 h-1.5 rounded-full bg-[#9EE2C4]"></span>
                    Pusat Bantuan Internal
                </span>
                <h1 class="text-lg sm:text-xl font-extrabold tracking-tight text-white">
                    Company Support &amp; Layanan Tim
                </h1>
                <p class="text-xs text-stone-300/80 max-w-2xl">
                    Kirim laporan kendala dan pantau statusnya langsung di sistem E-ONE.
                </p>
            </div>

            <div class="inline-flex items-center gap-2 px-3.5 py-2 rounded-xl bg-white/10 border border-white/15 text-xs text-stone-200 self-start sm:self-auto shrink-0">
                <span class="w-2 h-2 rounded-full bg-[#9EE2C4] animate-pulse"></span>
                <span class="font-semibold">{{ $this->isAdmin ? 'Mode Admin (Semua Tiket)' : 'Tiket Saya' }}</span>
            </div>
        </div>
    </div>

    <!-- Banner Notifikasi -->
    @if (session('success'))
        <div
            x-data="{ show: true }"
            x-init="setTimeout(() => show = false, 5000)"
            x-show="show"
            x-transition:enter="transition ease-out duration-250"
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
            <button type="button" @click="show = false" class="text-[#C89B54] font-bold uppercase text-[11px] px-2 py-1 cursor-pointer hover:text-white transition">
                OK
            </button>
        </div>
    @endif

    <!-- Form Laporan Kendala & FAQ -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
        <!-- Form Kirim Laporan (7 Kolom) -->
        <div class="lg:col-span-7 bg-white border border-stone-200/90 rounded-2xl p-5 sm:p-6 shadow-2xs space-y-4">
            <div class="border-b border-stone-100 pb-3.5">
                <h2 class="text-base font-extrabold text-stone-900">Kirim Laporan / Permintaan Bantuan</h2>
                <p class="text-xs text-stone-500 mt-0.5">
                    Laporan akan tercatat atas nama <strong class="text-stone-800">{{ auth()->user()?->name }}</strong> ({{ auth()->user()?->email }}).
                </p>
            </div>

            <form wire:submit="submitTicket" class="space-y-4">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                    <div>
                        <label class="block text-xs font-bold text-stone-800 mb-1.5">Kategori <span class="text-red-500">*</span></label>
                        <select
                            wire:model="category"
                            class="w-full h-10 px-3 rounded-xl border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 transition"
                        >
                            <option value="teknis">Kendala Teknis / Bug Sistem</option>
                            <option value="akses">Akun &amp; Hak Akses</option>
                            <option value="anggaran">Anggaran &amp; Pembelian</option>
                            <option value="operasional">Pekerjaan R&amp;D / QC</option>
                            <option value="lainnya">Lainnya</option>
                        </select>
                        @error('category') <p class="text-[11px] text-red-600 mt-1">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-stone-800 mb-1.5">Tingkat Urgensi <span class="text-red-500">*</span></label>
                        <select
                            wire:model="priority"
                            class="w-full h-10 px-3 rounded-xl border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 transition"
                        >
                            <option value="rendah">Rendah — Pertanyaan / Saran</option>
                            <option value="normal">Normal — Kendala Harian</option>
                            <option value="mendesak">Mendesak — Menghambat Operasional</option>
                        </select>
                        @error('priority') <p class="text-[11px] text-red-600 mt-1">{{ $message }}</p> @enderror
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-bold text-stone-800 mb-1.5">Judul Kendala <span class="text-red-500">*</span></label>
                    <input
                        wire:model="subject"
                        type="text"
                        placeholder="Contoh: Tidak bisa menambahkan item pada Anggaran"
                        class="w-full h-10 px-3.5 rounded-xl border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 transition"
                    >
                    @error('subject') <p class="text-[11px] text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-xs font-bold text-stone-800 mb-1.5">Detail Penjelasan <span class="text-red-500">*</span></label>
                    <textarea
                        wire:model="message"
                        rows="4"
                        placeholder="Jelaskan kronologi kendala, kode tiket/anggaran terkait, atau halaman yang diakses..."
                        class="w-full p-3.5 rounded-xl border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 resize-none transition"
                    ></textarea>
                    @error('message') <p class="text-[11px] text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>

                <div class="pt-1 flex justify-end">
                    <button
                        type="submit"
                        wire:loading.attr="disabled"
                        wire:target="submitTicket"
                        class="h-10 px-5 rounded-xl bg-[#172620] hover:bg-[#21362D] active:scale-95 text-white text-xs font-bold flex items-center gap-2 shadow-sm transition-all duration-200 cursor-pointer disabled:opacity-60"
                    >
                        <span wire:loading.remove wire:target="submitTicket">Kirim Laporan Support</span>
                        <span wire:loading wire:target="submitTicket">Mengirim...</span>
                    </button>
                </div>
            </form>
        </div>

        <!-- FAQ Accordion (5 Kolom) -->
        <div
            x-data="{ openFaq: 1 }"
            class="lg:col-span-5 bg-white border border-stone-200/90 rounded-2xl p-5 sm:p-6 shadow-2xs space-y-3"
        >
            <div class="border-b border-stone-100 pb-3.5">
                <h2 class="text-base font-extrabold text-stone-900">Pertanyaan Umum (FAQ)</h2>
                <p class="text-xs text-stone-500 mt-0.5">Panduan cepat penggunaan sistem E-ONE.</p>
            </div>

            <div class="divide-y divide-stone-100">
                <div class="py-3">
                    <button type="button" @click="openFaq = openFaq === 1 ? null : 1" class="w-full flex items-center justify-between gap-2 text-left text-xs font-bold text-stone-900 cursor-pointer">
                        <span>Apa beda Anggaran dan Pembelian Langsung?</span>
                        <span class="text-stone-400 font-mono transition-transform duration-200" :class="openFaq === 1 ? 'rotate-180 text-[#172620]' : ''" x-text="openFaq === 1 ? '−' : '+'"></span>
                    </button>
                    <div x-show="openFaq === 1" x-collapse class="text-xs text-stone-600 mt-2 leading-relaxed">
                        <strong>Anggaran</strong> memiliki batas pagu dana (limit) yang pemakaiannya dicatat bertahap. <strong>Pembelian Langsung</strong> untuk belanja sekali transaksi tanpa pagu limit.
                    </div>
                </div>

                <div class="py-3">
                    <button type="button" @click="openFaq = openFaq === 2 ? null : 2" class="w-full flex items-center justify-between gap-2 text-left text-xs font-bold text-stone-900 cursor-pointer">
                        <span>Kenapa saya tidak bisa membuka menu Tim &amp; Akses?</span>
                        <span class="text-stone-400 font-mono transition-transform duration-200" :class="openFaq === 2 ? 'rotate-180 text-[#172620]' : ''" x-text="openFaq === 2 ? '−' : '+'"></span>
                    </button>
                    <div x-show="openFaq === 2" x-collapse class="text-xs text-stone-600 mt-2 leading-relaxed">
                        Menu <strong>Tim &amp; Akses</strong> dikunci khusus untuk role <strong>Administrator</strong>.
                    </div>
                </div>

                <div class="py-3">
                    <button type="button" @click="openFaq = openFaq === 3 ? null : 3" class="w-full flex items-center justify-between gap-2 text-left text-xs font-bold text-stone-900 cursor-pointer">
                        <span>Siapa yang bisa membaca laporan support saya?</span>
                        <span class="text-stone-400 font-mono transition-transform duration-200" :class="openFaq === 3 ? 'rotate-180 text-[#172620]' : ''" x-text="openFaq === 3 ? '−' : '+'"></span>
                    </button>
                    <div x-show="openFaq === 3" x-collapse class="text-xs text-stone-600 mt-2 leading-relaxed">
                        Anda dapat memantau laporan milik sendiri di tabel di bawah, sedangkan <strong>Administrator</strong> dapat membaca seluruh laporan tim dan memperbarui statusnya.
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Daftar Laporan Support (Bisa Dibaca & Dihapus) -->
    <div class="bg-white border border-stone-200/90 rounded-2xl p-5 sm:p-6 shadow-2xs space-y-4">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-stone-100 pb-3.5">
            <div>
                <h2 class="text-base font-extrabold text-stone-900">
                    {{ $this->isAdmin ? 'Semua Laporan Support Masuk' : 'Riwayat Laporan Support Saya' }}
                </h2>
                <p class="text-xs text-stone-500 mt-0.5">Klik "Baca" untuk melihat detail lengkap dan catatan tindak lanjut.</p>
            </div>

            <div class="flex items-center gap-1.5 flex-wrap">
                @foreach (['all' => 'Semua', 'open' => 'Open', 'proses' => 'Proses', 'selesai' => 'Selesai'] as $key => $label)
                    <button
                        type="button"
                        wire:click="$set('statusFilter', '{{ $key }}')"
                        class="px-3 py-1.5 rounded-xl text-xs font-bold border transition-all duration-200 active:scale-95 cursor-pointer {{ $statusFilter === $key ? 'bg-[#172620] text-white border-[#172620] shadow-xs' : 'bg-stone-50 text-stone-600 border-stone-200 hover:bg-stone-100' }}"
                    >
                        {{ $label }}
                    </button>
                @endforeach
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse text-xs">
                <thead>
                    <tr class="border-b border-stone-200 text-[11px] font-mono uppercase text-stone-400">
                        <th class="py-2.5 pr-3">Kode</th>
                        <th class="py-2.5 px-3">Judul</th>
                        @if ($this->isAdmin)
                            <th class="py-2.5 px-3">Pelapor</th>
                        @endif
                        <th class="py-2.5 px-3">Urgensi</th>
                        <th class="py-2.5 px-3">Status</th>
                        <th class="py-2.5 pl-3 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-stone-100">
                    @forelse ($this->tickets as $ticket)
                        @php
                            $badgeStatus = match ($ticket->status) {
                                'selesai' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
                                'proses' => 'bg-amber-50 text-amber-800 border-amber-200',
                                default => 'bg-stone-100 text-stone-700 border-stone-200',
                            };
                        @endphp
                        <tr wire:key="ticket-row-{{ $ticket->id }}" class="hover:bg-stone-50/80 transition-colors duration-150 ticket-row-anim">
                            <td class="py-3 pr-3 font-mono text-[11px] font-bold text-stone-700 whitespace-nowrap">{{ $ticket->ticket_code }}</td>
                            <td class="py-3 px-3 font-bold text-stone-900">{{ $ticket->subject }}</td>
                            @if ($this->isAdmin)
                                <td class="py-3 px-3 text-stone-600 whitespace-nowrap">{{ $ticket->sender_name }}</td>
                            @endif
                            <td class="py-3 px-3 capitalize text-stone-600 whitespace-nowrap">{{ $ticket->priority }}</td>
                            <td class="py-3 px-3 whitespace-nowrap">
                                <span class="px-2 py-0.5 rounded-md text-[10px] font-bold border uppercase transition-colors duration-200 {{ $badgeStatus }}">
                                    {{ $ticket->status }}
                                </span>
                            </td>
                            <td class="py-3 pl-3 text-right whitespace-nowrap">
                                <div class="inline-flex items-center gap-1.5">
                                    <button
                                        type="button"
                                        wire:click="openTicket({{ $ticket->id }})"
                                        class="px-3 py-1.5 rounded-lg bg-stone-100 hover:bg-stone-200 active:scale-95 text-stone-800 font-bold text-[11px] transition-all duration-150 cursor-pointer"
                                    >
                                        Baca
                                    </button>
                                    <button
                                        type="button"
                                        wire:click="confirmDelete({{ $ticket->id }})"
                                        class="px-3 py-1.5 rounded-lg bg-red-50 hover:bg-red-100 active:scale-95 text-red-600 border border-red-200/80 font-bold text-[11px] transition-all duration-150 cursor-pointer"
                                    >
                                        Hapus
                                    </button>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $this->isAdmin ? 6 : 5 }}" class="py-6 text-center text-stone-400">
                                Belum ada laporan support pada filter ini.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <!-- Modal Baca Detail Tiket (Smooth Animation + Auto Close on Status Update + X Button) -->
    @if ($this->selectedTicket)
        @php $detail = $this->selectedTicket; @endphp
        <div
            x-data="{
                open: false,
                closing: false,
                closeAnimated(after = null) {
                    if (this.closing) return;
                    this.closing = true;
                    this.open = false;
                    setTimeout(() => {
                        if (typeof after === 'function') {
                            after();
                        } else {
                            $wire.closeTicketModal();
                        }
                    }, 200);
                }
            }"
            x-init="$nextTick(() => open = true)"
            @keydown.escape.window="closeAnimated()"
            class="fixed inset-0 z-50 flex items-center justify-center p-4"
        >
            <div
                x-show="open"
                x-transition:enter="transition ease-out duration-220"
                x-transition:enter-start="opacity-0"
                x-transition:enter-end="opacity-100"
                x-transition:leave="transition ease-in duration-180"
                x-transition:leave-start="opacity-100"
                x-transition:leave-end="opacity-0"
                @click="closeAnimated()"
                class="fixed inset-0 bg-stone-950/60 backdrop-blur-[2px]"
            ></div>

            <div
                x-show="open"
                x-transition:enter="transition ease-out duration-260"
                x-transition:enter-start="opacity-0 scale-95 translate-y-3"
                x-transition:enter-end="opacity-100 scale-100 translate-y-0"
                x-transition:leave="transition ease-in duration-180"
                x-transition:leave-start="opacity-100 scale-100 translate-y-0"
                x-transition:leave-end="opacity-0 scale-95 translate-y-2"
                class="relative z-10 bg-white border border-stone-200 rounded-2xl w-full max-w-lg overflow-hidden shadow-2xl"
            >
                <div class="px-5 py-4 border-b border-stone-100 flex items-center justify-between gap-3 bg-stone-50">
                    <div class="min-w-0">
                        <p class="text-[11px] font-mono font-bold text-stone-500">{{ $detail->ticket_code }}</p>
                        <h3 class="text-sm font-extrabold text-stone-900 truncate">{{ $detail->subject }}</h3>
                    </div>
                    <button
                        type="button"
                        @click="closeAnimated()"
                        aria-label="Tutup modal"
                        title="Tutup"
                        class="group w-8 h-8 rounded-xl border border-stone-200 bg-white text-stone-500 hover:text-stone-900 hover:border-stone-300 hover:bg-stone-100 active:scale-90 flex items-center justify-center transition-all duration-200 cursor-pointer shrink-0"
                    >
                        <svg class="w-4 h-4 transition-transform duration-300 group-hover:rotate-90" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <div class="p-5 space-y-4 text-xs">
                    <div class="flex flex-wrap gap-2 text-[11px] text-stone-600">
                        <span class="px-2.5 py-1 rounded-lg bg-stone-100 font-semibold">Pelapor: {{ $detail->sender_name }} ({{ $detail->sender_email }})</span>
                        <span class="px-2.5 py-1 rounded-lg bg-stone-100 font-semibold">Kategori: {{ $detail->category }}</span>
                        <span class="px-2.5 py-1 rounded-lg bg-stone-100 font-semibold">Urgensi: {{ $detail->priority }}</span>
                    </div>

                    <div class="p-3.5 rounded-xl bg-stone-50 border border-stone-200/80 text-stone-800 whitespace-pre-line leading-relaxed">
                        {{ $detail->message }}
                    </div>

                    @if ($this->isAdmin)
                        <div class="space-y-2 pt-2 border-t border-stone-100">
                            <label class="block text-xs font-bold text-stone-800">Catatan Admin</label>
                            <textarea
                                wire:model="adminNote"
                                rows="2"
                                placeholder="Tulis tindak lanjut atau alasan status..."
                                class="w-full p-2.5 rounded-xl border border-stone-300 text-xs outline-none focus:border-[#172620] transition"
                            ></textarea>
                            <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
                                <button
                                    type="button"
                                    :disabled="closing"
                                    @click="closeAnimated(() => $wire.confirmDelete({{ $detail->id }}))"
                                    class="px-3 py-1.5 rounded-lg bg-red-50 hover:bg-red-100 text-red-600 border border-red-200 font-bold transition active:scale-95 cursor-pointer disabled:opacity-60"
                                >
                                    Hapus Laporan
                                </button>
                                <div class="flex flex-wrap gap-2">
                                    <button
                                        type="button"
                                        :disabled="closing"
                                        @click="closeAnimated(() => $wire.updateStatus({{ $detail->id }}, 'open'))"
                                        class="px-3 py-1.5 rounded-lg border border-stone-300 hover:bg-stone-50 font-bold transition active:scale-95 cursor-pointer disabled:opacity-60"
                                    >
                                        Set Open
                                    </button>
                                    <button
                                        type="button"
                                        :disabled="closing"
                                        @click="closeAnimated(() => $wire.updateStatus({{ $detail->id }}, 'proses'))"
                                        class="px-3 py-1.5 rounded-lg bg-amber-600 hover:bg-amber-700 text-white font-bold transition active:scale-95 cursor-pointer disabled:opacity-60"
                                    >
                                        Proses
                                    </button>
                                    <button
                                        type="button"
                                        :disabled="closing"
                                        @click="closeAnimated(() => $wire.updateStatus({{ $detail->id }}, 'selesai'))"
                                        class="px-3 py-1.5 rounded-lg bg-[#172620] hover:bg-[#21362D] text-white font-bold transition active:scale-95 cursor-pointer disabled:opacity-60"
                                    >
                                        Selesai
                                    </button>
                                </div>
                            </div>
                        </div>
                    @elseif ($detail->admin_note)
                        <div class="p-3 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-900">
                            <p class="font-bold text-[11px] mb-0.5">Catatan Admin:</p>
                            <p>{{ $detail->admin_note }}</p>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @endif

    <!-- Modal Konfirmasi Hapus (Smooth Animation) -->
    @if ($deletingTicketId)
        <div
            x-data="{ open: false }"
            x-init="$nextTick(() => open = true)"
            @keydown.escape.window="open = false; setTimeout(() => $wire.cancelDelete(), 160)"
            class="fixed inset-0 z-50 flex items-center justify-center p-4"
        >
            <div
                x-show="open"
                x-transition:enter="transition ease-out duration-180"
                x-transition:enter-start="opacity-0"
                x-transition:enter-end="opacity-100"
                x-transition:leave="transition ease-in duration-140"
                x-transition:leave-start="opacity-100"
                x-transition:leave-end="opacity-0"
                @click="open = false; setTimeout(() => $wire.cancelDelete(), 160)"
                class="fixed inset-0 bg-stone-950/60 backdrop-blur-[2px]"
            ></div>

            <div
                x-show="open"
                x-transition:enter="transition ease-out duration-220"
                x-transition:enter-start="opacity-0 scale-95 translate-y-2"
                x-transition:enter-end="opacity-100 scale-100 translate-y-0"
                x-transition:leave="transition ease-in duration-140"
                x-transition:leave-start="opacity-100 scale-100 translate-y-0"
                x-transition:leave-end="opacity-0 scale-95 translate-y-2"
                class="relative z-10 bg-white border border-stone-200 rounded-2xl w-full max-w-sm p-5 shadow-2xl space-y-4"
            >
                <div class="space-y-1">
                    <h3 class="text-sm font-extrabold text-stone-900">Hapus Laporan Support?</h3>
                    <p class="text-xs text-stone-600 leading-relaxed">
                        Laporan <span class="font-mono font-bold text-stone-900">{{ $deletingTicketCode }}</span> akan dihapus permanen dari database.
                    </p>
                </div>

                <div class="flex items-center justify-end gap-2">
                    <button
                        type="button"
                        @click="open = false; setTimeout(() => $wire.cancelDelete(), 160)"
                        class="px-3.5 py-2 rounded-xl border border-stone-300 text-xs font-bold text-stone-700 hover:bg-stone-50 transition active:scale-95 cursor-pointer"
                    >
                        Batal
                    </button>
                    <button
                        type="button"
                        wire:click="deleteTicket"
                        wire:loading.attr="disabled"
                        wire:target="deleteTicket"
                        class="px-4 py-2 rounded-xl bg-red-600 hover:bg-red-700 text-white text-xs font-bold transition active:scale-95 cursor-pointer disabled:opacity-60"
                    >
                        <span wire:loading.remove wire:target="deleteTicket">Ya, Hapus</span>
                        <span wire:loading wire:target="deleteTicket">Menghapus...</span>
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>