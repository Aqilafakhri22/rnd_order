<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

new #[Title('Company Support — E-ONE 1Souvenir')] class extends Component
{
    use WithFileUploads;
    use WithPagination;

    public string $activeStatus = 'all';
    public string $search = '';

    // Form Tiket Baru
    public string $category = 'hardware';
    public string $priority = 'normal';
    public string $subject = '';
    public string $message = '';
    public array $attachments = [];

    // Modal Detail & Balasan
    public bool $showDetailModal = false;
    public ?int $selectedTicketId = null;
    public string $replyMessage = '';
    public array $replyAttachments = [];

    // Modal Konfirmasi Hapus
    public bool $showDeleteModal = false;
    public ?int $deletingTicketId = null;
    public string $deletingTicketCode = '';

    #[Computed]
    public function isAdmin(): bool
    {
        $user = Auth::user();

        return ($user?->role ?? null) === 'admin'
            || ($user && method_exists($user, 'isAdmin') && $user->isAdmin());
    }

    public function canDeleteTicket(?object $ticket): bool
    {
        if (! $ticket) {
            return false;
        }

        if ($this->isAdmin) {
            return true;
        }

        return (int) $ticket->user_id === (int) Auth::id() && $ticket->status === 'open';
    }

    public function setStatus(string $status): void
    {
        $this->activeStatus = $status;
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function removeTempAttachment(int $index): void
    {
        if (isset($this->attachments[$index])) {
            unset($this->attachments[$index]);
            $this->attachments = array_values($this->attachments);
        }
    }

    public function removeTempReplyAttachment(int $index): void
    {
        if (isset($this->replyAttachments[$index])) {
            unset($this->replyAttachments[$index]);
            $this->replyAttachments = array_values($this->replyAttachments);
        }
    }

    public function categoryLabel(string $slug): string
    {
        return match ($slug) {
            'hardware' => 'Hardware & Perangkat (PC / Laptop / Printer)',
            'software' => 'Software & Instalasi (OS / Aplikasi)',
            'jaringan' => 'Jaringan & Internet (Wi-Fi / LAN)',
            'akses' => 'Akun, Email & Hak Akses',
            'sistem', 'teknis' => 'Sistem Internal / Bug Aplikasi',
            'operasional' => 'Pekerjaan R&D / QC',
            'anggaran' => 'Anggaran & Pembelian',
            default => 'Lainnya',
        };
    }

    public function priorityLabel(string $priority): string
    {
        return match ($priority) {
            'mendesak' => 'Mendesak',
            'rendah' => 'Rendah',
            default => 'Normal',
        };
    }

    public function statusLabel(string $status): string
    {
        return match ($status) {
            'in_progress' => 'Diproses',
            'resolved' => 'Selesai',
            'closed' => 'Ditutup',
            default => 'Menunggu',
        };
    }

    protected function resolveReplyColumns(): array
    {
        $columns = Schema::getColumnListing('support_ticket_replies');

        $fkColumn = in_array('support_ticket_id', $columns, true)
            ? 'support_ticket_id'
            : (collect($columns)->first(fn ($c) => str_ends_with($c, '_id') && $c !== 'user_id') ?? 'ticket_id');

        $msgColumn = collect(['message', 'content', 'reply', 'note', 'notes', 'comment', 'body', 'text', 'description'])
            ->first(fn ($c) => in_array($c, $columns, true))
            ?? collect($columns)->first(fn ($c) => ! in_array($c, ['id', 'user_id', 'is_admin', 'attachments', 'created_at', 'updated_at', $fkColumn], true))
            ?? 'message';

        return [$fkColumn, $msgColumn];
    }

    public function submitTicket(): void
    {
        $validated = $this->validate([
            'category' => ['required', 'in:hardware,software,jaringan,akses,sistem,operasional,anggaran,lainnya'],
            'priority' => ['required', 'in:rendah,normal,mendesak'],
            'subject' => ['required', 'string', 'min:5', 'max:150'],
            'message' => ['required', 'string', 'min:10', 'max:2000'],
            'attachments' => ['nullable', 'array', 'max:3'],
            'attachments.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:3072'],
        ], [
            'subject.required' => 'Judul kendala wajib diisi.',
            'subject.min' => 'Judul minimal 5 karakter.',
            'message.required' => 'Deskripsi kendala wajib diisi.',
            'message.min' => 'Jelaskan kendala minimal 10 karakter.',
            'attachments.max' => 'Maksimal 3 gambar lampiran.',
            'attachments.*.image' => 'Lampiran harus berupa file gambar.',
            'attachments.*.max' => 'Ukuran maksimal tiap gambar 3 MB.',
        ]);

        if (! Schema::hasTable('support_tickets')) {
            session()->flash('error', 'Tabel support_tickets belum tersedia. Jalankan php artisan migrate.');
            return;
        }

        $storedPaths = [];
        foreach ($this->attachments as $file) {
            $storedPaths[] = $file->store('support-attachments', 'public');
        }

        $ticketCode = DB::transaction(function () use ($validated, $storedPaths) {
            $prefix = 'SUP-' . date('Y') . '-';
            $lastCode = DB::table('support_tickets')
                ->where('ticket_code', 'like', "{$prefix}%")
                ->orderByDesc('ticket_code')
                ->value('ticket_code');

            $nextNum = $lastCode ? ((int) substr($lastCode, strlen($prefix))) + 1 : 1;

            do {
                $generatedCode = sprintf('%s%04d', $prefix, $nextNum++);
            } while (DB::table('support_tickets')->where('ticket_code', $generatedCode)->exists());

            $payload = [
                'ticket_code' => $generatedCode,
                'user_id' => Auth::id(),
                'category' => $validated['category'],
                'priority' => $validated['priority'],
                'subject' => trim($validated['subject']),
                'message' => trim($validated['message']),
                'status' => 'open',
                'created_at' => now(),
                'updated_at' => now(),
            ];

            if (Schema::hasColumn('support_tickets', 'attachments') && ! empty($storedPaths)) {
                $payload['attachments'] = json_encode($storedPaths);
            }

            DB::table('support_tickets')->insert($payload);

            return $generatedCode;
        });

        $this->reset(['subject', 'message', 'attachments']);
        $this->category = 'hardware';
        $this->priority = 'normal';

        $this->dispatch('support-tickets-updated');
        session()->flash('success', "Tiket {$ticketCode} berhasil dikirim ke tim IT & Support.");
    }

    public function openDetail(int $id): void
    {
        $this->resetValidation(['replyMessage', 'replyAttachments']);
        $this->reset(['replyMessage', 'replyAttachments']);
        $this->selectedTicketId = $id;
        $this->showDetailModal = true;
    }

    public function sendReply(): void
    {
        if (! $this->selectedTicketId) {
            return;
        }

        $this->validate([
            'replyMessage' => ['required', 'string', 'min:2', 'max:2000'],
            'replyAttachments' => ['nullable', 'array', 'max:3'],
            'replyAttachments.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:3072'],
        ], [
            'replyMessage.required' => 'Pesan balasan tidak boleh kosong.',
            'replyMessage.min' => 'Pesan balasan minimal 2 karakter.',
            'replyAttachments.max' => 'Maksimal 3 gambar lampiran.',
            'replyAttachments.*.max' => 'Ukuran maksimal tiap gambar 3 MB.',
        ]);

        if (! Schema::hasTable('support_ticket_replies')) {
            $this->addError('replyMessage', 'Tabel support_ticket_replies belum tersedia.');
            return;
        }

        $storedPaths = [];
        foreach ($this->replyAttachments as $file) {
            $storedPaths[] = $file->store('support-attachments', 'public');
        }

        [$fkColumn, $msgColumn] = $this->resolveReplyColumns();

        $payload = [
            $fkColumn => $this->selectedTicketId,
            'user_id' => Auth::id(),
            $msgColumn => trim($this->replyMessage),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        if (Schema::hasColumn('support_ticket_replies', 'is_admin')) {
            $payload['is_admin'] = $this->isAdmin;
        }

        if (Schema::hasColumn('support_ticket_replies', 'attachments') && ! empty($storedPaths)) {
            $payload['attachments'] = json_encode($storedPaths);
        }

        DB::table('support_ticket_replies')->insert($payload);

        DB::table('support_tickets')
            ->where('id', $this->selectedTicketId)
            ->update(['updated_at' => now()]);

        $this->reset(['replyMessage', 'replyAttachments']);
        session()->flash('reply_success', 'Balasan berhasil dikirim.');
    }

    public function updateTicketStatus(string $newStatus): void
    {
        if (! $this->isAdmin) {
            abort(403, 'Hanya Administrator yang dapat mengubah status tiket.');
        }

        if (! $this->selectedTicketId || ! in_array($newStatus, ['open', 'in_progress', 'resolved', 'closed'], true)) {
            return;
        }

        DB::table('support_tickets')
            ->where('id', $this->selectedTicketId)
            ->update([
                'status' => $newStatus,
                'updated_at' => now(),
            ]);

        $this->dispatch('support-tickets-updated');
        session()->flash('reply_success', 'Status tiket diperbarui.');
    }

    public function confirmDeleteTicket(int $id): void
    {
        $ticket = DB::table('support_tickets')->where('id', $id)->first();
        if (! $this->canDeleteTicket($ticket)) {
            abort(403, 'Anda tidak memiliki izin menghapus tiket ini.');
        }

        $this->deletingTicketId = (int) $ticket->id;
        $this->deletingTicketCode = (string) $ticket->ticket_code;
        $this->showDetailModal = false;
        $this->showDeleteModal = true;
    }

    public function executeDeleteTicket(): void
    {
        if (! $this->deletingTicketId) {
            return;
        }

        $ticket = DB::table('support_tickets')->where('id', $this->deletingTicketId)->first();
        if (! $this->canDeleteTicket($ticket)) {
            abort(403);
        }

        if (! empty($ticket->attachments)) {
            foreach (json_decode($ticket->attachments, true) ?? [] as $path) {
                Storage::disk('public')->delete($path);
            }
        }

        $code = $ticket->ticket_code;
        DB::table('support_tickets')->where('id', $ticket->id)->delete();

        $this->reset(['showDeleteModal', 'deletingTicketId', 'deletingTicketCode', 'selectedTicketId']);
        $this->dispatch('support-tickets-updated');
        session()->flash('success', "Tiket {$code} berhasil dihapus.");
    }

    public function with(): array
    {
        $hasTicketsTable = Schema::hasTable('support_tickets');
        $hasRepliesTable = Schema::hasTable('support_ticket_replies');

        $tickets = $hasTicketsTable
            ? DB::table('support_tickets')
                ->leftJoin('users', 'support_tickets.user_id', '=', 'users.id')
                ->select('support_tickets.*', 'users.name as requester_name')
                ->when($this->activeStatus !== 'all', fn ($q) => $q->where('support_tickets.status', $this->activeStatus))
                ->when($this->search, function ($q) {
                    $q->where(function ($sub) {
                        $sub->where('support_tickets.ticket_code', 'like', "%{$this->search}%")
                            ->orWhere('support_tickets.subject', 'like', "%{$this->search}%")
                            ->orWhere('support_tickets.message', 'like', "%{$this->search}%")
                            ->orWhere('users.name', 'like', "%{$this->search}%");
                    });
                })
                ->orderByDesc('support_tickets.created_at')
                ->paginate(8)
            : collect();

        $stats = [
            'total' => $hasTicketsTable ? DB::table('support_tickets')->count() : 0,
            'open' => $hasTicketsTable ? DB::table('support_tickets')->where('status', 'open')->count() : 0,
            'in_progress' => $hasTicketsTable ? DB::table('support_tickets')->where('status', 'in_progress')->count() : 0,
            'resolved' => $hasTicketsTable ? DB::table('support_tickets')->where('status', 'resolved')->count() : 0,
        ];

        $detail = ($hasTicketsTable && $this->selectedTicketId)
            ? DB::table('support_tickets')
                ->leftJoin('users', 'support_tickets.user_id', '=', 'users.id')
                ->select('support_tickets.*', 'users.name as requester_name')
                ->where('support_tickets.id', $this->selectedTicketId)
                ->first()
            : null;

        $replies = collect();
        if ($detail && $hasRepliesTable) {
            [$fkColumn, $msgColumn] = $this->resolveReplyColumns();
            $hasReplyAttachments = Schema::hasColumn('support_ticket_replies', 'attachments');

            $selects = [
                'support_ticket_replies.id',
                "support_ticket_replies.{$msgColumn} as reply_text",
                'support_ticket_replies.created_at',
                'users.name as sender_name',
            ];
            if ($hasReplyAttachments) {
                $selects[] = 'support_ticket_replies.attachments';
            }

            $replies = DB::table('support_ticket_replies')
                ->leftJoin('users', 'support_ticket_replies.user_id', '=', 'users.id')
                ->select($selects)
                ->where("support_ticket_replies.{$fkColumn}", $detail->id)
                ->orderBy('support_ticket_replies.created_at')
                ->get();
        }

        return [
            'tickets' => $tickets,
            'stats' => $stats,
            'detail' => $detail,
            'replies' => $replies,
            'hasTicketsTable' => $hasTicketsTable,
        ];
    }
};
?>

<div
    x-data="{ lightboxUrl: null }"
    @keydown.escape.window="if (lightboxUrl) lightboxUrl = null"
    class="p-4 sm:p-6 max-w-7xl mx-auto space-y-5"
>
    <!-- Hero Banner -->
    <div class="relative rounded-2xl bg-gradient-to-br from-[#13201B] via-[#1B2E26] to-[#233B31] text-white px-5 sm:px-6 py-5 overflow-hidden shadow-md border border-[#C89B54]/20 animate-card">
        <div class="absolute -top-16 -right-12 w-72 h-72 rounded-full bg-[#C89B54]/45 blur-3xl pointer-events-none animate-glow"></div>
        <div class="absolute inset-0 opacity-15 pointer-events-none" style="background-image: radial-gradient(#C89B54 1px, transparent 1px); background-size: 18px 18px;"></div>

        <div class="relative z-10 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
            <div>
                <span class="inline-flex items-center gap-2 px-2.5 py-0.5 rounded-full bg-white/10 border border-white/10 text-[10px] font-mono uppercase tracking-widest text-[#E5C185] font-semibold">
                    <span class="w-1.5 h-1.5 rounded-full bg-[#C89B54]"></span>
                    IT &amp; Internal Helpdesk {{ $this->isAdmin ? '• Mode Admin' : '' }}
                </span>
                <h1 class="text-lg sm:text-xl font-extrabold tracking-tight text-white mt-1">Company Support</h1>
                <p class="text-xs text-stone-300 mt-0.5">Pusat bantuan perangkat keras, jaringan, aplikasi internal, serta operasional R&amp;D.</p>
            </div>

            <div class="grid grid-cols-4 gap-2 sm:gap-3 text-center">
                <div class="px-3 py-2 rounded-xl bg-white/10 border border-white/10">
                    <span class="text-[10px] text-stone-300 block">Total</span>
                    <span class="font-mono text-sm font-extrabold text-white">{{ $stats['total'] }}</span>
                </div>
                <div class="px-3 py-2 rounded-xl bg-amber-500/20 border border-amber-400/20">
                    <span class="text-[10px] text-amber-200 block">Menunggu</span>
                    <span class="font-mono text-sm font-extrabold text-amber-300">{{ $stats['open'] }}</span>
                </div>
                <div class="px-3 py-2 rounded-xl bg-sky-500/20 border border-sky-400/20">
                    <span class="text-[10px] text-sky-200 block">Diproses</span>
                    <span class="font-mono text-sm font-extrabold text-sky-300">{{ $stats['in_progress'] }}</span>
                </div>
                <div class="px-3 py-2 rounded-xl bg-emerald-500/20 border border-emerald-400/20">
                    <span class="text-[10px] text-emerald-200 block">Selesai</span>
                    <span class="font-mono text-sm font-extrabold text-[#9EE2C4]">{{ $stats['resolved'] }}</span>
                </div>
            </div>
        </div>
    </div>

    <!-- Notifikasi -->
    @if (session('success'))
        <div x-data="{ show: true }" x-init="setTimeout(() => show = false, 3500)" x-show="show" x-transition class="rounded-xl bg-[#172620] text-white px-4 py-3 flex items-center justify-between gap-4 text-xs font-medium shadow-sm">
            <div class="flex items-center gap-2.5">
                <span class="text-[#9EE2C4] font-bold">&#10003;</span>
                <span>{{ session('success') }}</span>
            </div>
            <button type="button" @click="show = false" class="text-[#C89B54] font-bold uppercase text-[11px] px-2 py-1 cursor-pointer">OK</button>
        </div>
    @endif

    @if (session('error'))
        <div class="rounded-xl bg-red-600 text-white px-4 py-3 text-xs font-semibold shadow-sm">{{ session('error') }}</div>
    @endif

    <!-- Grid Utama -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
        <!-- Form Buat Tiket Baru -->
        <div class="lg:col-span-5 bg-white border border-stone-200/90 rounded-2xl p-5 shadow-2xs space-y-4 animate-card delay-75">
            <div class="border-b border-stone-100 pb-3">
                <h2 class="text-sm font-extrabold text-stone-900">Buat Tiket Bantuan</h2>
                <p class="text-[11px] text-stone-500 mt-0.5">Sampaikan kendala teknis atau kebutuhan dukungan kerja.</p>
            </div>

            <form wire:submit="submitTicket" class="space-y-3.5">
                <div>
                    <label class="block text-xs font-bold text-stone-800 mb-1.5">Kategori <span class="text-red-500">*</span></label>
                    <select wire:model="category" class="w-full h-10 px-3 rounded-xl border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 transition">
                        <option value="hardware">Hardware &amp; Perangkat (PC / Laptop / Printer)</option>
                        <option value="software">Software &amp; Instalasi (OS / Aplikasi)</option>
                        <option value="jaringan">Jaringan &amp; Internet (Wi-Fi / LAN)</option>
                        <option value="akses">Akun, Email &amp; Hak Akses</option>
                        <option value="sistem">Sistem Internal / Bug Aplikasi</option>
                        <option value="operasional">Pekerjaan R&amp;D / QC</option>
                        <option value="anggaran">Anggaran &amp; Pembelian</option>
                        <option value="lainnya">Lainnya</option>
                    </select>
                    @error('category') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-xs font-bold text-stone-800 mb-1.5">Prioritas <span class="text-red-500">*</span></label>
                    <div class="grid grid-cols-3 gap-2">
                        @foreach (['rendah' => 'Rendah', 'normal' => 'Normal', 'mendesak' => 'Mendesak'] as $val => $label)
                            <button type="button" wire:click="$set('priority', '{{ $val }}')" class="h-9 rounded-xl border text-xs font-bold transition cursor-pointer {{ $priority === $val ? 'bg-[#172620] text-white border-[#172620]' : 'bg-white text-stone-600 border-stone-200 hover:border-stone-300' }}">
                                {{ $label }}
                            </button>
                        @endforeach
                    </div>
                    @error('priority') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-xs font-bold text-stone-800 mb-1.5">Judul Kendala <span class="text-red-500">*</span></label>
                    <input wire:model="subject" type="text" placeholder="Contoh: Printer ruang R&D tidak terdeteksi" class="w-full h-10 px-3.5 rounded-xl border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 transition">
                    @error('subject') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-xs font-bold text-stone-800 mb-1.5">Detail Kendala <span class="text-red-500">*</span></label>
                    <textarea wire:model="message" rows="3" placeholder="Jelaskan kronologi, lokasi perangkat, atau pesan error..." class="w-full p-3 rounded-xl border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 resize-none transition"></textarea>
                    @error('message') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                </div>

                <!-- Upload Screenshot (Maks 3 gambar) -->
                <div>
                    <div class="flex items-center justify-between mb-1.5">
                        <label class="text-xs font-bold text-stone-800">Screenshot / Foto Bukti <span class="text-stone-400 font-normal">(opsional, maks 3)</span></label>
                        <span wire:loading wire:target="attachments" class="text-[11px] font-semibold text-[#9A6F26]">Mengunggah...</span>
                    </div>

                    <label class="flex items-center justify-center gap-2 h-10 px-3 rounded-xl border border-dashed border-stone-300 bg-stone-50/70 hover:bg-stone-100/80 text-xs font-semibold text-stone-600 cursor-pointer transition">
                        <svg class="w-4 h-4 text-stone-500" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z" /></svg>
                        <span>Pilih gambar (JPG / PNG / WebP)</span>
                        <input type="file" wire:model="attachments" multiple accept="image/png,image/jpeg,image/webp" class="hidden">
                    </label>
                    @error('attachments') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                    @error('attachments.*') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror

                    @if (! empty($attachments))
                        <div class="grid grid-cols-3 gap-2 mt-2">
                            @foreach ($attachments as $idx => $img)
                                <div wire:key="temp-att-{{ $idx }}" class="relative group rounded-xl overflow-hidden border border-stone-200 aspect-video bg-stone-100">
                                    <img src="{{ $img->temporaryUrl() }}" alt="Preview" class="w-full h-full object-cover">
                                    <button type="button" wire:click="removeTempAttachment({{ $idx }})" class="absolute top-1 right-1 w-5 h-5 rounded-full bg-stone-900/80 text-white text-[10px] flex items-center justify-center hover:bg-red-600 cursor-pointer">&times;</button>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>

                <button type="submit" wire:loading.attr="disabled" wire:target="submitTicket,attachments" class="w-full h-10 rounded-xl bg-[#172620] hover:bg-[#21362D] active:scale-[0.99] text-white text-xs font-bold transition cursor-pointer disabled:opacity-60">
                    <span wire:loading.remove wire:target="submitTicket">Kirim Tiket Bantuan</span>
                    <span wire:loading wire:target="submitTicket">Mengirim...</span>
                </button>
            </form>
        </div>

        <!-- Daftar Tiket -->
        <div class="lg:col-span-7 space-y-3.5 animate-card delay-150">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
                <div class="inline-flex p-0.5 rounded-xl bg-stone-200/70 border border-stone-200 self-start overflow-x-auto max-w-full">
                    @foreach (['all' => 'Semua', 'open' => 'Menunggu', 'in_progress' => 'Diproses', 'resolved' => 'Selesai'] as $tabKey => $tabText)
                        <button type="button" wire:click="setStatus('{{ $tabKey }}')" class="px-3 py-1.5 rounded-lg text-xs font-bold transition cursor-pointer whitespace-nowrap {{ $activeStatus === $tabKey ? 'bg-white text-[#172620] shadow-2xs' : 'text-stone-600 hover:text-stone-900' }}">
                            {{ $tabText }}
                        </button>
                    @endforeach
                </div>

                <div class="relative w-full sm:w-64">
                    <svg class="w-3.5 h-3.5 text-stone-400 absolute left-3 top-1/2 -translate-y-1/2" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" /></svg>
                    <input wire:model.live.debounce.300ms="search" type="text" placeholder="Cari kode atau judul tiket..." class="w-full h-9 pl-9 pr-3 rounded-xl border border-stone-200 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 focus:border-[#172620] outline-none">
                </div>
            </div>

            <div class="space-y-3">
                @forelse ($tickets as $ticket)
                    @php
                        $ticketFiles = ! empty($ticket->attachments) ? (json_decode($ticket->attachments, true) ?? []) : [];
                        $statusBadge = match ($ticket->status) {
                            'in_progress' => 'bg-sky-50 text-sky-800 border-sky-200',
                            'resolved' => 'bg-emerald-50 text-emerald-800 border-emerald-200',
                            'closed' => 'bg-stone-100 text-stone-600 border-stone-200',
                            default => 'bg-amber-50 text-amber-800 border-amber-200',
                        };
                    @endphp
                    <div wire:key="ticket-{{ $ticket->id }}" class="bg-white border border-stone-200/90 rounded-2xl p-4 hover:border-stone-300 shadow-2xs space-y-2.5 card-hover">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="flex items-center gap-2">
                                <span class="font-mono text-[11px] font-bold text-[#9A6F26]">{{ $ticket->ticket_code }}</span>
                                <span class="px-2 py-0.5 rounded-md text-[10px] font-bold bg-stone-100 text-stone-700">{{ $this->categoryLabel($ticket->category) }}</span>
                                @if (count($ticketFiles) > 0)
                                    <span class="px-2 py-0.5 rounded-md text-[10px] font-bold bg-stone-100 text-stone-600">{{ count($ticketFiles) }} foto</span>
                                @endif
                            </div>

                            <div class="flex items-center gap-1.5">
                                @if ($ticket->priority === 'mendesak')
                                    <span class="px-2 py-0.5 rounded-md text-[10px] font-bold bg-red-50 text-red-700 border border-red-200">Mendesak</span>
                                @elseif ($ticket->priority === 'rendah')
                                    <span class="px-2 py-0.5 rounded-md text-[10px] font-bold bg-stone-100 text-stone-600">Rendah</span>
                                @else
                                    <span class="px-2 py-0.5 rounded-md text-[10px] font-bold bg-amber-50 text-amber-800 border border-amber-200">Normal</span>
                                @endif

                                <span class="px-2 py-0.5 rounded-md text-[10px] font-bold border {{ $statusBadge }}">
                                    {{ $this->statusLabel($ticket->status) }}
                                </span>
                            </div>
                        </div>

                        <div>
                            <h3 class="text-sm font-extrabold text-stone-900">{{ $ticket->subject }}</h3>
                            <p class="text-xs text-stone-600 line-clamp-2 mt-1">{{ $ticket->message }}</p>
                        </div>

                        <div class="pt-2.5 border-t border-stone-100 flex items-center justify-between text-[11px] text-stone-400">
                            <span>
                                Oleh <strong class="text-stone-700">{{ $ticket->requester_name ?? 'User' }}</strong>
                                &middot;
                                <span class="font-mono">{{ \Carbon\Carbon::parse($ticket->created_at)->timezone('Asia/Jakarta')->format('d M Y, H:i') }} WIB</span>
                            </span>
                            <button type="button" wire:click="openDetail({{ $ticket->id }})" class="text-xs font-bold text-[#172620] hover:underline cursor-pointer">
                                Detail &amp; Diskusi &rarr;
                            </button>
                        </div>
                    </div>
                @empty
                    <div class="bg-white border border-dashed border-stone-300 rounded-2xl p-10 text-center text-xs text-stone-500">Belum ada tiket bantuan.</div>
                @endforelse
            </div>

            @if ($hasTicketsTable && method_exists($tickets, 'hasPages') && $tickets->hasPages())
                <div class="pt-2">{{ $tickets->links() }}</div>
            @endif
        </div>
    </div>

    <!-- MODAL DETAIL TIKET -->
    @if ($showDetailModal && $detail)
        @php
            $detailImages = ! empty($detail->attachments) ? (json_decode($detail->attachments, true) ?? []) : [];
        @endphp
        @teleport('body')
        <div
            x-data="{
                closing: false,
                closeModal() {
                    if (this.closing) return;
                    this.closing = true;
                    setTimeout(() => { $wire.set('showDetailModal', false); }, 200);
                }
            }"
            @keydown.escape.window="if (!lightboxUrl) closeModal()"
            @click.self="closeModal()"
            style="z-index: 9998;"
            class="fixed inset-0 flex items-center justify-center bg-stone-950/60 p-3 sm:p-4 overflow-y-auto transition-opacity duration-200"
            :class="closing ? 'opacity-0' : 'opacity-100'"
        >
            <div
                style="max-height: 90vh;"
                class="bg-white border border-stone-200 rounded-3xl w-full max-w-xl shadow-2xl overflow-hidden flex flex-col my-auto transition-all duration-200"
                :class="closing ? 'opacity-0 scale-95' : 'opacity-100 scale-100'"
            >
                <div class="px-5 sm:px-6 py-4 border-b border-stone-100 flex items-start justify-between gap-3 bg-stone-50/70 shrink-0">
                    <div class="space-y-1 min-w-0">
                        <span class="font-mono text-[11px] font-bold text-[#9A6F26]">{{ $detail->ticket_code }}</span>
                        <h3 class="text-base font-extrabold text-stone-900">{{ $detail->subject }}</h3>
                        <div class="flex flex-wrap items-center gap-1.5 pt-0.5 text-[11px] text-stone-600">
                            <span class="px-2.5 py-1 rounded-lg bg-stone-100 font-semibold">Kategori: {{ $this->categoryLabel($detail->category) }}</span>
                            <span class="px-2.5 py-1 rounded-lg bg-stone-100 font-semibold">Prioritas: {{ $this->priorityLabel($detail->priority) }}</span>
                        </div>
                    </div>

                    <button type="button" @click="closeModal()" class="group w-8 h-8 rounded-xl border border-stone-200 bg-white text-stone-500 hover:text-stone-900 flex items-center justify-center cursor-pointer shrink-0">
                        <svg class="w-4 h-4 transition-transform duration-300 group-hover:rotate-90" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" /></svg>
                    </button>
                </div>

                <div class="p-5 sm:p-6 space-y-4 overflow-y-auto">
                    @if (session('reply_success'))
                        <div class="rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 px-3.5 py-2 text-xs font-semibold">&#10003; {{ session('reply_success') }}</div>
                    @endif

                    <!-- Ubah Status: Khusus Administrator -->
                    @if ($this->isAdmin)
                        <div class="flex flex-wrap items-center justify-between gap-2 p-3 rounded-xl bg-stone-50 border border-stone-200">
                            <span class="text-xs font-bold text-stone-700">Status Tiket (Admin):</span>
                            <div class="flex flex-wrap gap-1.5">
                                @foreach (['open' => 'Menunggu', 'in_progress' => 'Diproses', 'resolved' => 'Selesai', 'closed' => 'Ditutup'] as $stVal => $stLbl)
                                    <button type="button" wire:click="updateTicketStatus('{{ $stVal }}')" class="px-2.5 py-1 rounded-lg text-[11px] font-bold transition cursor-pointer {{ $detail->status === $stVal ? 'bg-[#172620] text-white' : 'bg-white border border-stone-200 text-stone-600 hover:bg-stone-100' }}">
                                        {{ $stLbl }}
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @else
                        <div class="flex items-center justify-between p-3 rounded-xl bg-stone-50 border border-stone-200 text-xs">
                            <span class="font-bold text-stone-700">Status Saat Ini:</span>
                            <span class="px-2.5 py-1 rounded-lg font-bold bg-[#172620] text-white">{{ $this->statusLabel($detail->status) }}</span>
                        </div>
                    @endif

                    <!-- Pesan Utama + Lampiran Gambar -->
                    <div class="p-3.5 rounded-xl bg-stone-50 border border-stone-200/80 space-y-2.5">
                        <div class="flex items-center justify-between text-[11px] text-stone-500">
                            <strong class="text-stone-800">{{ $detail->requester_name ?? 'User' }}</strong>
                            <span class="font-mono">{{ \Carbon\Carbon::parse($detail->created_at)->timezone('Asia/Jakarta')->format('d M Y, H:i') }} WIB</span>
                        </div>
                        <p class="text-xs text-stone-800 whitespace-pre-line leading-relaxed">{{ $detail->message }}</p>

                        @if (! empty($detailImages))
                            <div class="grid grid-cols-3 gap-2 pt-1">
                                @foreach ($detailImages as $path)
                                    <button type="button" @click="lightboxUrl = '{{ asset('storage/' . $path) }}'" class="group relative rounded-xl overflow-hidden border border-stone-200 aspect-video bg-white cursor-zoom-in">
                                        <img src="{{ asset('storage/' . $path) }}" alt="Lampiran" class="w-full h-full object-cover group-hover:scale-105 transition duration-200">
                                    </button>
                                @endforeach
                            </div>
                        @endif
                    </div>

                    <!-- Riwayat Diskusi -->
                    <div class="space-y-2">
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-bold text-stone-700">Tindak Lanjut &amp; Balasan</span>
                            <span class="font-mono text-[11px] text-stone-400">{{ $replies->count() }} balasan</span>
                        </div>

                        @forelse ($replies as $rep)
                            @php
                                $repImages = ! empty($rep->attachments) ? (json_decode($rep->attachments, true) ?? []) : [];
                            @endphp
                            <div wire:key="reply-{{ $rep->id }}" class="p-3 rounded-xl bg-emerald-50/40 border border-emerald-200/70 space-y-2">
                                <div class="flex items-center justify-between text-[11px] text-stone-500">
                                    <strong class="text-[#172620]">{{ $rep->sender_name ?? 'Tim Support' }}</strong>
                                    <span class="font-mono">{{ \Carbon\Carbon::parse($rep->created_at)->timezone('Asia/Jakarta')->format('d M Y, H:i') }} WIB</span>
                                </div>
                                <p class="text-xs text-stone-800 whitespace-pre-line leading-relaxed">{{ $rep->reply_text }}</p>

                                @if (! empty($repImages))
                                    <div class="grid grid-cols-3 gap-2 pt-1">
                                        @foreach ($repImages as $rPath)
                                            <button type="button" @click="lightboxUrl = '{{ asset('storage/' . $rPath) }}'" class="group relative rounded-xl overflow-hidden border border-emerald-200 aspect-video bg-white cursor-zoom-in">
                                                <img src="{{ asset('storage/' . $rPath) }}" alt="Lampiran balasan" class="w-full h-full object-cover group-hover:scale-105 transition duration-200">
                                            </button>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        @empty
                            <p class="text-[11px] text-stone-400 italic px-1">Belum ada balasan atau catatan penanganan.</p>
                        @endforelse
                    </div>

                    <!-- Form Balas + Upload Screenshot -->
                    <form wire:submit="sendReply" class="space-y-2 pt-1">
                        <textarea wire:model="replyMessage" rows="2" placeholder="Tulis balasan atau update penanganan..." class="w-full p-3 rounded-xl border border-stone-300 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] resize-none"></textarea>
                        @error('replyMessage') <p class="text-[11px] text-red-600 font-medium">{{ $message }}</p> @enderror

                        @if (! empty($replyAttachments))
                            <div class="grid grid-cols-3 gap-2">
                                @foreach ($replyAttachments as $rIdx => $rImg)
                                    <div wire:key="temp-rep-att-{{ $rIdx }}" class="relative rounded-xl overflow-hidden border border-stone-200 aspect-video bg-stone-100">
                                        <img src="{{ $rImg->temporaryUrl() }}" alt="Preview" class="w-full h-full object-cover">
                                        <button type="button" wire:click="removeTempReplyAttachment({{ $rIdx }})" class="absolute top-1 right-1 w-5 h-5 rounded-full bg-stone-900/80 text-white text-[10px] flex items-center justify-center hover:bg-red-600 cursor-pointer">&times;</button>
                                    </div>
                                @endforeach
                            </div>
                        @endif

                        <div class="flex items-center justify-between gap-2">
                            <label class="inline-flex items-center gap-1.5 h-9 px-3 rounded-xl border border-stone-300 bg-stone-50 hover:bg-stone-100 text-[11px] font-bold text-stone-700 cursor-pointer transition">
                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Z" /></svg>
                                <span>Lampirkan Foto</span>
                                <input type="file" wire:model="replyAttachments" multiple accept="image/png,image/jpeg,image/webp" class="hidden">
                            </label>

                            <button type="submit" wire:loading.attr="disabled" wire:target="sendReply,replyAttachments" class="h-9 px-4 rounded-xl bg-[#172620] hover:bg-[#21362D] text-white text-xs font-bold cursor-pointer disabled:opacity-60">
                                <span wire:loading.remove wire:target="sendReply">Kirim Balasan</span>
                                <span wire:loading wire:target="sendReply">Mengirim...</span>
                            </button>
                        </div>
                        @error('replyAttachments.*') <p class="text-[11px] text-red-600 font-medium">{{ $message }}</p> @enderror
                    </form>
                </div>

                <div class="px-5 sm:px-6 py-3.5 bg-stone-50 border-t border-stone-200/80 flex items-center justify-between shrink-0">
                    @if ($this->canDeleteTicket($detail))
                        <button type="button" wire:click="confirmDeleteTicket({{ $detail->id }})" class="text-xs font-bold text-red-600 hover:text-red-700 hover:underline cursor-pointer">
                            Hapus Tiket
                        </button>
                    @else
                        <span></span>
                    @endif
                    <button type="button" @click="closeModal()" class="h-9 px-4 rounded-xl border border-stone-300 bg-white hover:bg-stone-100 text-xs font-semibold text-stone-700 cursor-pointer">Tutup</button>
                </div>
            </div>
        </div>
        @endteleport
    @endif

    <!-- MODAL KONFIRMASI HAPUS TIKET -->
    @if ($showDeleteModal)
        @teleport('body')
        <div style="z-index: 9999;" class="fixed inset-0 flex items-center justify-center bg-stone-950/60 p-4">
            <div class="bg-white border border-stone-200 rounded-3xl w-full max-w-sm shadow-2xl overflow-hidden">
                <div class="p-6 text-center space-y-2">
                    <h3 class="text-base font-extrabold text-stone-900">Hapus Tiket Ini?</h3>
                    <p class="text-xs text-stone-500">Tiket <span class="font-mono font-bold text-stone-800">{{ $deletingTicketCode }}</span> beserta lampirannya akan dihapus permanen.</p>
                </div>
                <div class="px-6 py-3.5 bg-stone-50 border-t border-stone-200 flex justify-end gap-2">
                    <button type="button" wire:click="$set('showDeleteModal', false)" class="h-9 px-4 rounded-xl border border-stone-300 bg-white text-xs font-semibold text-stone-700 cursor-pointer">Batal</button>
                    <button type="button" wire:click="executeDeleteTicket" class="h-9 px-4 rounded-xl bg-red-600 hover:bg-red-700 text-white text-xs font-semibold cursor-pointer">Ya, Hapus</button>
                </div>
            </div>
        </div>
        @endteleport
    @endif

    <!-- LIGHTBOX PREVIEW GAMBAR -->
    @teleport('body')
    <div
        x-show="lightboxUrl"
        x-transition.opacity
        @click="lightboxUrl = null"
        style="z-index: 10000; display: none;"
        class="fixed inset-0 bg-black/85 flex items-center justify-center p-4 cursor-zoom-out"
    >
        <button type="button" @click="lightboxUrl = null" class="fixed top-4 right-4 w-10 h-10 rounded-full bg-white/15 hover:bg-white/25 text-white text-xl flex items-center justify-center cursor-pointer">&times;</button>
        <img :src="lightboxUrl" alt="Preview penuh" @click.stop class="max-w-full max-h-[90vh] rounded-2xl shadow-2xl object-contain cursor-default">
    </div>
    @endteleport
</div>