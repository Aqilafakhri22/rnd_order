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

    // Form Tiket Baru / Edit Tiket
    public ?int $editingTicketId = null;
    public string $category = 'hardware';
    public string $priority = 'normal';
    public string $subject = '';
    public string $message = '';
    public array $attachments = [];
    public array $existingAttachments = [];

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

    public function canViewTicket(?object $ticket): bool
    {
        if (! $ticket) {
            return false;
        }

        return $this->isAdmin || (int) $ticket->user_id === (int) Auth::id();
    }

    public function canEditTicket(?object $ticket): bool
    {
        if (! $ticket) {
            return false;
        }

        if ($this->isAdmin) {
            return true;
        }

        return (int) $ticket->user_id === (int) Auth::id() && $ticket->status === 'open';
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

    protected function visibleTicketsQuery()
    {
        return DB::table('support_tickets')
            ->when(! $this->isAdmin, fn ($q) => $q->where('support_tickets.user_id', Auth::id()));
    }

    protected function currentOpenBadgeCount(): int
    {
        if (! Schema::hasTable('support_tickets')) {
            return 0;
        }

        return $this->visibleTicketsQuery()
            ->where('status', 'open')
            ->count();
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

    public function startCreateTicket(): void
    {
        $this->resetValidation();
        $this->reset(['editingTicketId', 'subject', 'message', 'attachments', 'existingAttachments']);
        $this->category = 'hardware';
        $this->priority = 'normal';
        $this->dispatch('open-support-form');
    }

    public function openEditTicket(int $id): void
    {
        $ticket = DB::table('support_tickets')->where('id', $id)->first();
        if (! $this->canEditTicket($ticket)) {
            abort(403, 'Tiket ini tidak dapat diedit.');
        }

        $this->resetValidation();
        $this->reset(['attachments']);

        $this->editingTicketId = (int) $ticket->id;
        $this->category = (string) ($ticket->category ?: 'hardware');
        $this->priority = (string) ($ticket->priority ?: 'normal');
        $this->subject = (string) $ticket->subject;
        $this->message = (string) $ticket->message;
        $this->existingAttachments = ! empty($ticket->attachments)
            ? (json_decode($ticket->attachments, true) ?? [])
            : [];

        $this->showDetailModal = false;
        $this->dispatch('open-support-form');
    }

    public function removeExistingAttachment(int $index): void
    {
        if (isset($this->existingAttachments[$index])) {
            unset($this->existingAttachments[$index]);
            $this->existingAttachments = array_values($this->existingAttachments);
        }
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
            'closed' => 'Dibatalkan',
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
        $maxNewFiles = max(0, 3 - count($this->existingAttachments));

        $validated = $this->validate([
            'category' => ['required', 'in:hardware,software,jaringan,akses,sistem,operasional,anggaran,lainnya'],
            'priority' => ['required', 'in:rendah,normal,mendesak'],
            'subject' => ['required', 'string', 'min:5', 'max:150'],
            'message' => ['required', 'string', 'min:10', 'max:2000'],
            'attachments' => ['nullable', 'array', "max:{$maxNewFiles}"],
            'attachments.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:3072'],
        ], [
            'subject.required' => 'Judul kendala wajib diisi.',
            'subject.min' => 'Judul minimal 5 karakter.',
            'message.required' => 'Deskripsi kendala wajib diisi.',
            'message.min' => 'Jelaskan kendala minimal 10 karakter.',
            'attachments.max' => 'Total lampiran maksimal 3 gambar.',
            'attachments.*.image' => 'Lampiran harus berupa file gambar.',
            'attachments.*.max' => 'Ukuran maksimal tiap gambar 3 MB.',
        ]);

        if (! Schema::hasTable('support_tickets')) {
            session()->flash('error', 'Tabel support_tickets belum tersedia. Jalankan php artisan migrate.');
            return;
        }

        // MODE EDIT TIKET
        if ($this->editingTicketId) {
            $ticket = DB::table('support_tickets')->where('id', $this->editingTicketId)->first();
            if (! $this->canEditTicket($ticket)) {
                abort(403, 'Anda tidak memiliki akses untuk mengedit tiket ini.');
            }

            $oldFiles = ! empty($ticket->attachments) ? (json_decode($ticket->attachments, true) ?? []) : [];
            $removedFiles = array_diff($oldFiles, $this->existingAttachments);
            foreach ($removedFiles as $path) {
                Storage::disk('public')->delete($path);
            }

            $mergedFiles = $this->existingAttachments;
            foreach ($this->attachments as $file) {
                $mergedFiles[] = $file->store('support-attachments', 'public');
            }

            $updatePayload = [
                'category' => $validated['category'],
                'priority' => $validated['priority'],
                'subject' => trim($validated['subject']),
                'message' => trim($validated['message']),
                'updated_at' => now(),
            ];

            if (Schema::hasColumn('support_tickets', 'attachments')) {
                $updatePayload['attachments'] = ! empty($mergedFiles) ? json_encode(array_values($mergedFiles)) : null;
            }

            DB::table('support_tickets')->where('id', $ticket->id)->update($updatePayload);

            $code = $ticket->ticket_code;
            $this->reset(['editingTicketId', 'subject', 'message', 'attachments', 'existingAttachments']);
            $this->category = 'hardware';
            $this->priority = 'normal';

            $this->dispatch('support-tickets-updated', openCount: $this->currentOpenBadgeCount());
            $this->dispatch('support-form-saved');
            $this->dispatch('notify', message: "Tiket {$code} diperbarui.");
            return;
        }

        // MODE BUAT TIKET BARU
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

        $this->reset(['editingTicketId', 'subject', 'message', 'attachments', 'existingAttachments']);
        $this->category = 'hardware';
        $this->priority = 'normal';

        $this->dispatch('support-tickets-updated', openCount: $this->currentOpenBadgeCount());
        $this->dispatch('support-form-saved');
        $this->dispatch('notify', message: "Tiket {$ticketCode} dikirim.");
    }

    public function openDetail(int $id): void
    {
        $ticket = DB::table('support_tickets')->where('id', $id)->first();
        if (! $this->canViewTicket($ticket)) {
            abort(403, 'Anda tidak memiliki akses untuk melihat tiket ini.');
        }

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

        $ticket = DB::table('support_tickets')->where('id', $this->selectedTicketId)->first();
        if (! $this->canViewTicket($ticket)) {
            abort(403, 'Anda tidak memiliki akses untuk membalas tiket ini.');
        }

        if (in_array($ticket->status, ['resolved', 'closed'], true) && ! $this->isAdmin) {
            $this->addError('replyMessage', 'Tiket sudah selesai atau dibatalkan dan tidak dapat dibalas.');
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
        $this->dispatch('notify', message: 'Balasan terkirim.');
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

        $label = $this->statusLabel($newStatus);
        $this->dispatch('support-tickets-updated', openCount: $this->currentOpenBadgeCount());
        $this->dispatch('notify', message: "Status diubah ke {$label}.");
    }

    public function confirmDeleteTicket(int $id): void
    {
        $ticket = DB::table('support_tickets')->where('id', $id)->first();
        if (! $this->canDeleteTicket($ticket)) {
            abort(403, 'Tiket ini tidak dapat dihapus.');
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
            abort(403, 'Tiket ini tidak dapat dihapus.');
        }

        // Hapus lampiran utama tiket
        if (! empty($ticket->attachments)) {
            foreach (json_decode($ticket->attachments, true) ?? [] as $path) {
                Storage::disk('public')->delete($path);
            }
        }

        // Hapus juga lampiran yang ada di balasan tiket
        if (Schema::hasTable('support_ticket_replies') && Schema::hasColumn('support_ticket_replies', 'attachments')) {
            [$fkColumn] = $this->resolveReplyColumns();
            $replyAttachmentsList = DB::table('support_ticket_replies')
                ->where($fkColumn, $ticket->id)
                ->whereNotNull('attachments')
                ->pluck('attachments');

            foreach ($replyAttachmentsList as $json) {
                foreach (json_decode($json, true) ?? [] as $path) {
                    Storage::disk('public')->delete($path);
                }
            }

            DB::table('support_ticket_replies')->where($fkColumn, $ticket->id)->delete();
        }

        $code = $ticket->ticket_code;
        DB::table('support_tickets')->where('id', $ticket->id)->delete();

        $this->reset(['showDeleteModal', 'deletingTicketId', 'deletingTicketCode', 'selectedTicketId']);
        $this->dispatch('support-tickets-updated', openCount: $this->currentOpenBadgeCount());
        $this->dispatch('notify', message: "Tiket {$code} dihapus.");
    }

    public function with(): array
    {
        $hasTicketsTable = Schema::hasTable('support_tickets');
        $hasRepliesTable = Schema::hasTable('support_ticket_replies');

        $tickets = $hasTicketsTable
            ? $this->visibleTicketsQuery()
                ->leftJoin('users', 'support_tickets.user_id', '=', 'users.id')
                ->select('support_tickets.*', 'users.name as requester_name')
                ->when($this->activeStatus !== 'all', fn ($q) => $q->where('support_tickets.status', $this->activeStatus))
                ->when($this->search, function ($q) {
                    $q->where(function ($sub) {
                        $sub->where('support_tickets.ticket_code', 'like', "%{$this->search}%")
                            ->orWhere('support_tickets.subject', 'like', "%{$this->search}%")
                            ->orWhere('support_tickets.message', 'like', "%{$this->search}%")
                            ->when($this->isAdmin, fn ($u) => $u->orWhere('users.name', 'like', "%{$this->search}%"));
                    });
                })
                ->orderByDesc('support_tickets.created_at')
                ->paginate(9)
            : collect();

        $stats = [
            'total' => $hasTicketsTable ? $this->visibleTicketsQuery()->count() : 0,
            'open' => $hasTicketsTable ? $this->visibleTicketsQuery()->where('status', 'open')->count() : 0,
            'in_progress' => $hasTicketsTable ? $this->visibleTicketsQuery()->where('status', 'in_progress')->count() : 0,
            'resolved' => $hasTicketsTable ? $this->visibleTicketsQuery()->where('status', 'resolved')->count() : 0,
            'closed' => $hasTicketsTable ? $this->visibleTicketsQuery()->where('status', 'closed')->count() : 0,
        ];

        $detail = ($hasTicketsTable && $this->selectedTicketId)
            ? $this->visibleTicketsQuery()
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
    x-data="{
        formOpen: false,
        lightboxUrl: null,
        closeForm() { this.formOpen = false; }
    }"
    @open-support-form.window="formOpen = true"
    @support-form-saved.window="closeForm()"
    @keydown.escape.window="if (lightboxUrl) { lightboxUrl = null; } else if (formOpen) { closeForm(); }"
    class="p-4 sm:p-6 max-w-7xl mx-auto space-y-5"
>
    <!-- Hero Banner -->
    <div class="relative rounded-2xl bg-gradient-to-br from-[#13201B] via-[#1B2E26] to-[#233B31] text-white px-5 sm:px-6 py-5 overflow-hidden shadow-md border border-[#C89B54]/20 animate-card">
        <div class="absolute -top-16 -right-12 w-72 h-72 rounded-full bg-[#C89B54]/35 blur-3xl pointer-events-none animate-glow"></div>
        <div class="absolute inset-0 opacity-15 pointer-events-none" style="background-image: radial-gradient(#C89B54 1px, transparent 1px); background-size: 18px 18px;"></div>

        <div class="relative z-10 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div>
                <span class="inline-flex items-center gap-2 px-2.5 py-0.5 rounded-full bg-white/10 border border-white/10 text-[10px] font-mono uppercase tracking-widest text-[#E5C185] font-semibold">
                    <span class="w-1.5 h-1.5 rounded-full bg-[#C89B54]"></span>
                    IT &amp; Internal Helpdesk {{ $this->isAdmin ? '• Mode Admin' : '' }}
                </span>
                <h1 class="text-lg sm:text-xl font-extrabold tracking-tight text-white mt-1">Company Support</h1>
            </div>

            <button
                type="button"
                wire:click="startCreateTicket"
                class="h-10 px-4 rounded-xl bg-[#9EE2C4] hover:bg-[#b0ebd1] text-[#11241C] text-xs font-extrabold flex items-center gap-2 transition active:scale-95 hover:-translate-y-0.5 shadow-lg shadow-black/20 cursor-pointer self-start sm:self-auto shrink-0"
            >
                <span>+ Buat Tiket Bantuan</span>
            </button>
        </div>
    </div>

    <!-- Kartu Ringkasan (5 Kolom, Bisa Diklik Untuk Filter) -->
    <div class="grid grid-cols-2 lg:grid-cols-5 gap-3.5 sm:gap-4">
        <button
            type="button"
            wire:click="setStatus('all')"
            class="animate-card card-hover text-left bg-white border rounded-2xl p-4 sm:p-5 transition-all cursor-pointer shadow-2xs {{ $activeStatus === 'all' ? 'border-[#172620] ring-2 ring-[#172620]/10' : 'border-stone-200/90 hover:border-stone-300' }}"
        >
            <span class="text-xs font-semibold text-stone-500 block">Total Tiket</span>
            <p class="text-2xl sm:text-3xl font-extrabold tracking-tight text-stone-900 mt-2">{{ $stats['total'] }}</p>
        </button>

        <button
            type="button"
            wire:click="setStatus('open')"
            class="animate-card delay-75 card-hover text-left bg-white border rounded-2xl p-4 sm:p-5 transition-all cursor-pointer shadow-2xs {{ $activeStatus === 'open' ? 'border-amber-500 ring-2 ring-amber-500/15' : 'border-stone-200/90 hover:border-stone-300' }}"
        >
            <span class="text-xs font-semibold text-stone-500 block">Menunggu</span>
            <p class="text-2xl sm:text-3xl font-extrabold tracking-tight text-amber-700 mt-2">{{ $stats['open'] }}</p>
        </button>

        <button
            type="button"
            wire:click="setStatus('in_progress')"
            class="animate-card delay-150 card-hover text-left bg-white border rounded-2xl p-4 sm:p-5 transition-all cursor-pointer shadow-2xs {{ $activeStatus === 'in_progress' ? 'border-sky-500 ring-2 ring-sky-500/15' : 'border-stone-200/90 hover:border-stone-300' }}"
        >
            <span class="text-xs font-semibold text-stone-500 block">Diproses</span>
            <p class="text-2xl sm:text-3xl font-extrabold tracking-tight text-sky-700 mt-2">{{ $stats['in_progress'] }}</p>
        </button>

        <button
            type="button"
            wire:click="setStatus('resolved')"
            class="animate-card delay-225 card-hover text-left bg-white border rounded-2xl p-4 sm:p-5 transition-all cursor-pointer shadow-2xs {{ $activeStatus === 'resolved' ? 'border-emerald-500 ring-2 ring-emerald-500/15' : 'border-stone-200/90 hover:border-stone-300' }}"
        >
            <span class="text-xs font-semibold text-stone-500 block">Selesai</span>
            <p class="text-2xl sm:text-3xl font-extrabold tracking-tight text-emerald-700 mt-2">{{ $stats['resolved'] }}</p>
        </button>

        <button
            type="button"
            wire:click="setStatus('closed')"
            class="animate-card delay-225 card-hover text-left bg-white border rounded-2xl p-4 sm:p-5 transition-all cursor-pointer shadow-2xs col-span-2 lg:col-span-1 {{ $activeStatus === 'closed' ? 'border-red-500 ring-2 ring-red-500/15' : 'border-red-200/80 hover:border-red-300' }}"
        >
            <span class="text-xs font-semibold text-red-600 block">Dibatalkan</span>
            <p class="text-2xl sm:text-3xl font-extrabold tracking-tight text-red-600 mt-2">{{ $stats['closed'] }}</p>
        </button>
    </div>

    @if (session('error'))
        <div class="rounded-xl bg-red-600 text-white px-4 py-3 text-xs font-semibold shadow-sm">{{ session('error') }}</div>
    @endif

    <!-- Filter Tab & Pencarian -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 animate-card delay-150">
        <div class="inline-flex p-0.5 rounded-xl bg-stone-200/70 border border-stone-200 self-start overflow-x-auto max-w-full">
            @foreach (['all' => 'Semua', 'open' => 'Menunggu', 'in_progress' => 'Diproses', 'resolved' => 'Selesai', 'closed' => 'Dibatalkan'] as $tabKey => $tabText)
                <button type="button" wire:click="setStatus('{{ $tabKey }}')" class="px-3 py-1.5 rounded-lg text-xs font-bold transition cursor-pointer whitespace-nowrap {{ $activeStatus === $tabKey ? 'bg-white text-[#172620] shadow-2xs' : 'text-stone-600 hover:text-stone-900' }}">
                    {{ $tabText }}
                </button>
            @endforeach
        </div>

        <div class="relative w-full sm:w-72">
            <svg class="w-3.5 h-3.5 text-stone-400 absolute left-3 top-1/2 -translate-y-1/2" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" /></svg>
            <input wire:model.live.debounce.300ms="search" type="text" placeholder="Cari kode atau judul tiket..." class="w-full h-9 pl-9 pr-3 rounded-xl border border-stone-200 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 focus:border-[#172620] outline-none">
        </div>
    </div>

    <!-- Grid Kartu Tiket (3 Kolom) -->
    <div
        id="grid-support"
        x-data="{ deletingId: null }"
        @animate-delete-ticket.window="deletingId = Number($event.detail.id)"
        @notify.window="deletingId = null"
        wire:loading.class="opacity-50 pointer-events-none transition-opacity duration-200"
        wire:target="search, activeStatus, setStatus, gotoPage, previousPage, nextPage"
        class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 animate-card delay-225"
    >
        @forelse ($tickets as $ticket)
            @php
                $ticketFiles = ! empty($ticket->attachments) ? (json_decode($ticket->attachments, true) ?? []) : [];
                $statusBadge = match ($ticket->status) {
                    'in_progress' => 'bg-sky-50 text-sky-800 border-sky-200',
                    'resolved' => 'bg-emerald-50 text-emerald-800 border-emerald-200',
                    'closed' => 'bg-red-50 text-red-700 border-red-200',
                    default => 'bg-amber-50 text-amber-800 border-amber-200',
                };
            @endphp
            <div
                wire:key="ticket-{{ $ticket->id }}"
                data-card="true"
                data-id="{{ $ticket->id }}"
                wire:click="openDetail({{ $ticket->id }})"
                :class="deletingId === {{ $ticket->id }} ? 'card-deleting' : 'card-hover'"
                class="bg-white border border-stone-200/90 hover:border-[#13201B]/30 rounded-2xl p-5 flex flex-col justify-between space-y-4 shadow-2xs hover:shadow-md transition-all duration-200 cursor-pointer"
            >
                <div class="space-y-3">
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-mono text-[11px] font-bold text-[#9A6F26]">{{ $ticket->ticket_code }}</span>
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

                    <div class="space-y-1.5">
                        <h3 class="text-sm font-extrabold text-stone-900 leading-snug">{{ $ticket->subject }}</h3>
                        <p class="text-xs text-stone-600 line-clamp-2">{{ $ticket->message }}</p>
                    </div>

                    <div class="flex flex-wrap items-center gap-1.5">
                        <span class="px-2 py-0.5 rounded-md text-[10px] font-bold bg-stone-100 text-stone-700 truncate max-w-full">
                            {{ $this->categoryLabel($ticket->category) }}
                        </span>
                        @if (count($ticketFiles) > 0)
                            <span class="px-2 py-0.5 rounded-md text-[10px] font-bold bg-stone-100 text-stone-600">
                                {{ count($ticketFiles) }} foto
                            </span>
                        @endif
                    </div>

                    <div class="px-3 py-2 rounded-xl bg-stone-50 border border-stone-200/70 flex items-center justify-between text-xs">
                        <span class="text-stone-500">Pelapor</span>
                        <strong class="text-stone-800 truncate max-w-[65%]">{{ $ticket->requester_name ?? 'User' }}</strong>
                    </div>
                </div>

                <div class="pt-3.5 border-t border-stone-100 flex items-center justify-between gap-2">
                    <span class="text-[11px] text-stone-400 font-mono">
                        {{ \Carbon\Carbon::parse($ticket->created_at)->timezone('Asia/Jakarta')->format('d M Y • H:i') }} WIB
                    </span>

                    <div class="flex items-center gap-1.5">
                        @if ($this->canEditTicket($ticket))
                            <button
                                type="button"
                                @click.stop
                                wire:click.stop="openEditTicket({{ $ticket->id }})"
                                class="relative z-10 inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-stone-100 hover:bg-stone-200 border border-stone-200/80 text-[11px] font-bold text-stone-700 transition-all active:scale-95 cursor-pointer"
                                title="Edit Tiket"
                            >
                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L10.582 16.07a4.5 4.5 0 0 1-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 0 1 1.13-1.897l8.932-8.931Z" />
                                </svg>
                                <span>Edit</span>
                            </button>
                        @endif

                        @if ($this->canDeleteTicket($ticket))
                            <button
                                type="button"
                                @click.stop
                                wire:click.stop="confirmDeleteTicket({{ $ticket->id }})"
                                class="relative z-10 inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-red-50/70 hover:bg-red-100 border border-transparent hover:border-red-200 text-[11px] font-bold text-red-600 transition-all active:scale-95 cursor-pointer"
                                title="Hapus Tiket"
                            >
                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                                </svg>
                                <span>Hapus</span>
                            </button>
                        @endif

                        <button
                            type="button"
                            @click.stop
                            wire:click.stop="openDetail({{ $ticket->id }})"
                            class="group inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-[#13201B] hover:bg-[#1E332B] text-[11px] font-bold text-white shadow-2xs transition-all active:scale-95 cursor-pointer"
                        >
                            <span>Detail</span>
                            <svg class="w-3.5 h-3.5 text-[#E5C185] group-hover:translate-x-0.5 transition-transform" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 4.5 21 12m0 0-7.5 7.5M21 12H3" />
                            </svg>
                        </button>
                    </div>
                </div>
            </div>
        @empty
            <div class="col-span-full bg-white border border-dashed border-stone-300 rounded-2xl p-10 text-center text-xs text-stone-500">
                Belum ada tiket bantuan.
            </div>
        @endforelse
    </div>

    @if ($hasTicketsTable && method_exists($tickets, 'hasPages') && $tickets->hasPages())
        <div class="pt-2">{{ $tickets->links() }}</div>
    @endif

    <!-- MODAL BUAT / EDIT TIKET BANTUAN -->
    @teleport('body')
        <div
            x-show="formOpen"
            x-transition:enter="transition ease-out duration-150"
            x-transition:enter-start="opacity-0"
            x-transition:enter-end="opacity-100"
            x-transition:leave="transition ease-in duration-120"
            x-transition:leave-start="opacity-100"
            x-transition:leave-end="opacity-0"
            @click.self="closeForm()"
            style="display: none; z-index: 9998;"
            class="fixed inset-0 flex items-center justify-center bg-stone-950/60 p-3 sm:p-4 overflow-y-auto"
        >
            <div
                x-show="formOpen"
                x-transition:enter="transition ease-out duration-200"
                x-transition:enter-start="opacity-0 scale-95 translate-y-2"
                x-transition:enter-end="opacity-100 scale-100 translate-y-0"
                x-transition:leave="transition ease-in duration-120"
                x-transition:leave-start="opacity-100 scale-100 translate-y-0"
                x-transition:leave-end="opacity-0 scale-95 translate-y-2"
                style="max-height: 90vh;"
                class="bg-white border border-stone-200/90 rounded-3xl w-full max-w-xl shadow-2xl flex flex-col my-auto overflow-hidden"
            >
                <!-- Header Modal -->
                <div class="px-5 sm:px-6 py-4 border-b border-stone-100 flex items-start justify-between gap-4 bg-gradient-to-r from-stone-50/90 via-white to-amber-50/40 shrink-0">
                    <div class="flex items-center gap-3.5">
                        <div class="w-10 h-10 rounded-2xl bg-[#172620] text-[#E5C185] flex items-center justify-center shrink-0 shadow-sm">
                            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M9.879 7.519c1.171-1.025 3.071-1.025 4.242 0 1.172 1.025 1.172 2.687 0 3.712-.203.179-.43.326-.67.442-.745.361-1.45.999-1.45 1.827v.75M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 5.25h.008v.008H12v-.008Z" />
                            </svg>
                        </div>
                        <div>
                            <h3 class="text-base font-extrabold text-stone-900 tracking-tight">
                                {{ $editingTicketId ? 'Edit Tiket Bantuan' : 'Buat Tiket Bantuan' }}
                            </h3>
                            <p class="text-xs text-stone-500 mt-0.5">
                                {{ $editingTicketId ? 'Perbarui informasi kendala atau lampiran foto tiket Anda.' : 'Sampaikan kendala teknis atau kebutuhan dukungan kerja.' }}
                            </p>
                        </div>
                    </div>

                    <button
                        type="button"
                        @click="closeForm()"
                        class="group w-8 h-8 rounded-xl border border-stone-200 bg-white text-stone-400 hover:text-stone-900 hover:border-stone-300 hover:bg-stone-50 active:scale-90 flex items-center justify-center transition-all duration-200 cursor-pointer shrink-0"
                        title="Tutup"
                    >
                        <svg class="w-4 h-4 transition-transform duration-300 group-hover:rotate-90" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" /></svg>
                    </button>
                </div>

                <!-- Body Form -->
                <form wire:submit="submitTicket" class="flex flex-col flex-1 min-h-0">
                    <div class="p-5 sm:p-6 space-y-4 overflow-y-auto">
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

                        <!-- Prioritas -->
                        <div x-data="{ prio: @entangle('priority') }">
                            <label class="block text-xs font-bold text-stone-800 mb-1.5">
                                Prioritas <span class="text-red-500">*</span>
                            </label>

                            <div class="relative grid grid-cols-3 p-1 rounded-2xl bg-stone-100/90 border border-stone-200/80">
                                <div
                                    class="absolute top-1 bottom-1 left-1 w-[calc((100%-0.5rem)/3)] rounded-xl bg-[#172620] shadow-sm transition-transform duration-200 ease-out pointer-events-none"
                                    :class="{
                                        'translate-x-0': prio === 'rendah',
                                        'translate-x-full': prio === 'normal',
                                        'translate-x-[200%]': prio === 'mendesak',
                                    }"
                                ></div>

                                <button
                                    type="button"
                                    @click="prio = 'rendah'"
                                    class="relative z-10 h-9 rounded-xl text-xs font-bold flex items-center justify-center gap-1.5 text-center transition-colors duration-200 cursor-pointer"
                                    :class="prio === 'rendah' ? 'text-white' : 'text-stone-600 hover:text-stone-900'"
                                >
                                    <span class="w-1.5 h-1.5 rounded-full transition-colors duration-200" :class="prio === 'rendah' ? 'bg-stone-300' : 'bg-stone-400/60'"></span>
                                    <span>Rendah</span>
                                </button>

                                <button
                                    type="button"
                                    @click="prio = 'normal'"
                                    class="relative z-10 h-9 rounded-xl text-xs font-bold flex items-center justify-center gap-1.5 text-center transition-colors duration-200 cursor-pointer"
                                    :class="prio === 'normal' ? 'text-white' : 'text-stone-600 hover:text-stone-900'"
                                >
                                    <span class="w-1.5 h-1.5 rounded-full transition-colors duration-200" :class="prio === 'normal' ? 'bg-[#9EE2C4]' : 'bg-stone-400/60'"></span>
                                    <span>Normal</span>
                                </button>

                                <button
                                    type="button"
                                    @click="prio = 'mendesak'"
                                    class="relative z-10 h-9 rounded-xl text-xs font-bold flex items-center justify-center gap-1.5 text-center transition-colors duration-200 cursor-pointer"
                                    :class="prio === 'mendesak' ? 'text-white' : 'text-stone-600 hover:text-stone-900'"
                                >
                                    <span class="w-1.5 h-1.5 rounded-full transition-colors duration-200" :class="prio === 'mendesak' ? 'bg-red-400' : 'bg-stone-400/60'"></span>
                                    <span>Mendesak</span>
                                </button>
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

                            @if (count($existingAttachments) + count($attachments) < 3)
                                <label class="flex items-center justify-center gap-2 h-10 px-3 rounded-xl border border-dashed border-stone-300 bg-stone-50/70 hover:bg-stone-100/80 text-xs font-semibold text-stone-600 cursor-pointer transition">
                                    <svg class="w-4 h-4 text-stone-500" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Zm10.5-11.25h.008v.008h-.008V8.25Zm.375 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z" /></svg>
                                    <span>Pilih gambar (JPG / PNG / WebP)</span>
                                    <input type="file" wire:model="attachments" multiple accept="image/png,image/jpeg,image/webp" class="hidden">
                                </label>
                            @endif
                            @error('attachments') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                            @error('attachments.*') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror

                            @if (! empty($existingAttachments) || ! empty($attachments))
                                <div class="grid grid-cols-3 gap-2 mt-2">
                                    @foreach ($existingAttachments as $eIdx => $ePath)
                                        <div wire:key="exist-att-{{ $eIdx }}" class="relative group rounded-xl overflow-hidden border border-stone-200 aspect-video bg-stone-100">
                                            <img src="{{ asset('storage/' . $ePath) }}" alt="Lampiran lama" class="w-full h-full object-cover">
                                            <button type="button" wire:click="removeExistingAttachment({{ $eIdx }})" class="absolute top-1 right-1 w-5 h-5 rounded-full bg-stone-900/80 text-white text-[10px] flex items-center justify-center hover:bg-red-600 cursor-pointer">&times;</button>
                                        </div>
                                    @endforeach

                                    @foreach ($attachments as $idx => $img)
                                        <div wire:key="temp-att-{{ $idx }}" class="relative group rounded-xl overflow-hidden border border-stone-200 aspect-video bg-stone-100">
                                            <img src="{{ $img->temporaryUrl() }}" alt="Preview" class="w-full h-full object-cover">
                                            <button type="button" wire:click="removeTempAttachment({{ $idx }})" class="absolute top-1 right-1 w-5 h-5 rounded-full bg-stone-900/80 text-white text-[10px] flex items-center justify-center hover:bg-red-600 cursor-pointer">&times;</button>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </div>

                    <!-- Footer Modal -->
                    <div class="px-5 sm:px-6 py-3.5 bg-stone-50/90 border-t border-stone-200/80 flex items-center justify-end gap-2.5 shrink-0">
                        <button type="button" @click="closeForm()" class="h-10 px-4 rounded-xl border border-stone-300 bg-white hover:bg-stone-100 active:scale-95 text-xs font-bold text-stone-700 transition cursor-pointer">
                            Batal
                        </button>
                        <button type="submit" wire:loading.attr="disabled" wire:target="submitTicket,attachments" class="h-10 px-5 rounded-xl bg-[#172620] hover:bg-[#21362D] active:scale-95 text-white text-xs font-bold shadow-sm transition cursor-pointer disabled:opacity-60">
                            <span wire:loading.remove wire:target="submitTicket">{{ $editingTicketId ? 'Simpan Perubahan' : 'Kirim Tiket Bantuan' }}</span>
                            <span wire:loading wire:target="submitTicket">Menyimpan...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endteleport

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
            :class="closing ? 'modal-backdrop-leave' : 'modal-backdrop-enter'"
            class="fixed inset-0 flex items-center justify-center bg-stone-950/60 p-3 sm:p-4 overflow-y-auto"
        >
            <div
                style="max-height: 90vh;"
                :class="closing ? 'modal-card-leave' : 'modal-card-enter'"
                class="bg-white border border-stone-200 rounded-3xl w-full max-w-xl shadow-2xl overflow-hidden flex flex-col my-auto"
            >
                <div class="px-5 sm:px-6 py-4 border-b border-stone-100 flex items-start justify-between gap-3 bg-gradient-to-r from-stone-50/90 via-white to-amber-50/40 shrink-0">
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
                    <!-- Ubah Status: Khusus Administrator -->
                    @if ($this->isAdmin)
                        <div
                            x-data="{
                                currentStatus: '{{ $detail->status }}',
                                selectStatus(val) {
                                    if (this.currentStatus === val) return;
                                    this.currentStatus = val;
                                    $wire.updateTicketStatus(val);
                                }
                            }"
                            wire:key="admin-status-{{ $detail->id }}"
                            class="flex flex-col sm:flex-row sm:items-center justify-between gap-2.5 p-3 rounded-2xl bg-stone-50 border border-stone-200/90"
                        >
                            <span class="text-xs font-bold text-stone-700 shrink-0">Status Tiket (Admin):</span>

                            <div class="relative grid grid-cols-4 p-1 rounded-xl bg-stone-200/70 border border-stone-200 w-full sm:w-[320px]">
                                <div
                                    class="absolute top-1 bottom-1 left-1 w-[calc((100%-0.5rem)/4)] rounded-lg bg-[#172620] shadow-sm transition-transform duration-200 ease-out pointer-events-none"
                                    :class="{
                                        'translate-x-0': currentStatus === 'open',
                                        'translate-x-full': currentStatus === 'in_progress',
                                        'translate-x-[200%]': currentStatus === 'resolved',
                                        'translate-x-[300%]': currentStatus === 'closed',
                                    }"
                                ></div>

                                <button
                                    type="button"
                                    @click="selectStatus('open')"
                                    class="relative z-10 h-8 rounded-lg text-[11px] font-bold flex items-center justify-center text-center transition-colors duration-200 cursor-pointer whitespace-nowrap"
                                    :class="currentStatus === 'open' ? 'text-white' : 'text-stone-600 hover:text-stone-900'"
                                >
                                    Menunggu
                                </button>

                                <button
                                    type="button"
                                    @click="selectStatus('in_progress')"
                                    class="relative z-10 h-8 rounded-lg text-[11px] font-bold flex items-center justify-center text-center transition-colors duration-200 cursor-pointer whitespace-nowrap"
                                    :class="currentStatus === 'in_progress' ? 'text-white' : 'text-stone-600 hover:text-stone-900'"
                                >
                                    Diproses
                                </button>

                                <button
                                    type="button"
                                    @click="selectStatus('resolved')"
                                    class="relative z-10 h-8 rounded-lg text-[11px] font-bold flex items-center justify-center text-center transition-colors duration-200 cursor-pointer whitespace-nowrap"
                                    :class="currentStatus === 'resolved' ? 'text-white' : 'text-stone-600 hover:text-stone-900'"
                                >
                                    Selesai
                                </button>

                                <button
                                    type="button"
                                    @click="selectStatus('closed')"
                                    class="relative z-10 h-8 rounded-lg text-[11px] font-bold flex items-center justify-center text-center transition-colors duration-200 cursor-pointer whitespace-nowrap"
                                    :class="currentStatus === 'closed' ? 'text-white' : 'text-stone-600 hover:text-stone-900'"
                                >
                                    Dibatalkan
                                </button>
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
                    @if (! in_array($detail->status, ['resolved', 'closed'], true) || $this->isAdmin)
                        <form wire:submit="sendReply" class="space-y-2 pt-1">
                            @if (in_array($detail->status, ['resolved', 'closed'], true) && $this->isAdmin)
                                <div class="rounded-lg bg-amber-50 border border-amber-200/80 px-3 py-1.5 text-[11px] text-amber-800 font-medium">
                                    Mode Admin: Tiket sudah <strong>{{ $this->statusLabel($detail->status) }}</strong>, tetapi Anda tetap dapat menambahkan catatan/balasan.
                                </div>
                            @endif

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
                                <div class="flex items-center gap-2">
                                    <label class="inline-flex items-center gap-1.5 h-9 px-3 rounded-xl border border-stone-300 bg-stone-50 hover:bg-stone-100 text-[11px] font-bold text-stone-700 cursor-pointer transition">
                                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m2.25 15.75 5.159-5.159a2.25 2.25 0 0 1 3.182 0l5.159 5.159m-1.5-1.5 1.409-1.409a2.25 2.25 0 0 1 3.182 0l2.909 2.909m-18 3.75h16.5a1.5 1.5 0 0 0 1.5-1.5V6a1.5 1.5 0 0 0-1.5-1.5H3.75A1.5 1.5 0 0 0 2.25 6v12a1.5 1.5 0 0 0 1.5 1.5Z" /></svg>
                                        <span>Lampirkan Foto</span>
                                        <input type="file" wire:model="replyAttachments" multiple accept="image/png,image/jpeg,image/webp" class="hidden">
                                    </label>
                                    <span wire:loading wire:target="replyAttachments" class="text-[11px] font-semibold text-[#9A6F26]">Mengunggah...</span>
                                </div>

                                <button type="submit" wire:loading.attr="disabled" wire:target="sendReply,replyAttachments" class="h-9 px-4 rounded-xl bg-[#172620] hover:bg-[#21362D] text-white text-xs font-bold cursor-pointer disabled:opacity-60">
                                    <span wire:loading.remove wire:target="sendReply">Kirim Balasan</span>
                                    <span wire:loading wire:target="sendReply">Mengirim...</span>
                                </button>
                            </div>
                            @error('replyAttachments') <p class="text-[11px] text-red-600 font-medium">{{ $message }}</p> @enderror
                            @error('replyAttachments.*') <p class="text-[11px] text-red-600 font-medium">{{ $message }}</p> @enderror
                        </form>
                    @else
                        <div class="rounded-xl border border-stone-200 bg-stone-50 px-4 py-3 text-center">
                            <p class="text-xs font-semibold text-stone-600">
                                Tiket ini telah <strong>{{ $this->statusLabel($detail->status) }}</strong> dan diskusi telah ditutup.
                            </p>
                        </div>
                    @endif
                </div>

                <div class="px-5 sm:px-6 py-3.5 bg-stone-50/90 border-t border-stone-200/80 flex items-center justify-between gap-2 shrink-0">
                    <div class="flex items-center gap-2">
                        @if ($this->canEditTicket($detail))
                            <button type="button" wire:click="openEditTicket({{ $detail->id }})" class="inline-flex items-center gap-1.5 h-9 px-3.5 rounded-xl bg-white hover:bg-stone-100 border border-stone-300 text-xs font-bold text-stone-800 active:scale-95 transition cursor-pointer">
                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L10.582 16.07a4.5 4.5 0 0 1-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 0 1 1.13-1.897l8.932-8.931Z" />
                                </svg>
                                <span>Edit Tiket</span>
                            </button>
                        @endif

                        @if ($this->canDeleteTicket($detail))
                            <button type="button" wire:click="confirmDeleteTicket({{ $detail->id }})" class="inline-flex items-center gap-1.5 h-9 px-3.5 rounded-xl bg-red-50/80 hover:bg-red-100 border border-red-200/60 hover:border-red-200 text-xs font-bold text-red-600 active:scale-95 transition cursor-pointer">
                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                                </svg>
                                <span>Hapus Tiket</span>
                            </button>
                        @endif
                    </div>

                    <button type="button" @click="closeModal()" class="h-9 px-4 rounded-xl border border-stone-300 bg-white hover:bg-stone-100 text-xs font-bold text-stone-700 active:scale-95 transition cursor-pointer">Tutup</button>
                </div>
            </div>
        </div>
        @endteleport
    @endif

    <!-- MODAL KONFIRMASI HAPUS TIKET -->
    @if ($showDeleteModal)
        @teleport('body')
        <div
            x-data="{
                closing: false,
                closeDelete() {
                    if (this.closing) return;
                    this.closing = true;
                    setTimeout(() => { $wire.set('showDeleteModal', false); }, 220);
                }
            }"
            @keydown.escape.window="closeDelete()"
            @click.self="closeDelete()"
            style="z-index: 9999;"
            :class="closing ? 'modal-backdrop-leave' : 'modal-backdrop-enter'"
            class="fixed inset-0 flex items-center justify-center bg-stone-950/60 p-3 sm:p-4 overflow-y-auto"
        >
            <div
                style="max-height: 90vh;"
                :class="closing ? 'modal-card-leave' : 'modal-card-enter'"
                class="bg-white border border-stone-200 rounded-3xl w-full max-w-sm shadow-2xl overflow-hidden my-auto"
            >
                <div class="p-6 text-center space-y-2.5">
                    <div class="w-11 h-11 rounded-2xl bg-red-50 border border-red-200/80 text-red-600 flex items-center justify-center mx-auto">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" /></svg>
                    </div>
                    <h3 class="text-base font-extrabold text-stone-900">Hapus Tiket Ini?</h3>
                    <p class="text-xs text-stone-500 leading-relaxed">Tiket <span class="font-mono font-bold text-stone-800">{{ $deletingTicketCode }}</span> beserta lampirannya akan dihapus permanen.</p>
                </div>
                <div class="px-6 py-3.5 bg-stone-50/90 border-t border-stone-200/80 flex items-center justify-end gap-2">
                    <button type="button" @click="closeDelete()" class="h-9 px-4 rounded-xl border border-stone-300 bg-white hover:bg-stone-100 active:scale-95 text-xs font-semibold text-stone-700 transition cursor-pointer">Batal</button>
                    <button
                        type="button"
                        @click="
                            closing = true;
                            window.flipDelete('#grid-support', 'animate-delete-ticket', {{ (int) $deletingTicketId }}, () => $wire.executeDeleteTicket());
                        "
                        class="h-9 px-4 rounded-xl bg-red-600 hover:bg-red-700 active:scale-95 text-white text-xs font-semibold shadow-xs transition cursor-pointer"
                    >Ya, Hapus</button>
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