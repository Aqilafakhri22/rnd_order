<?php

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Tim & Akses — E-ONE 1Souvenir')] class extends Component
{
    use WithPagination;

    public string $search = '';
    public string $roleFilter = 'all';

    // Modal Form
    public bool $showModal = false;
    public ?int $editingId = null;

    public string $name = '';
    public string $email = '';
    public string $role = 'rnd';
    public string $password = '';

    // Modal Hapus
    public bool $showDeleteModal = false;
    public ?int $deletingId = null;
    public string $deletingName = '';

    public function mount(): void
    {
        $this->ensureAdmin();
    }

    protected function ensureAdmin(): void
    {
        $user = Auth::user();
        $isAdmin = ($user?->role ?? null) === 'admin'
            || (method_exists($user, 'isAdmin') && $user->isAdmin());

        abort_unless($isAdmin, 403, 'Halaman ini hanya dapat diakses oleh Administrator.');
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function setRoleFilter(string $role): void
    {
        $this->roleFilter = $role;
        $this->resetPage();
    }

    public function openCreateModal(): void
    {
        $this->ensureAdmin();
        $this->resetValidation();
        $this->reset(['editingId', 'name', 'email', 'password']);
        $this->role = 'rnd';
        $this->showModal = true;
    }

    public function openEditModal(int $id): void
    {
        $this->ensureAdmin();
        $this->resetValidation();

        $user = User::findOrFail($id);
        $this->editingId = $user->id;
        $this->name = $user->name;
        $this->email = $user->email;
        $this->role = $user->role ?? 'rnd';
        $this->password = '';
        $this->showModal = true;
    }

    public function save(): void
    {
        $this->ensureAdmin();

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => [
                'required',
                'email',
                'max:150',
                Rule::unique('users', 'email')->ignore($this->editingId),
            ],
            'role' => ['required', 'string', 'max:50'],
            'password' => $this->editingId
                ? ['nullable', 'string', 'min:6']
                : ['required', 'string', 'min:6'],
        ], [
            'name.required' => 'Nama lengkap wajib diisi.',
            'email.required' => 'Email wajib diisi.',
            'email.email' => 'Format email tidak valid.',
            'email.unique' => 'Email sudah terdaftar.',
            'password.required' => 'Password wajib diisi.',
            'password.min' => 'Password minimal 6 karakter.',
        ]);

        if ($this->editingId) {
            $user = User::findOrFail($this->editingId);

            $data = [
                'name' => $validated['name'],
                'email' => $validated['email'],
                'role' => $validated['role'],
            ];

            if (filled($validated['password'])) {
                $data['password'] = Hash::make($validated['password']);
            }

            $user->update($data);
            $this->showModal = false;

            if ($user->id === Auth::id() && $user->role !== 'admin') {
                session()->flash('success', 'Role akun Anda telah diubah. Anda tidak lagi memiliki akses Administrator.');
                $this->redirectRoute('dashboard', navigate: true);
                return;
            }

            session()->flash('success', "Data pengguna {$user->name} diperbarui.");
        } else {
            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'role' => $validated['role'],
                'password' => Hash::make($validated['password']),
            ]);

            $this->showModal = false;
            session()->flash('success', "Pengguna {$user->name} berhasil ditambahkan.");
        }
    }

    public function confirmDelete(int $id): void
    {
        $this->ensureAdmin();

        if ($id === Auth::id()) {
            session()->flash('error', 'Anda tidak dapat menghapus akun yang sedang digunakan.');
            return;
        }

        $user = User::findOrFail($id);
        $this->deletingId = $user->id;
        $this->deletingName = $user->name;
        $this->showDeleteModal = true;
    }

    public function executeDelete(): void
    {
        $this->ensureAdmin();

        if (! $this->deletingId || $this->deletingId === Auth::id()) {
            $this->reset(['showDeleteModal', 'deletingId', 'deletingName']);
            return;
        }

        $user = User::findOrFail($this->deletingId);
        $name = $user->name;
        $user->delete();

        $this->reset(['showDeleteModal', 'deletingId', 'deletingName']);
        session()->flash('success', "Akun {$name} berhasil dihapus.");
    }

    public function with(): array
    {
        $users = User::query()
            ->when($this->roleFilter !== 'all', fn ($q) => $q->where('role', $this->roleFilter))
            ->when($this->search, function ($q) {
                $q->where(function ($sub) {
                    $sub->where('name', 'like', "%{$this->search}%")
                        ->orWhere('email', 'like', "%{$this->search}%")
                        ->orWhere('role', 'like', "%{$this->search}%");
                });
            })
            ->orderBy('name')
            ->paginate(10);

        return [
            'users' => $users,
            'totalUsers' => User::count(),
            'totalAdmin' => User::where('role', 'admin')->count(),
            'totalRnd' => User::where('role', 'rnd')->count(),
            'totalOther' => User::whereNotIn('role', ['admin', 'rnd'])->count(),
        ];
    }
};
?>

<div class="p-4 sm:p-6 max-w-6xl mx-auto space-y-5">
    <!-- Hero Banner Administrasi -->
    <div class="relative rounded-2xl bg-gradient-to-br from-[#13201B] via-[#1B2E26] to-[#233B31] text-white px-5 sm:px-6 py-5 overflow-hidden shadow-md border border-[#C89B54]/20 animate-card">
        <!-- Ambient Glow -->
        <div class="absolute -top-16 -right-12 w-72 h-72 rounded-full bg-[#C89B54]/35 blur-3xl pointer-events-none animate-glow"></div>
        <div class="absolute -bottom-20 left-1/3 w-72 h-48 rounded-full bg-[#9EE2C4]/15 blur-3xl pointer-events-none"></div>

        <!-- Dot Grid -->
        <div
            class="absolute inset-0 opacity-15 pointer-events-none"
            style="background-image: radial-gradient(#C89B54 1px, transparent 1px); background-size: 18px 18px;"
        ></div>

        <!-- Wave Accent -->
        <svg class="absolute inset-0 w-full h-full pointer-events-none opacity-35" viewBox="0 0 1200 220" preserveAspectRatio="none">
            <path d="M0,155 C340,210 620,60 950,125 C1080,150 1150,115 1200,100 L1200,220 L0,220 Z" fill="#0D1713" fill-opacity="0.45" />
            <path d="M0,170 C360,215 640,75 960,135 C1085,158 1155,125 1200,110" fill="none" stroke="#C89B54" stroke-opacity="0.35" stroke-width="2" />
        </svg>

        <div class="relative z-10 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div class="space-y-1">
                <span class="inline-flex items-center gap-2 px-2.5 py-0.5 rounded-full bg-white/10 backdrop-blur-xs border border-white/10 text-[10px] font-mono uppercase tracking-widest text-[#E5C185] font-semibold">
                    <span class="w-1.5 h-1.5 rounded-full bg-[#C89B54]"></span>
                    Administrasi Sistem
                </span>
                <h1 class="text-lg sm:text-xl font-extrabold tracking-tight text-white">
                    Tim &amp; Hak Akses Pengguna
                </h1>
                <p class="text-xs text-stone-300/80">
                    Atur akun tim dan pembagian peran akses (Administrator, Tim R&amp;D, QC, dan Produksi).
                </p>
            </div>

            <button
                type="button"
                wire:click="openCreateModal"
                class="group bg-[#9EE2C4] hover:bg-[#b0ebd1] text-[#11241C] rounded-xl px-4 py-2.5 flex items-center gap-3 transition-all duration-200 shadow-lg shadow-black/20 hover:-translate-y-0.5 cursor-pointer self-start sm:self-auto shrink-0"
            >
                <span class="w-7 h-7 rounded-lg bg-[#11241C]/12 group-hover:bg-[#11241C]/20 flex items-center justify-center text-sm font-extrabold transition">
                    +
                </span>
                <div class="text-left">
                    <span class="text-xs font-extrabold block leading-tight">Tambah Pengguna</span>
                    <span class="text-[10px] text-[#11241C]/75 block">Buat akun anggota baru</span>
                </div>
            </button>
        </div>
    </div>

    <!-- Kartu Ringkasan Role -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-3.5">
        <button
            type="button"
            wire:click="setRoleFilter('all')"
            class="animate-card card-hover text-left bg-white border rounded-2xl p-3.5 sm:p-4 transition-all cursor-pointer flex items-center justify-between gap-2 {{ $roleFilter === 'all' ? 'border-[#172620] ring-2 ring-[#172620]/10 shadow-xs' : 'border-stone-200/90 hover:border-stone-300' }}"
        >
            <div>
                <span class="text-[11px] font-semibold text-stone-500 block">Total Akun</span>
                <span class="text-xl sm:text-2xl font-extrabold text-stone-900 mt-0.5 block">{{ $totalUsers }}</span>
            </div>
            <div class="w-9 h-9 sm:w-10 sm:h-10 rounded-xl bg-stone-100 text-stone-700 flex items-center justify-center shrink-0">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 19.128a9.38 9.38 0 0 0 2.625.372 9.337 9.337 0 0 0 4.121-.952 4.125 4.125 0 0 0-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 0 1 8.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0 1 11.964-3.07M12 6.375a3.375 3.375 0 1 1-6.75 0 3.375 3.375 0 0 1 6.75 0Zm8.25 2.25a2.625 2.625 0 1 1-5.25 0 2.625 2.625 0 0 1 5.25 0Z" />
                </svg>
            </div>
        </button>

        <button
            type="button"
            wire:click="setRoleFilter('admin')"
            class="animate-card delay-75 card-hover text-left bg-white border rounded-2xl p-3.5 sm:p-4 transition-all cursor-pointer flex items-center justify-between gap-2 {{ $roleFilter === 'admin' ? 'border-[#C89B54] ring-2 ring-[#C89B54]/20 shadow-xs' : 'border-stone-200/90 hover:border-stone-300' }}"
        >
            <div>
                <span class="text-[11px] font-semibold text-stone-500 block">Administrator</span>
                <span class="text-xl sm:text-2xl font-extrabold text-stone-900 mt-0.5 block">{{ $totalAdmin }}</span>
            </div>
            <div class="w-9 h-9 sm:w-10 sm:h-10 rounded-xl bg-amber-50 border border-amber-200/70 text-[#9A6F26] flex items-center justify-center shrink-0">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75m-3-7.036A11.959 11.959 0 0 1 3.598 6 11.99 11.99 0 0 0 3 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285Z" />
                </svg>
            </div>
        </button>

        <button
            type="button"
            wire:click="setRoleFilter('rnd')"
            class="animate-card delay-150 card-hover text-left bg-white border rounded-2xl p-3.5 sm:p-4 transition-all cursor-pointer flex items-center justify-between gap-2 {{ $roleFilter === 'rnd' ? 'border-emerald-500 ring-2 ring-emerald-500/15 shadow-xs' : 'border-stone-200/90 hover:border-stone-300' }}"
        >
            <div>
                <span class="text-[11px] font-semibold text-stone-500 block">Tim R&amp;D</span>
                <span class="text-xl sm:text-2xl font-extrabold text-stone-900 mt-0.5 block">{{ $totalRnd }}</span>
            </div>
            <div class="w-9 h-9 sm:w-10 sm:h-10 rounded-xl bg-emerald-50 border border-emerald-200/70 text-emerald-700 flex items-center justify-center shrink-0">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M9.75 3.104v5.714a2.25 2.25 0 0 1-.659 1.591L5 14.5M9.75 3.104c-.251.023-.501.05-.75.082m.75-.082a24.301 24.301 0 0 1 4.5 0m0 0v5.714c0 .597.237 1.17.659 1.591L19.8 15.3M14.25 3.104c.251.023.501.05.75.082M19.8 15.3l-1.57.393A9.065 9.065 0 0 1 12 15a9.065 9.065 0 0 0-6.23-.693L5 14.5m14.8.8 1.402 1.402c1.232 1.232.65 3.318-1.067 3.611A48.309 48.309 0 0 1 12 21c-2.773 0-5.491-.235-8.135-.687-1.718-.293-2.3-2.379-1.067-3.61L5 14.5" />
                </svg>
            </div>
        </button>

        <button
            type="button"
            wire:click="setRoleFilter('qc')"
            class="animate-card delay-225 card-hover text-left bg-white border rounded-2xl p-3.5 sm:p-4 transition-all cursor-pointer flex items-center justify-between gap-2 {{ $roleFilter === 'qc' ? 'border-sky-500 ring-2 ring-sky-500/15 shadow-xs' : 'border-stone-200/90 hover:border-stone-300' }}"
        >
            <div>
                <span class="text-[11px] font-semibold text-stone-500 block">QC &amp; Produksi</span>
                <span class="text-xl sm:text-2xl font-extrabold text-stone-900 mt-0.5 block">{{ $totalOther }}</span>
            </div>
            <div class="w-9 h-9 sm:w-10 sm:h-10 rounded-xl bg-sky-50 border border-sky-200/70 text-sky-700 flex items-center justify-center shrink-0">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M11.42 15.17 17.25 21A2.652 2.652 0 0 0 21 17.25l-5.877-5.877M11.42 15.17l2.496-3.03c.317-.384.74-.626 1.208-.766M11.42 15.17l-4.655 5.653a2.548 2.548 0 1 1-3.586-3.586l6.837-5.63m5.108-.233c.55-.164 1.163-.188 1.743-.14a4.5 4.5 0 0 0 4.486-6.336l-3.276 3.277a3.004 3.004 0 0 1-2.25-2.25l3.276-3.276a4.5 4.5 0 0 0-6.336 4.486c.091 1.076-.071 2.264-.904 2.95l-.102.085m-1.745 1.437L5.909 7.5H4.5L2.25 3.75l1.5-1.5L7.5 4.5v1.409l4.26 4.26m-1.745 1.437 1.745-1.437m6.615 8.206L15.75 15.75M4.867 19.125h.008v.008h-.008v-.008Z" />
                </svg>
            </div>
        </button>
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

    @if (session('error'))
        <div class="rounded-xl bg-red-600 text-white px-4 py-3 text-xs font-medium">
            {{ session('error') }}
        </div>
    @endif

    <!-- Filter & Pencarian -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 animate-card delay-150">
        <div class="relative w-full sm:w-80">
            <svg class="w-3.5 h-3.5 text-stone-400 absolute left-3 top-1/2 -translate-y-1/2" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
            </svg>
            <input
                wire:model.live.debounce.300ms="search"
                type="text"
                placeholder="Cari nama, email, atau role..."
                class="w-full h-9 pl-9 pr-3 rounded-xl border border-stone-200 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 focus:border-[#172620] outline-none shadow-2xs"
            >
        </div>

        @if ($roleFilter !== 'all')
            <button
                type="button"
                wire:click="setRoleFilter('all')"
                class="text-xs font-semibold text-[#9A6F26] hover:underline self-start sm:self-auto cursor-pointer"
            >
                &times; Tampilkan semua role
            </button>
        @endif
    </div>

    <!-- Tabel Pengguna -->
    <div
        wire:loading.class="opacity-50 pointer-events-none transition-opacity duration-200"
        wire:target="search, roleFilter, setRoleFilter, gotoPage, previousPage, nextPage"
        class="bg-white border border-stone-200/90 rounded-2xl overflow-hidden shadow-2xs animate-card delay-225"
    >
        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse">
                <thead>
                    <tr class="border-b border-stone-200 bg-stone-50/70 text-[11px] font-semibold text-stone-500">
                        <th class="py-3 px-4">Pengguna</th>
                        <th class="py-3 px-4">Email</th>
                        <th class="py-3 px-4">Role / Akses</th>
                        <th class="py-3 px-4 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody id="grid-users" class="divide-y divide-stone-100 text-xs">
                    @forelse ($users as $user)
                        @php
                            $badgeStyle = match ($user->role) {
                                'admin' => 'bg-amber-50 text-[#8A5F1B] border-amber-300/80',
                                'rnd' => 'bg-emerald-50 text-emerald-800 border-emerald-200',
                                'qc' => 'bg-sky-50 text-sky-800 border-sky-200',
                                default => 'bg-stone-100 text-stone-700 border-stone-200',
                            };
                            $avatarStyle = match ($user->role) {
                                'admin' => 'bg-[#172620] text-[#C89B54] ring-2 ring-[#C89B54]/40',
                                'rnd' => 'bg-emerald-900 text-emerald-200',
                                'qc' => 'bg-sky-900 text-sky-200',
                                default => 'bg-stone-700 text-stone-200',
                            };
                            $roleName = match ($user->role) {
                                'admin' => 'Administrator',
                                'rnd' => 'Tim R&D',
                                'qc' => 'Quality Control (QC)',
                                'staff' => 'Staff / Produksi',
                                default => strtoupper($user->role ?? 'USER'),
                            };
                        @endphp

                        <tr
                            wire:key="user-{{ $user->id }}"
                            data-card="true"
                            data-id="{{ $user->id }}"
                            x-data="{ removing: false }"
                            @animate-delete-user.window="if (Number($event.detail.id) === {{ $user->id }}) removing = true"
                            :class="removing ? 'card-deleting' : ''"
                            class="hover:bg-stone-50/90 transition-all duration-150"
                        >
                            <td class="py-3 px-4 font-bold text-stone-900 whitespace-nowrap">
                                <div class="flex items-center gap-3">
                                    <span class="w-8 h-8 rounded-full font-extrabold text-xs flex items-center justify-center shrink-0 {{ $avatarStyle }}">
                                        {{ strtoupper(substr($user->name, 0, 1)) }}
                                    </span>
                                    <div class="flex items-center gap-2">
                                        <span>{{ $user->name }}</span>
                                        @if ($user->id === auth()->id())
                                            <span class="px-2 py-0.5 rounded-full bg-emerald-50 border border-emerald-200 text-[10px] font-mono font-semibold text-emerald-700">
                                                Anda
                                            </span>
                                        @endif
                                    </div>
                                </div>
                            </td>
                            <td class="py-3 px-4 text-stone-600 font-mono whitespace-nowrap">{{ $user->email }}</td>
                            <td class="py-3 px-4 whitespace-nowrap">
                                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-[11px] font-bold border {{ $badgeStyle }}">
                                    <span class="w-1.5 h-1.5 rounded-full bg-current opacity-75"></span>
                                    {{ method_exists($user, 'roleLabel') ? $user->roleLabel() : $roleName }}
                                </span>
                            </td>
                            <td class="py-3 px-4 text-right space-x-2 whitespace-nowrap">
                                <button
                                    type="button"
                                    wire:click="openEditModal({{ $user->id }})"
                                    class="px-2.5 py-1 rounded-lg border border-stone-200 hover:bg-stone-100 font-semibold text-stone-700 transition cursor-pointer"
                                >
                                    Edit
                                </button>
                                @if ($user->id !== auth()->id())
                                    <button
                                        type="button"
                                        wire:click="confirmDelete({{ $user->id }})"
                                        class="px-2.5 py-1 rounded-lg border border-red-200 bg-red-50/50 hover:bg-red-100/70 font-semibold text-red-600 transition cursor-pointer"
                                    >
                                        Hapus
                                    </button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="py-10 px-4 text-center text-xs text-stone-500">
                                Pengguna tidak ditemukan.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($users->hasPages())
            <div class="px-4 py-3 border-t border-stone-200">
                {{ $users->links() }}
            </div>
        @endif
    </div>

    <!-- MODAL FORM PENGGUNA -->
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
            style="z-index: 9999;"
            :class="closing ? 'modal-backdrop-leave' : 'modal-backdrop-enter'"
            class="fixed inset-0 flex items-center justify-center bg-stone-950/60 p-3 sm:p-4 overflow-y-auto"
        >
            <div
                style="max-height: 90vh;"
                :class="closing ? 'modal-card-leave' : 'modal-card-enter'"
                class="bg-white border border-stone-200/90 rounded-3xl w-full max-w-lg shadow-2xl flex flex-col overflow-hidden my-auto"
            >
                <!-- Header Modal -->
                <div class="px-5 sm:px-6 py-4 sm:py-5 border-b border-stone-100 flex items-start justify-between gap-4 bg-gradient-to-r from-stone-50/90 via-white to-amber-50/40 shrink-0">
                    <div class="flex items-center gap-3.5">
                        <div class="w-10 h-10 rounded-2xl bg-[#172620] text-[#E5C185] flex items-center justify-center shrink-0 shadow-sm">
                            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M18 7.5v3m0 0v3m0-3h3m-3 0h-3m-2.25-4.125a3.375 3.375 0 1 1-6.75 0 3.375 3.375 0 0 1 6.75 0ZM3 19.235v-.11a6.375 6.375 0 0 1 12.75 0v.109A12.318 12.318 0 0 1 9.374 21c-2.331 0-4.512-.645-6.374-1.766Z" />
                            </svg>
                        </div>
                        <div>
                            <h3 class="text-base font-extrabold text-stone-900 tracking-tight">
                                {{ $editingId ? 'Edit Pengguna' : 'Tambah Pengguna Baru' }}
                            </h3>
                            <p class="text-xs text-stone-500 mt-0.5">
                                Atur identitas akun dan hak akses tim di sistem E-ONE.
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

                <!-- Body Form -->
                <form wire:submit="save" autocomplete="off" class="flex flex-col flex-1 min-h-0">
                    <div class="p-5 sm:p-6 space-y-4 overflow-y-auto">
                        <!-- Nama Lengkap -->
                        <div>
                            <label class="block text-xs font-bold text-stone-800 mb-1.5">
                                Nama Lengkap <span class="text-red-500">*</span>
                            </label>
                            <input
                                wire:model="name"
                                type="text"
                                placeholder="Nama Lengkap"
                                class="w-full h-10 px-3.5 rounded-xl border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 transition"
                            >
                            @error('name') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                        </div>

                        <!-- Email -->
                        <div>
                            <label class="block text-xs font-bold text-stone-800 mb-1.5">
                                Email <span class="text-red-500">*</span>
                            </label>
                            <input
                                wire:model="email"
                                type="email"
                                autocomplete="new-email"
                                placeholder="Email"
                                class="w-full h-10 px-3.5 rounded-xl border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 transition"
                            >
                            @error('email') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                        </div>

                        <!-- Custom Dropdown Role / Hak Akses -->
                        <div
                            class="relative"
                            x-data="{
                                open: false,
                                selected: @entangle('role'),
                                roles: [
                                    { value: 'admin', label: 'Administrator', desc: 'Akses penuh seluruh fitur & pengaturan tim', badge: 'bg-amber-50 text-[#8A5F1B] border-amber-300/80' },
                                    { value: 'rnd', label: 'Tim R&D', desc: 'Kelola pekerjaan riset, prototipe & anggaran', badge: 'bg-emerald-50 text-emerald-800 border-emerald-200' },
                                    { value: 'qc', label: 'Quality Control (QC)', desc: 'Pemeriksaan standar kualitas & kelayakan', badge: 'bg-sky-50 text-sky-800 border-sky-200' },
                                    { value: 'staff', label: 'Staff / Produksi', desc: 'Akses operasional & pembaruan progres kerja', badge: 'bg-stone-100 text-stone-700 border-stone-200' },
                                ],
                                get currentRole() {
                                    return this.roles.find(r => r.value === this.selected) || this.roles[1];
                                },
                                choose(val) {
                                    this.selected = val;
                                    this.open = false;
                                }
                            }"
                            @click.outside="open = false"
                        >
                            <label class="block text-xs font-bold text-stone-800 mb-1.5">
                                Role / Hak Akses <span class="text-red-500">*</span>
                            </label>

                            <button
                                type="button"
                                @click="open = !open"
                                class="w-full h-10 px-3.5 rounded-xl border border-stone-300/90 bg-white text-xs text-left flex items-center justify-between gap-2 hover:border-stone-400 focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 outline-none transition cursor-pointer"
                            >
                                <span class="flex items-center gap-2 min-w-0">
                                    <span class="px-2 py-0.5 rounded-md text-[10px] font-bold border shrink-0" :class="currentRole.badge" x-text="currentRole.label"></span>
                                    <span class="text-stone-500 truncate hidden sm:inline" x-text="currentRole.desc"></span>
                                </span>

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
                                class="mt-1.5 bg-white border border-stone-200 rounded-2xl shadow-lg overflow-hidden divide-y divide-stone-100"
                            >
                                <template x-for="item in roles" :key="item.value">
                                    <button
                                        type="button"
                                        @click="choose(item.value)"
                                        class="w-full px-3.5 py-2.5 text-left flex items-center justify-between gap-3 hover:bg-stone-50 transition cursor-pointer"
                                        :class="selected === item.value ? 'bg-[#172620]/5' : ''"
                                    >
                                        <div class="min-w-0">
                                            <span class="text-xs font-bold text-stone-900 block" x-text="item.label"></span>
                                            <span class="text-[11px] text-stone-500 truncate block mt-0.5" x-text="item.desc"></span>
                                        </div>
                                        <span x-show="selected === item.value" class="w-5 h-5 rounded-full bg-[#172620] text-[#9EE2C4] flex items-center justify-center text-[11px] font-bold shrink-0">
                                            &#10003;
                                        </span>
                                    </button>
                                </template>
                            </div>
                            @error('role') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                        </div>

                        <!-- Password -->
                        <div x-data="{ showPass: false }">
                            <label class="block text-xs font-bold text-stone-800 mb-1.5">
                                Password
                                @if ($editingId)
                                    <span class="text-stone-400 font-normal">(kosongkan jika tidak diubah)</span>
                                @else
                                    <span class="text-red-500">*</span>
                                @endif
                            </label>
                            <div class="relative">
                                <input
                                    wire:model="password"
                                    :type="showPass ? 'text' : 'password'"
                                    autocomplete="new-password"
                                    placeholder="Minimal 6 karakter"
                                    class="w-full h-10 pl-3.5 pr-14 rounded-xl border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 transition"
                                >
                                <button
                                    type="button"
                                    @click="showPass = !showPass"
                                    tabindex="-1"
                                    class="absolute inset-y-0 right-0 px-3.5 text-[11px] font-semibold text-stone-500 hover:text-stone-900 transition cursor-pointer"
                                >
                                    <span x-text="showPass ? 'Tutup' : 'Lihat'"></span>
                                </button>
                            </div>
                            @error('password') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <!-- Footer Modal (Selalu Terlihat) -->
                    <div class="px-5 sm:px-6 py-3.5 bg-stone-50/90 border-t border-stone-200/80 flex items-center justify-end gap-2.5 shrink-0">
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
                            wire:target="save"
                            class="h-10 px-5 rounded-xl bg-[#172620] hover:bg-[#21362D] active:scale-95 text-white text-xs font-bold flex items-center gap-2 shadow-sm transition cursor-pointer disabled:opacity-60"
                        >
                            <span wire:loading.remove wire:target="save">{{ $editingId ? 'Simpan Perubahan' : 'Simpan Pengguna' }}</span>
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
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                        </svg>
                    </div>

                    <h3 class="text-base font-extrabold text-stone-900">Hapus Pengguna?</h3>
                    <p class="text-xs text-stone-500 leading-relaxed">
                        Akun <strong class="text-stone-800">{{ $deletingName }}</strong> akan dihapus permanen dan tidak bisa lagi login ke sistem.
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
                            const id = {{ (int) $deletingId }};
                            closing = true;
                            window.dispatchEvent(new CustomEvent('animate-delete-user', { detail: { id } }));
                            setTimeout(() => { $wire.executeDelete(); }, 340);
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