<?php

use App\Models\Budget;
use App\Models\Karyawan;
use App\Models\WorkOrder;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

new #[Title('Anggaran & Belanja R&D — E-ONE 1Souvenir')] class extends Component
{
    use WithFileUploads;
    use WithPagination;

    public string $activeTab = 'all';      // all | anggaran | pembelian_langsung
    public string $paguStatus = 'all';     // all | safe | warning | over
    public string $receiptFilter = 'all';  // all | with_receipt | missing_receipt
    public string $search = '';
    public string $periodFilter = 'all';   // all | this_month | last_month | this_year | custom
    public string $customMonth = '';       // format YYYY-MM
    public ?int $filterPemintaId = null;
    public ?int $filterWorkOrderId = null;
    public bool $showProjectRecap = false;

    // Form Modal (Create & Edit)
    public ?int $editingId = null;
    public int $formResetKey = 0;

    public string $type = 'anggaran';
    public string $title = '';
    public ?int $peminta_id = null;
    public ?int $work_order_id = null;
    public $limit_amount = '';
    public string $notes = '';

    // Rincian Item pada Form Modal
    public array $items = [];
    public array $itemReceipts = []; // TemporaryUploadedFile keyed by index

    // Modal Detail
    public bool $showDetailModal = false;
    public ?Budget $selectedBudget = null;
    public string $newItemName = '';
    public $newItemAmount = '';
    public string $newItemNote = '';
    public $newItemReceipt = null;
    public int $detailItemResetKey = 0;

    // Inline Edit Item di Modal Detail
    public ?int $editingItemId = null;
    public string $editItemName = '';
    public $editItemAmount = '';
    public string $editItemNote = '';
    public ?string $editItemExistingReceipt = null;
    public bool $removeEditItemReceipt = false;
    public $editItemReceipt = null;
    public int $editItemResetKey = 0;

    // Modal Konfirmasi Hapus Catatan Utama
    public bool $showDeleteModal = false;
    public ?int $deletingId = null;
    public string $deletingCode = '';
    public string $deletingTitle = '';

    // Modal Konfirmasi Hapus Item Dana
    public bool $showDeleteItemModal = false;
    public ?int $deletingItemId = null;
    public string $deletingItemName = '';

    public function mount(): void
    {
        if (empty($this->customMonth)) {
            $this->customMonth = now('Asia/Jakarta')->format('Y-m');
        }

        if (empty($this->items)) {
            $this->items = [$this->makeEmptyItem()];
        }
    }

    protected function makeEmptyItem(): array
    {
        return [
            '_uid' => (string) Str::ulid(),
            'id' => null,
            'item_name' => '',
            'amount' => '',
            'note' => '',
            'receipt_path' => null,
            'remove_receipt' => false,
        ];
    }

    protected function isAdminUser(): bool
    {
        $user = Auth::user();

        return ($user?->role ?? null) === 'admin'
            || ($user && method_exists($user, 'isAdmin') && $user->isAdmin());
    }

    protected function canManageBudget(Budget $budget): bool
    {
        return $budget->isAccessibleBy();
    }

    protected function resolveDateRange(): ?array
    {
        $tz = 'Asia/Jakarta';
        $now = now($tz);

        return match ($this->periodFilter) {
            'this_month' => [
                $now->copy()->startOfMonth()->utc(),
                $now->copy()->endOfMonth()->utc(),
            ],
            'last_month' => [
                $now->copy()->subMonthNoOverflow()->startOfMonth()->utc(),
                $now->copy()->subMonthNoOverflow()->endOfMonth()->utc(),
            ],
            'this_year' => [
                $now->copy()->startOfYear()->utc(),
                $now->copy()->endOfYear()->utc(),
            ],
            'custom' => preg_match('/^\d{4}-\d{2}$/', $this->customMonth)
                ? [
                    Carbon::createFromFormat('Y-m', $this->customMonth, $tz)->startOfMonth()->utc(),
                    Carbon::createFromFormat('Y-m', $this->customMonth, $tz)->endOfMonth()->utc(),
                ]
                : null,
            default => null,
        };
    }

    protected function buildFilteredBudgetQuery(bool $applyTabAndPagu = true): Builder
    {
        $dateRange = $this->resolveDateRange();
        $usedSubquery = 'COALESCE((SELECT SUM(amount) FROM budget_items WHERE budget_items.budget_id = budgets.id), 0)';

        return Budget::visibleTo()
            ->when($applyTabAndPagu && $this->activeTab !== 'all', function (Builder $q) {
                $q->where('type', $this->activeTab);
            })
            ->when($dateRange, fn (Builder $q) => $q->whereBetween('created_at', $dateRange))
            ->when($this->filterPemintaId, fn (Builder $q) => $q->where('peminta_id', $this->filterPemintaId))
            ->when($this->filterWorkOrderId, fn (Builder $q) => $q->where('work_order_id', $this->filterWorkOrderId))
            ->when($this->receiptFilter === 'with_receipt', function (Builder $q) {
                $q->whereHas('items', fn ($i) => $i->whereNotNull('receipt_path')->where('receipt_path', '!=', ''));
            })
            ->when($this->receiptFilter === 'missing_receipt', function (Builder $q) {
                $q->whereHas('items', fn ($i) => $i->whereNull('receipt_path')->orWhere('receipt_path', ''));
            })
            ->when($applyTabAndPagu && $this->paguStatus !== 'all', function (Builder $q) use ($usedSubquery) {
                $q->where('type', 'anggaran');

                match ($this->paguStatus) {
                    'safe' => $q->whereRaw("{$usedSubquery} < (limit_amount * 0.8)"),
                    'warning' => $q->whereRaw("{$usedSubquery} >= (limit_amount * 0.8) AND {$usedSubquery} <= limit_amount"),
                    'over' => $q->whereRaw("{$usedSubquery} > limit_amount"),
                    default => null,
                };
            })
            ->when($this->search, function (Builder $q) {
                $q->where(function (Builder $sub) {
                    $sub->where('code', 'like', "%{$this->search}%")
                        ->orWhere('title', 'like', "%{$this->search}%")
                        ->orWhere('notes', 'like', "%{$this->search}%")
                        ->orWhereHas('peminta', fn ($k) => $k->where('name', 'like', "%{$this->search}%")->orWhere('inisial', 'like', "%{$this->search}%"))
                        ->orWhereHas('workOrder', fn ($w) => $w->where('product_name', 'like', "%{$this->search}%")->orWhere('ticket_code', 'like', "%{$this->search}%"))
                        ->orWhereHas('items', fn ($i) => $i->where('item_name', 'like', "%{$this->search}%")->orWhere('note', 'like', "%{$this->search}%"));
                });
            });
    }

    protected function deleteReceiptFile(?string $path): void
    {
        if ($path && Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }

    public function setTab(string $tab): void
    {
        $this->activeTab = $tab;
        if ($tab === 'pembelian_langsung') {
            $this->paguStatus = 'all';
        }
        $this->resetPage();
    }

    public function setPaguStatus(string $status): void
    {
        $this->paguStatus = $this->paguStatus === $status ? 'all' : $status;
        if ($this->paguStatus !== 'all' && $this->activeTab === 'pembelian_langsung') {
            $this->activeTab = 'all';
        }
        $this->resetPage();
    }

    public function updatedReceiptFilter(): void
    {
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedPeriodFilter(): void
    {
        $this->resetPage();
    }

    public function updatedCustomMonth(): void
    {
        if ($this->periodFilter === 'custom') {
            $this->resetPage();
        }
    }

    public function updatedFilterPemintaId($value): void
    {
        $this->filterPemintaId = $value ? (int) $value : null;
        $this->resetPage();
    }

    public function updatedFilterWorkOrderId($value): void
    {
        $this->filterWorkOrderId = $value ? (int) $value : null;
        $this->resetPage();
    }

    public function filterByPeminta(?int $pemintaId): void
    {
        if (! $pemintaId) {
            return;
        }
        $this->filterPemintaId = $this->filterPemintaId === $pemintaId ? null : $pemintaId;
        $this->resetPage();
    }

    public function filterByWorkOrder(?int $workOrderId): void
    {
        if (! $workOrderId) {
            return;
        }
        $this->filterWorkOrderId = $this->filterWorkOrderId === $workOrderId ? null : $workOrderId;
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->activeTab = 'all';
        $this->paguStatus = 'all';
        $this->receiptFilter = 'all';
        $this->search = '';
        $this->periodFilter = 'all';
        $this->filterPemintaId = null;
        $this->filterWorkOrderId = null;
        $this->resetPage();
    }

    public function exportCsv(): StreamedResponse
    {
        $records = $this->buildFilteredBudgetQuery(true)
            ->with(['peminta', 'workOrder', 'items'])
            ->latest()
            ->get();

        $fileSuffix = match ($this->periodFilter) {
            'this_month' => now('Asia/Jakarta')->format('Y-m'),
            'last_month' => now('Asia/Jakarta')->subMonthNoOverflow()->format('Y-m'),
            'this_year' => now('Asia/Jakarta')->format('Y'),
            'custom' => $this->customMonth ?: 'custom',
            default => 'semua-periode',
        };

        $filename = "rekap-anggaran-rnd-{$fileSuffix}-" . now('Asia/Jakarta')->format('Ymd-His') . '.csv';

        return response()->streamDownload(function () use ($records) {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBFsep=;\n");

            fputcsv($handle, [
                'Kode',
                'Jenis',
                'Tanggal Catat (WIB)',
                'Keperluan',
                'Inisial Peminta',
                'Nama Peminta',
                'Kode Tugas R&D',
                'Nama Tugas R&D',
                'Batas Anggaran (Rp)',
                'Total Terpakai (Rp)',
                'Sisa / Selisih (Rp)',
                'Status Pagu',
                'Catatan Umum',
                'Nama Item',
                'Nominal Item (Rp)',
                'Catatan Item',
                'Lampiran Nota',
            ], ';');

            foreach ($records as $budget) {
                $isAnggaran = $budget->type === 'anggaran';
                $jenisLabel = $isAnggaran ? 'Anggaran' : 'Pembelian Langsung';
                $limit = $isAnggaran ? (int) $budget->limit_amount : 0;
                $totalUsed = (int) $budget->items->sum('amount');
                $sisa = $isAnggaran ? ($limit - $totalUsed) : 0;
                $pct = ($isAnggaran && $limit > 0) ? ($totalUsed / $limit) * 100 : 0;
                $statusPagu = ! $isAnggaran
                    ? 'Langsung'
                    : ($sisa < 0 ? 'Over-Budget' : ($pct >= 80 ? 'Mendekati Limit' : 'Aman'));

                $createdAt = $budget->created_at?->timezone('Asia/Jakarta')->format('d/m/Y H:i') ?? '';
                $items = $budget->items->isNotEmpty() ? $budget->items : collect([null]);

                foreach ($items as $idx => $item) {
                    fputcsv($handle, [
                        $budget->code,
                        $jenisLabel,
                        $createdAt,
                        $budget->title,
                        $budget->peminta?->inisial ?? '',
                        $budget->peminta?->name ?? '',
                        $budget->workOrder?->ticket_code ?? '',
                        $budget->workOrder?->product_name ?? '',
                        $idx === 0 ? $limit : '',
                        $idx === 0 ? $totalUsed : '',
                        $idx === 0 ? $sisa : '',
                        $idx === 0 ? $statusPagu : '',
                        $idx === 0 ? ($budget->notes ?? '') : '',
                        $item?->item_name ?? '',
                        $item ? (int) $item->amount : 0,
                        $item?->note ?? '',
                        $item?->receipt_path ? Storage::disk('public')->url($item->receipt_path) : '',
                    ], ';');
                }
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function updatedType(string $value): void
    {
        $this->resetValidation('limit_amount');
        if ($value === 'pembelian_langsung') {
            $this->limit_amount = '';
        }
    }

    public function openCreateModal(string $defaultType = 'anggaran'): void
    {
        $this->resetValidation();
        $this->reset(['editingId', 'title', 'peminta_id', 'work_order_id', 'notes', 'itemReceipts']);
        $this->type = $defaultType;
        $this->limit_amount = '';
        $this->items = [$this->makeEmptyItem()];
        $this->formResetKey++;
    }

    public function openEditModal(int $id): void
    {
        $budget = Budget::visibleTo()->with('items')->findOrFail($id);

        if (! $this->canManageBudget($budget)) {
            $this->dispatch('notify', message: 'Akses ditolak: Anda tidak berhak mengubah catatan ini.');
            return;
        }

        $this->resetValidation();
        $this->reset(['itemReceipts']);
        $this->showDetailModal = false;

        $this->editingId = $budget->id;
        $this->type = $budget->type;
        $this->title = $budget->title;
        $this->peminta_id = $budget->peminta_id;
        $this->work_order_id = $budget->work_order_id;
        $this->limit_amount = $budget->type === 'anggaran' ? (string) ((int) $budget->limit_amount) : '';
        $this->notes = (string) ($budget->notes ?? '');

        $mappedItems = $budget->items->map(fn ($item) => [
            '_uid' => 'item-' . $item->id,
            'id' => $item->id,
            'item_name' => $item->item_name,
            'amount' => (string) ((int) $item->amount),
            'note' => (string) ($item->note ?? ''),
            'receipt_path' => $item->receipt_path,
            'remove_receipt' => false,
        ])->values()->all();

        $this->items = ! empty($mappedItems) ? $mappedItems : [$this->makeEmptyItem()];
        $this->formResetKey++;

        $this->dispatch('budget-form-open');
    }

    public function addItemRow(): void
    {
        $this->items[] = $this->makeEmptyItem();
    }

    public function removeItemRow(int $index): void
    {
        if (count($this->items) > 1) {
            $reindexedReceipts = [];
            $newIdx = 0;

            foreach ($this->items as $oldIdx => $_row) {
                if ((int) $oldIdx === $index) {
                    continue;
                }
                if (isset($this->itemReceipts[$oldIdx])) {
                    $reindexedReceipts[$newIdx] = $this->itemReceipts[$oldIdx];
                }
                $newIdx++;
            }

            unset($this->items[$index]);
            $this->items = array_values($this->items);
            $this->itemReceipts = $reindexedReceipts;
        }
    }

    public function markFormItemReceiptRemoved(int $index): void
    {
        if (isset($this->items[$index])) {
            $this->items[$index]['remove_receipt'] = true;
            $this->items[$index]['receipt_path'] = null;
        }
        unset($this->itemReceipts[$index]);
    }

    public function save(): void
    {
        if (! Auth::check()) {
            abort(403);
        }

        $cleanLimit = $this->type === 'anggaran'
            ? (int) preg_replace('/[^0-9]/', '', (string) $this->limit_amount)
            : 0;

        $this->limit_amount = $cleanLimit;

        foreach ($this->items as $i => $row) {
            $this->items[$i]['amount'] = (int) preg_replace('/[^0-9]/', '', (string) ($row['amount'] ?? 0));
        }

        $this->validate([
            'type' => 'required|in:anggaran,pembelian_langsung',
            'title' => 'required|string|max:200',
            'peminta_id' => 'required|exists:tb_karyawan,id',
            'work_order_id' => 'nullable|exists:work_orders,id',
            'limit_amount' => $this->type === 'anggaran' ? 'required|numeric|min:1000' : 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1',
            'items.*.item_name' => 'required|string|max:200',
            'items.*.amount' => 'required|numeric|min:1',
            'items.*.note' => 'nullable|string|max:200',
            'itemReceipts.*' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:5120',
        ], [
            'title.required' => 'Keperluan wajib diisi.',
            'peminta_id.required' => 'Peminta wajib dipilih.',
            'limit_amount.min' => 'Batas anggaran minimal Rp 1.000.',
            'items.*.item_name.required' => 'Nama item wajib diisi.',
            'items.*.amount.min' => 'Nominal item minimal Rp 1.',
            'itemReceipts.*.mimes' => 'Bukti nota harus berupa gambar (JPG, PNG, WEBP) atau PDF.',
            'itemReceipts.*.max' => 'Ukuran file nota maksimal 5 MB.',
        ]);

        if ($this->work_order_id) {
            $linkedWo = WorkOrder::visibleTo()->find($this->work_order_id);
            if (! $linkedWo) {
                $this->addError('work_order_id', 'Tugas R&D yang dipilih tidak valid.');
                return;
            }
        }

        if ($this->editingId) {
            $existingBudget = Budget::visibleTo()->with(['items', 'workOrder'])->findOrFail($this->editingId);

            if (! $this->canManageBudget($existingBudget)) {
                $this->dispatch('notify', message: 'Akses ditolak: Anda tidak berhak mengubah catatan ini.');
                return;
            }

            $code = DB::transaction(function () use ($existingBudget, $cleanLimit) {
                $existingBudget->update([
                    'type' => $this->type,
                    'title' => $this->title,
                    'peminta_id' => $this->peminta_id,
                    'work_order_id' => $this->work_order_id ?: null,
                    'limit_amount' => $cleanLimit,
                    'notes' => $this->notes ?: null,
                ]);

                $keptIds = [];
                $totalSpent = 0;

                foreach ($this->items as $idx => $row) {
                    $cleanAmount = (int) $row['amount'];
                    $totalSpent += $cleanAmount;
                    $rowId = ! empty($row['id']) ? (int) $row['id'] : null;
                    $uploadedFile = $this->itemReceipts[$idx] ?? null;

                    if ($rowId) {
                        $itemModel = $existingBudget->items()->where('id', $rowId)->first();
                        if ($itemModel) {
                            $receiptPath = $itemModel->receipt_path;

                            if (! empty($row['remove_receipt']) && $receiptPath) {
                                $this->deleteReceiptFile($receiptPath);
                                $receiptPath = null;
                            }

                            if ($uploadedFile) {
                                $this->deleteReceiptFile($receiptPath);
                                $receiptPath = $uploadedFile->store('budget-receipts/' . date('Y/m'), 'public');
                            }

                            $itemModel->update([
                                'item_name' => $row['item_name'],
                                'amount' => $cleanAmount,
                                'note' => $row['note'] ?: null,
                                'receipt_path' => $receiptPath,
                            ]);
                            $keptIds[] = $itemModel->id;
                            continue;
                        }
                    }

                    $receiptPath = $uploadedFile
                        ? $uploadedFile->store('budget-receipts/' . date('Y/m'), 'public')
                        : null;

                    $created = $existingBudget->items()->create([
                        'item_name' => $row['item_name'],
                        'amount' => $cleanAmount,
                        'note' => $row['note'] ?: null,
                        'receipt_path' => $receiptPath,
                        'spent_at' => now(),
                    ]);
                    $keptIds[] = $created->id;
                }

                $removedItems = $existingBudget->items()->whereNotIn('id', $keptIds)->get();
                foreach ($removedItems as $removed) {
                    $this->deleteReceiptFile($removed->receipt_path);
                    $removed->delete();
                }

                $existingBudget->touch();
                $existingBudget->load(['peminta', 'workOrder']);

                if ($existingBudget->workOrder) {
                    $jenisLabel = $this->type === 'anggaran' ? 'Anggaran' : 'Pembelian Langsung';
                    $pemintaName = $existingBudget->peminta?->name ?? 'Tim';
                    $formattedTotal = 'Rp ' . number_format($totalSpent, 0, ',', '.');

                    $existingBudget->workOrder->logs()->create([
                        'user_id' => Auth::id(),
                        'action' => "Perbarui {$jenisLabel} [{$existingBudget->code}]: {$this->title} ({$formattedTotal})",
                        'note' => "Peminta: {$pemintaName} • Total {$existingBudget->items()->count()} item",
                    ]);
                }

                return $existingBudget->code;
            });

            $this->reset(['editingId', 'itemReceipts']);
            $this->dispatch('budget-form-saved');
            $this->dispatch('notify', message: "{$code} berhasil diperbarui.");
            return;
        }

        $code = DB::transaction(function () use ($cleanLimit) {
            $prefix = $this->type === 'anggaran' ? 'ANG-' . date('Y') . '-' : 'BL-' . date('Y') . '-';
            $lastCode = Budget::where('code', 'like', "{$prefix}%")->orderByDesc('id')->lockForUpdate()->value('code');
            $nextNum = $lastCode ? ((int) substr($lastCode, strlen($prefix))) + 1 : 1;

            do {
                $generatedCode = sprintf('%s%03d', $prefix, $nextNum++);
            } while (Budget::where('code', $generatedCode)->exists());

            $budget = Budget::create([
                'code' => $generatedCode,
                'type' => $this->type,
                'title' => $this->title,
                'peminta_id' => $this->peminta_id,
                'work_order_id' => $this->work_order_id ?: null,
                'limit_amount' => $cleanLimit,
                'notes' => $this->notes ?: null,
                'status' => 'approved',
                'user_id' => Auth::id(),
            ]);

            $totalSpent = 0;
            $itemSummaries = [];

            foreach ($this->items as $idx => $row) {
                $cleanAmount = (int) $row['amount'];
                $totalSpent += $cleanAmount;
                $itemSummaries[] = "{$row['item_name']} (Rp " . number_format($cleanAmount, 0, ',', '.') . ")";

                $uploadedFile = $this->itemReceipts[$idx] ?? null;
                $receiptPath = $uploadedFile
                    ? $uploadedFile->store('budget-receipts/' . date('Y/m'), 'public')
                    : null;

                $budget->items()->create([
                    'item_name' => $row['item_name'],
                    'amount' => $cleanAmount,
                    'note' => $row['note'] ?: null,
                    'receipt_path' => $receiptPath,
                    'spent_at' => now(),
                ]);
            }

            if ($budget->workOrder) {
                $jenisLabel = $this->type === 'anggaran' ? 'Anggaran' : 'Pembelian Langsung';
                $pemintaName = $budget->peminta?->name ?? 'Tim';
                $formattedTotal = 'Rp ' . number_format($totalSpent, 0, ',', '.');

                $budget->workOrder->logs()->create([
                    'user_id' => Auth::id(),
                    'action' => "{$jenisLabel} [{$generatedCode}]: {$this->title} ({$formattedTotal})",
                    'note' => "Peminta: {$pemintaName} • Rincian: " . implode(', ', $itemSummaries),
                ]);
            }

            return $generatedCode;
        });

        $this->reset(['itemReceipts']);
        $this->dispatch('budget-form-saved');
        $this->dispatch('notify', message: "{$code} berhasil disimpan.");
    }

    public function openDetail(int $id): void
    {
        $this->resetValidation();
        $this->reset([
            'newItemName', 'newItemAmount', 'newItemNote', 'newItemReceipt',
            'editingItemId', 'editItemName', 'editItemAmount', 'editItemNote',
            'editItemExistingReceipt', 'removeEditItemReceipt', 'editItemReceipt',
        ]);
        $this->detailItemResetKey++;
        $this->selectedBudget = Budget::visibleTo()->with(['peminta', 'workOrder', 'items'])->findOrFail($id);
        $this->showDetailModal = true;
    }

    public function addExpenseItem(): void
    {
        if (! $this->selectedBudget) {
            return;
        }

        if (! $this->canManageBudget($this->selectedBudget)) {
            $this->dispatch('notify', message: 'Akses ditolak: Anda tidak berhak menambah item pada catatan ini.');
            return;
        }

        $cleanAmount = (int) preg_replace('/[^0-9]/', '', (string) $this->newItemAmount);
        $this->newItemAmount = $cleanAmount;

        $this->validate([
            'newItemName' => 'required|string|max:200',
            'newItemAmount' => 'required|numeric|min:1',
            'newItemNote' => 'nullable|string|max:200',
            'newItemReceipt' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:5120',
        ], [
            'newItemName.required' => 'Nama item wajib diisi.',
            'newItemAmount.min' => 'Nominal item minimal Rp 1.',
            'newItemReceipt.mimes' => 'Bukti nota harus berupa gambar (JPG, PNG, WEBP) atau PDF.',
            'newItemReceipt.max' => 'Ukuran file nota maksimal 5 MB.',
        ]);

        $receiptPath = $this->newItemReceipt
            ? $this->newItemReceipt->store('budget-receipts/' . date('Y/m'), 'public')
            : null;

        $this->selectedBudget->items()->create([
            'item_name' => $this->newItemName,
            'amount' => $cleanAmount,
            'note' => $this->newItemNote ?: null,
            'receipt_path' => $receiptPath,
            'spent_at' => now(),
        ]);

        $this->selectedBudget->touch();

        if ($this->selectedBudget->workOrder) {
            $formattedAmount = 'Rp ' . number_format($cleanAmount, 0, ',', '.');
            $this->selectedBudget->workOrder->logs()->create([
                'user_id' => Auth::id(),
                'action' => "Pemakaian Dana [{$this->selectedBudget->code}]: {$this->newItemName} ({$formattedAmount})",
                'note' => $this->newItemNote ?: "Keperluan: {$this->selectedBudget->title}",
            ]);
        }

        $this->reset(['newItemName', 'newItemAmount', 'newItemNote', 'newItemReceipt']);
        $this->detailItemResetKey++;
        $this->selectedBudget->load('items');
        $this->dispatch('notify', message: 'Item berhasil ditambahkan.');
    }

    public function startEditItem(int $itemId): void
    {
        if (! $this->selectedBudget || ! $this->canManageBudget($this->selectedBudget)) {
            return;
        }

        $item = $this->selectedBudget->items->firstWhere('id', $itemId);
        if (! $item) {
            return;
        }

        $this->resetValidation(['editItemName', 'editItemAmount', 'editItemNote', 'editItemReceipt']);
        $this->editingItemId = $item->id;
        $this->editItemName = $item->item_name;
        $this->editItemAmount = (string) ((int) $item->amount);
        $this->editItemNote = (string) ($item->note ?? '');
        $this->editItemExistingReceipt = $item->receipt_path;
        $this->removeEditItemReceipt = false;
        $this->editItemReceipt = null;
        $this->editItemResetKey++;
    }

    public function cancelEditItem(): void
    {
        $this->resetValidation(['editItemName', 'editItemAmount', 'editItemNote', 'editItemReceipt']);
        $this->reset([
            'editingItemId', 'editItemName', 'editItemAmount', 'editItemNote',
            'editItemExistingReceipt', 'removeEditItemReceipt', 'editItemReceipt',
        ]);
    }

    public function updateExpenseItem(): void
    {
        if (! $this->selectedBudget || ! $this->editingItemId) {
            return;
        }

        if (! $this->canManageBudget($this->selectedBudget)) {
            $this->dispatch('notify', message: 'Akses ditolak: Anda tidak berhak mengubah item pada catatan ini.');
            return;
        }

        $cleanAmount = (int) preg_replace('/[^0-9]/', '', (string) $this->editItemAmount);
        $this->editItemAmount = $cleanAmount;

        $this->validate([
            'editItemName' => 'required|string|max:200',
            'editItemAmount' => 'required|numeric|min:1',
            'editItemNote' => 'nullable|string|max:200',
            'editItemReceipt' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:5120',
        ], [
            'editItemName.required' => 'Nama item wajib diisi.',
            'editItemAmount.min' => 'Nominal item minimal Rp 1.',
            'editItemReceipt.mimes' => 'Bukti nota harus berupa gambar (JPG, PNG, WEBP) atau PDF.',
            'editItemReceipt.max' => 'Ukuran file nota maksimal 5 MB.',
        ]);

        $item = $this->selectedBudget->items()->where('id', $this->editingItemId)->first();
        if (! $item) {
            $this->cancelEditItem();
            return;
        }

        $oldName = $item->item_name;
        $oldAmount = (int) $item->amount;
        $receiptPath = $item->receipt_path;

        if ($this->removeEditItemReceipt && $receiptPath) {
            $this->deleteReceiptFile($receiptPath);
            $receiptPath = null;
        }

        if ($this->editItemReceipt) {
            $this->deleteReceiptFile($receiptPath);
            $receiptPath = $this->editItemReceipt->store('budget-receipts/' . date('Y/m'), 'public');
        }

        $item->update([
            'item_name' => $this->editItemName,
            'amount' => $cleanAmount,
            'note' => $this->editItemNote ?: null,
            'receipt_path' => $receiptPath,
        ]);

        $this->selectedBudget->touch();

        if ($this->selectedBudget->workOrder) {
            $oldFormatted = 'Rp ' . number_format($oldAmount, 0, ',', '.');
            $newFormatted = 'Rp ' . number_format($cleanAmount, 0, ',', '.');
            $this->selectedBudget->workOrder->logs()->create([
                'user_id' => Auth::id(),
                'action' => "Ubah Item Dana [{$this->selectedBudget->code}]: {$this->editItemName} ({$newFormatted})",
                'note' => "Sebelumnya: {$oldName} ({$oldFormatted})",
            ]);
        }

        $this->cancelEditItem();
        $this->selectedBudget->load('items');
        $this->dispatch('notify', message: 'Item berhasil diperbarui.');
    }

    public function deleteExpenseItem(int $itemId): void
    {
        if (! $this->selectedBudget) {
            return;
        }

        if (! $this->canManageBudget($this->selectedBudget)) {
            $this->dispatch('notify', message: 'Akses ditolak: Anda tidak berhak menghapus item pada catatan ini.');
            return;
        }

        if ($this->selectedBudget->items()->count() <= 1) {
            $this->dispatch('notify', message: 'Minimal harus tersisa 1 item. Gunakan tombol Hapus catatan di bawah jika ingin menghapus seluruhnya.');
            return;
        }

        $item = $this->selectedBudget->items()->where('id', $itemId)->first();
        if (! $item) {
            return;
        }

        $itemName = $item->item_name;
        $itemAmount = (int) $item->amount;

        $this->deleteReceiptFile($item->receipt_path);
        $item->delete();
        $this->selectedBudget->touch();

        if ($this->editingItemId === $itemId) {
            $this->cancelEditItem();
        }

        if ($this->selectedBudget->workOrder) {
            $formattedAmount = 'Rp ' . number_format($itemAmount, 0, ',', '.');
            $this->selectedBudget->workOrder->logs()->create([
                'user_id' => Auth::id(),
                'action' => "Hapus Item Dana [{$this->selectedBudget->code}]: {$itemName} ({$formattedAmount})",
                'note' => "Keperluan: {$this->selectedBudget->title}",
            ]);
        }

        $this->selectedBudget->load('items');
        $this->dispatch('notify', message: "Item \"{$itemName}\" dihapus.");
    }

    public function confirmDeleteItem(int $itemId): void
    {
        if (! $this->selectedBudget) {
            return;
        }

        if (! $this->canManageBudget($this->selectedBudget)) {
            $this->dispatch('notify', message: 'Akses ditolak: Anda tidak berhak menghapus item pada catatan ini.');
            return;
        }

        $item = $this->selectedBudget->items()->findOrFail($itemId);

        $this->deletingItemId = $item->id;
        $this->deletingItemName = $item->item_name;
        $this->showDeleteItemModal = true;
    }

    public function executeDeleteItem(): void
    {
        if (! $this->deletingItemId) {
            return;
        }

        $itemId = $this->deletingItemId;
        $this->reset(['showDeleteItemModal', 'deletingItemId', 'deletingItemName']);

        $this->deleteExpenseItem($itemId);
    }

    public function confirmDelete(int $id): void
    {
        $budget = Budget::visibleTo()->findOrFail($id);

        if (! $this->canManageBudget($budget)) {
            $this->dispatch('notify', message: 'Akses ditolak: Anda tidak berhak menghapus catatan ini.');
            return;
        }

        $this->deletingId = $budget->id;
        $this->deletingCode = $budget->code;
        $this->deletingTitle = $budget->title;
        $this->showDetailModal = false;
        $this->showDeleteModal = true;
    }

    public function executeDelete(): void
    {
        if (! $this->deletingId) {
            return;
        }

        $budget = Budget::visibleTo()->with(['workOrder', 'items'])->find($this->deletingId);
        if (! $budget) {
            $this->reset(['showDeleteModal', 'deletingId', 'deletingCode', 'deletingTitle']);
            return;
        }

        if (! $this->canManageBudget($budget)) {
            $this->reset(['showDeleteModal', 'deletingId', 'deletingCode', 'deletingTitle']);
            $this->dispatch('notify', message: 'Akses ditolak: Anda tidak berhak menghapus catatan ini.');
            return;
        }

        $code = $budget->code;
        $title = $budget->title;
        $jenisLabel = $budget->type === 'anggaran' ? 'Anggaran' : 'Pembelian Langsung';
        $totalDeleted = (int) $budget->items->sum('amount');
        $receiptPaths = $budget->items->pluck('receipt_path')->filter()->all();

        DB::transaction(function () use ($budget, $code, $title, $jenisLabel, $totalDeleted) {
            if ($budget->workOrder) {
                $formattedTotal = 'Rp ' . number_format($totalDeleted, 0, ',', '.');
                $budget->workOrder->logs()->create([
                    'user_id' => Auth::id(),
                    'action' => "Hapus {$jenisLabel} [{$code}]: {$title} ({$formattedTotal})",
                    'note' => 'Catatan dana dihapus oleh ' . (Auth::user()?->name ?? 'pengguna'),
                ]);
            }

            $budget->delete();
        });

        foreach ($receiptPaths as $path) {
            $this->deleteReceiptFile($path);
        }

        $this->reset(['showDeleteModal', 'deletingId', 'deletingCode', 'deletingTitle']);
        $this->resetPage();
        $this->dispatch('notify', message: "{$code} dihapus.");
    }

    public function with(): array
    {
        $dateRange = $this->resolveDateRange();
        $isAdmin = $this->isAdminUser();
        $userId = Auth::id();
        $usedSubquery = 'COALESCE((SELECT SUM(amount) FROM budget_items WHERE budget_items.budget_id = budgets.id), 0)';

        $budgets = $this->buildFilteredBudgetQuery(true)
            ->with(['peminta', 'workOrder', 'items'])
            ->latest()
            ->paginate(9);

        $summaryBase = fn () => Budget::visibleTo()
            ->when($dateRange, fn (Builder $q) => $q->whereBetween('budgets.created_at', $dateRange))
            ->when($this->filterPemintaId, fn (Builder $q) => $q->where('budgets.peminta_id', $this->filterPemintaId))
            ->when($this->filterWorkOrderId, fn (Builder $q) => $q->where('budgets.work_order_id', $this->filterWorkOrderId));

        $totalLimit = (int) $summaryBase()
            ->where('type', 'anggaran')
            ->sum('limit_amount');

        $totalUsedAnggaran = (int) DB::table('budget_items')
            ->join('budgets', 'budget_items.budget_id', '=', 'budgets.id')
            ->where('budgets.type', 'anggaran')
            ->when(! $isAdmin, fn ($q) => $q->where('budgets.user_id', $userId))
            ->when($dateRange, fn ($q) => $q->whereBetween('budgets.created_at', $dateRange))
            ->when($this->filterPemintaId, fn ($q) => $q->where('budgets.peminta_id', $this->filterPemintaId))
            ->when($this->filterWorkOrderId, fn ($q) => $q->where('budgets.work_order_id', $this->filterWorkOrderId))
            ->sum('budget_items.amount');

        $totalDirectPurchase = (int) DB::table('budget_items')
            ->join('budgets', 'budget_items.budget_id', '=', 'budgets.id')
            ->where('budgets.type', 'pembelian_langsung')
            ->when(! $isAdmin, fn ($q) => $q->where('budgets.user_id', $userId))
            ->when($dateRange, fn ($q) => $q->whereBetween('budgets.created_at', $dateRange))
            ->when($this->filterPemintaId, fn ($q) => $q->where('budgets.peminta_id', $this->filterPemintaId))
            ->when($this->filterWorkOrderId, fn ($q) => $q->where('budgets.work_order_id', $this->filterWorkOrderId))
            ->sum('budget_items.amount');

        // Hitung status pagu untuk tombol filter cepat
        $paguCounts = $summaryBase()
            ->where('type', 'anggaran')
            ->selectRaw("
                SUM(CASE WHEN {$usedSubquery} < (limit_amount * 0.8) THEN 1 ELSE 0 END) as safe_count,
                SUM(CASE WHEN {$usedSubquery} >= (limit_amount * 0.8) AND {$usedSubquery} <= limit_amount THEN 1 ELSE 0 END) as warning_count,
                SUM(CASE WHEN {$usedSubquery} > limit_amount THEN 1 ELSE 0 END) as over_count
            ")
            ->first();

        $safeBudgetCount = (int) ($paguCounts->safe_count ?? 0);
        $warningBudgetCount = (int) ($paguCounts->warning_count ?? 0);
        $overBudgetCount = (int) ($paguCounts->over_count ?? 0);

        // Rekap Serapan Biaya per Proyek R&D (mengikuti filter periode & peminta)
        $projectRecapList = Budget::visibleTo()
            ->with(['workOrder', 'items'])
            ->when($dateRange, fn (Builder $q) => $q->whereBetween('budgets.created_at', $dateRange))
            ->when($this->filterPemintaId, fn (Builder $q) => $q->where('budgets.peminta_id', $this->filterPemintaId))
            ->get()
            ->groupBy(fn ($b) => $b->work_order_id ?? 0)
            ->map(function ($group, $woId) {
                $wo = $group->first()->workOrder;
                $limit = (int) $group->where('type', 'anggaran')->sum('limit_amount');
                $usedAnggaran = (int) $group->where('type', 'anggaran')->sum(fn ($b) => $b->items->sum('amount'));
                $usedDirect = (int) $group->where('type', 'pembelian_langsung')->sum(fn ($b) => $b->items->sum('amount'));
                $totalSpent = $usedAnggaran + $usedDirect;
                $missingReceipts = $group->sum(fn ($b) => $b->items->filter(fn ($i) => empty($i->receipt_path))->count());

                return [
                    'work_order_id' => (int) $woId ?: null,
                    'ticket_code' => $wo?->ticket_code ?? 'UMUM',
                    'product_name' => $wo?->product_name ?? 'Operasional / Non-Proyek R&D',
                    'record_count' => $group->count(),
                    'limit' => $limit,
                    'used_anggaran' => $usedAnggaran,
                    'used_direct' => $usedDirect,
                    'total_spent' => $totalSpent,
                    'sisa' => $limit - $usedAnggaran,
                    'missing_receipts' => $missingReceipts,
                ];
            })
            ->sortByDesc('total_spent')
            ->values();

        $karyawanOptions = Karyawan::orderBy('name')
            ->get()
            ->map(fn ($k) => [
                'id' => $k->id,
                'inisial' => $k->inisial,
                'name' => $k->name,
                'label' => "{$k->name} ({$k->inisial})",
            ])
            ->values();

        $workOrderOptions = WorkOrder::visibleTo()
            ->latest()
            ->take(100)
            ->get()
            ->map(fn ($wo) => [
                'id' => $wo->id,
                'code' => $wo->ticket_code,
                'name' => $wo->product_name,
                'label' => "{$wo->ticket_code} — {$wo->product_name}",
            ])
            ->values();

        return [
            'budgets' => $budgets,
            'karyawanOptions' => $karyawanOptions,
            'workOrderOptions' => $workOrderOptions,
            'totalLimit' => $totalLimit,
            'totalUsedAnggaran' => $totalUsedAnggaran,
            'totalRemaining' => $totalLimit - $totalUsedAnggaran,
            'totalDirectPurchase' => $totalDirectPurchase,
            'safeBudgetCount' => $safeBudgetCount,
            'warningBudgetCount' => $warningBudgetCount,
            'overBudgetCount' => $overBudgetCount,
            'projectRecapList' => $projectRecapList,
        ];
    }
};
?>

<div
    x-data="{
        lightboxOpen: false,
        lightboxUrl: '',
        lightboxTitle: '',
        openForm(type) {
            $dispatch('budget-form-open');
            $wire.openCreateModal(type);
        },
        openLightbox(url, title = 'Bukti Nota') {
            this.lightboxUrl = url;
            this.lightboxTitle = title;
            this.lightboxOpen = true;
        },
        closeLightbox() {
            this.lightboxOpen = false;
            setTimeout(() => { this.lightboxUrl = ''; }, 180);
        }
    }"
    @open-receipt-lightbox.window="openLightbox($event.detail.url, $event.detail.title)"
    class="p-4 sm:p-6 max-w-7xl mx-auto space-y-5"
>
    <!-- Hero Banner -->
    <div class="relative rounded-2xl bg-gradient-to-br from-[#13201B] via-[#1B2E26] to-[#233B31] text-white px-5 sm:px-6 py-5 overflow-hidden shadow-md border border-[#C89B54]/20 animate-card">
        <div class="absolute -top-16 -right-12 w-72 h-72 rounded-full bg-[#C89B54]/35 blur-3xl pointer-events-none animate-glow"></div>
        <div class="absolute inset-0 opacity-15 pointer-events-none" style="background-image: radial-gradient(#C89B54 1px, transparent 1px); background-size: 18px 18px;"></div>

        <div class="relative z-10 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
            <div>
                <span class="inline-flex items-center gap-2 px-2.5 py-0.5 rounded-full bg-white/10 border border-white/10 text-[10px] font-mono uppercase tracking-widest text-[#E5C185] font-semibold">
                    <span class="w-1.5 h-1.5 rounded-full bg-[#C89B54]"></span>
                    Keuangan R&amp;D
                </span>
                <h1 class="text-lg sm:text-xl font-extrabold tracking-tight text-white mt-1">Anggaran &amp; Pembelian Langsung</h1>
            </div>

            <div class="flex flex-wrap items-center gap-2.5">
                <button type="button" @click="openForm('pembelian_langsung')" class="h-10 px-4 rounded-xl bg-white/10 hover:bg-white/20 border border-white/20 text-white text-xs font-bold flex items-center gap-2 transition active:scale-95 hover:-translate-y-0.5 cursor-pointer">
                    <span class="text-[#C89B54] font-extrabold">+</span>
                    <span>Pembelian Langsung</span>
                </button>
                <button type="button" @click="openForm('anggaran')" class="h-10 px-4 rounded-xl bg-[#9EE2C4] hover:bg-[#b0ebd1] text-[#11241C] text-xs font-extrabold flex items-center gap-2 transition active:scale-95 hover:-translate-y-0.5 shadow-lg shadow-black/20 cursor-pointer">
                    <span>+ Anggaran</span>
                </button>
            </div>
        </div>
    </div>

    <!-- Ringkasan Dana -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5 sm:gap-4">
        <div class="bg-white border border-stone-200/90 rounded-2xl p-4 sm:p-5 flex items-start justify-between gap-3 shadow-2xs animate-card card-hover">
            <div class="min-w-0">
                <span class="text-xs font-semibold text-stone-500 block">Total Anggaran</span>
                <p
                    title="Rp {{ number_format($totalLimit, 0, ',', '.') }}"
                    class="text-lg sm:text-xl xl:text-[22px] font-extrabold tracking-tight text-stone-900 mt-2 truncate"
                >
                    Rp {{ number_format($totalLimit, 0, ',', '.') }}
                </p>
            </div>
            <div class="w-10 h-10 rounded-xl bg-stone-100 text-stone-700 flex items-center justify-center shrink-0">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v12m-3-2.818.879.659c1.171.879 3.07.879 4.242 0 1.172-.879 1.172-2.303 0-3.182C13.536 12.219 12.768 12 12 12c-.725 0-1.45-.22-2.003-.659-1.106-.879-1.106-2.303 0-3.182s2.9-.879 4.006 0l.415.33M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                </svg>
            </div>
        </div>

        <div class="bg-white border border-stone-200/90 rounded-2xl p-4 sm:p-5 flex items-start justify-between gap-3 shadow-2xs animate-card delay-75 card-hover">
            <div class="min-w-0">
                <span class="text-xs font-semibold text-stone-500 block">Terpakai</span>
                <p
                    title="Rp {{ number_format($totalUsedAnggaran, 0, ',', '.') }}"
                    class="text-lg sm:text-xl xl:text-[22px] font-extrabold tracking-tight text-amber-700 mt-2 truncate"
                >
                    Rp {{ number_format($totalUsedAnggaran, 0, ',', '.') }}
                </p>
            </div>
            <div class="w-10 h-10 rounded-xl bg-amber-500/15 text-amber-700 flex items-center justify-center shrink-0">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18 9 11.25l4.306 4.306a11.95 11.95 0 0 1 5.814-5.518l2.74-1.22m0 0-5.94-2.281m5.94 2.28-2.28 5.941" />
                </svg>
            </div>
        </div>

        <div class="bg-white border border-stone-200/90 rounded-2xl p-4 sm:p-5 flex items-start justify-between gap-3 shadow-2xs animate-card delay-150 card-hover">
            <div class="min-w-0">
                <span class="text-xs font-semibold text-stone-500 block">{{ $totalRemaining < 0 ? 'Total Defisit' : 'Sisa Anggaran' }}</span>
                <p
                    title="{{ $totalRemaining < 0 ? '-' : '' }}Rp {{ number_format(abs($totalRemaining), 0, ',', '.') }}"
                    class="text-lg sm:text-xl xl:text-[22px] font-extrabold tracking-tight {{ $totalRemaining < 0 ? 'text-red-600' : 'text-emerald-700' }} mt-2 truncate"
                >
                    {{ $totalRemaining < 0 ? '-' : '' }}Rp {{ number_format(abs($totalRemaining), 0, ',', '.') }}
                </p>
            </div>
            <div class="w-10 h-10 rounded-xl {{ $totalRemaining < 0 ? 'bg-red-500/15 text-red-600' : 'bg-emerald-500/15 text-emerald-700' }} flex items-center justify-center shrink-0">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18 9 11.25l4.306 4.306a11.95 11.95 0 0 1 5.814-5.518l2.74-1.22m0 0-5.94-2.281m5.94 2.28-2.28 5.941" />
                </svg>
            </div>
        </div>

        <div class="relative overflow-hidden bg-[#172620] text-white border border-transparent rounded-2xl p-4 sm:p-5 flex items-start justify-between gap-3 shadow-xs animate-card delay-225 card-hover">
            <div class="absolute -top-8 -right-8 w-24 h-24 rounded-full bg-[#C89B54]/25 blur-2xl pointer-events-none animate-glow"></div>
            <div class="relative z-10 min-w-0">
                <span class="text-xs font-medium text-[#A8B5AF] block">Pembelian Langsung</span>
                <p
                    title="Rp {{ number_format($totalDirectPurchase, 0, ',', '.') }}"
                    class="text-lg sm:text-xl xl:text-[22px] font-extrabold tracking-tight text-[#9EE2C4] mt-2 truncate"
                >
                    Rp {{ number_format($totalDirectPurchase, 0, ',', '.') }}
                </p>
            </div>
            <div class="relative z-10 w-10 h-10 rounded-xl bg-white/10 text-white flex items-center justify-center shrink-0">
                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 3h1.386c.51 0 .955.343 1.087.835l.383 1.437M7.5 14.25a3 3 0 0 0-3 3h15.75m-12.75-3h11.218c1.121-2.3 2.1-4.684 2.924-7.138a60.114 60.114 0 0 0-16.536-1.84M7.5 14.25 5.106 5.272M6 20.25a.75.75 0 1 1-1.5 0 .75.75 0 0 1 1.5 0Zm12.75 0a.75.75 0 1 1-1.5 0 .75.75 0 0 1 1.5 0Z" />
                </svg>
            </div>
        </div>
    </div>

    <!-- Panel Rekap Serapan Biaya per Proyek R&D (Collapsible untuk Audit Cepat) -->
    @if ($projectRecapList->isNotEmpty())
        <div class="bg-white border border-stone-200/90 rounded-2xl shadow-2xs overflow-hidden animate-card delay-150">
            <button
                type="button"
                wire:click="$toggle('showProjectRecap')"
                class="w-full px-5 py-3.5 flex items-center justify-between gap-3 text-left hover:bg-stone-50/80 transition cursor-pointer"
            >
                <div class="flex items-center gap-2.5 min-w-0">
                    <span class="w-7 h-7 rounded-lg bg-[#172620] text-[#E5C185] flex items-center justify-center shrink-0">
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 0 1 3 19.875v-6.75ZM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V8.625ZM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V4.125Z" />
                        </svg>
                    </span>
                    <div class="min-w-0">
                        <span class="text-xs sm:text-sm font-extrabold text-stone-900 block">
                            Rekap Serapan Biaya per Proyek R&amp;D
                        </span>
                        <span class="text-[11px] text-stone-500 block truncate">
                            Ringkasan total realisasi dana &amp; status kelengkapan nota untuk {{ $projectRecapList->count() }} kelompok proyek/keperluan
                        </span>
                    </div>
                </div>

                <div class="flex items-center gap-2 shrink-0">
                    <span class="hidden sm:inline-flex px-2.5 py-1 rounded-lg bg-stone-100 font-mono text-[11px] font-bold text-stone-700">
                        {{ $showProjectRecap ? 'Sembunyikan' : 'Lihat Rekap' }}
                    </span>
                    <svg class="w-4 h-4 text-stone-400 transition-transform duration-200 {{ $showProjectRecap ? 'rotate-180' : '' }}" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                    </svg>
                </div>
            </button>

            @if ($showProjectRecap)
                <div class="border-t border-stone-100 overflow-x-auto">
                    <table class="w-full text-left border-collapse text-xs">
                        <thead>
                            <tr class="bg-stone-50/90 border-b border-stone-200/80 text-[10px] font-mono uppercase tracking-wider text-stone-500">
                                <th class="py-2.5 px-4 font-bold">Proyek R&amp;D</th>
                                <th class="py-2.5 px-3 font-bold text-right">Pagu Anggaran</th>
                                <th class="py-2.5 px-3 font-bold text-right">Serapan Anggaran</th>
                                <th class="py-2.5 px-3 font-bold text-right">Beli Langsung</th>
                                <th class="py-2.5 px-3 font-bold text-right">Total Biaya</th>
                                <th class="py-2.5 px-3 font-bold text-center">Audit Nota</th>
                                <th class="py-2.5 px-4 font-bold text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-stone-100">
                            @foreach ($projectRecapList as $recap)
                                <tr class="hover:bg-stone-50/70 transition {{ $recap['work_order_id'] && $filterWorkOrderId === $recap['work_order_id'] ? 'bg-amber-50/40' : '' }}">
                                    <td class="py-2.5 px-4">
                                        <div class="flex items-center gap-2 min-w-0">
                                            <span class="font-mono text-[10px] font-bold px-1.5 py-0.5 rounded {{ $recap['work_order_id'] ? 'bg-amber-50 text-[#9A6F26] border border-amber-200/70' : 'bg-stone-100 text-stone-600' }} shrink-0">
                                                {{ $recap['ticket_code'] }}
                                            </span>
                                            <span class="font-bold text-stone-900 truncate max-w-[240px]">{{ $recap['product_name'] }}</span>
                                            <span class="text-[10px] text-stone-400 shrink-0">({{ $recap['record_count'] }} cat.)</span>
                                        </div>
                                    </td>
                                    <td class="py-2.5 px-3 text-right font-mono text-stone-600">
                                        {{ $recap['limit'] > 0 ? 'Rp ' . number_format($recap['limit'], 0, ',', '.') : '—' }}
                                    </td>
                                    <td class="py-2.5 px-3 text-right font-mono font-semibold {{ $recap['limit'] > 0 && $recap['sisa'] < 0 ? 'text-red-600' : 'text-amber-700' }}">
                                        {{ $recap['used_anggaran'] > 0 ? 'Rp ' . number_format($recap['used_anggaran'], 0, ',', '.') : '—' }}
                                    </td>
                                    <td class="py-2.5 px-3 text-right font-mono text-sky-800">
                                        {{ $recap['used_direct'] > 0 ? 'Rp ' . number_format($recap['used_direct'], 0, ',', '.') : '—' }}
                                    </td>
                                    <td class="py-2.5 px-3 text-right font-mono font-extrabold text-stone-900">
                                        Rp {{ number_format($recap['total_spent'], 0, ',', '.') }}
                                    </td>
                                    <td class="py-2.5 px-3 text-center">
                                        @if ($recap['missing_receipts'] > 0)
                                            <span class="inline-flex items-center px-2 py-0.5 rounded-md bg-amber-50 border border-amber-200 text-[10px] font-bold text-amber-800">
                                                {{ $recap['missing_receipts'] }} item tanpa nota
                                            </span>
                                        @else
                                            <span class="inline-flex items-center px-2 py-0.5 rounded-md bg-emerald-50 border border-emerald-200 text-[10px] font-bold text-emerald-700">
                                                Nota Lengkap
                                            </span>
                                        @endif
                                    </td>
                                    <td class="py-2.5 px-4 text-right">
                                        @if ($recap['work_order_id'])
                                            <button
                                                type="button"
                                                wire:click="filterByWorkOrder({{ $recap['work_order_id'] }})"
                                                class="px-2.5 py-1 rounded-lg border text-[10px] font-bold transition cursor-pointer {{ $filterWorkOrderId === $recap['work_order_id'] ? 'bg-[#172620] border-[#172620] text-white' : 'bg-white border-stone-200 text-stone-700 hover:border-[#172620]' }}"
                                            >
                                                {{ $filterWorkOrderId === $recap['work_order_id'] ? 'Aktif' : 'Filter' }}
                                            </button>
                                        @else
                                            <span class="text-[10px] text-stone-400">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endif

    <!-- Baris Filter & Pencarian -->
    <div class="space-y-2.5 animate-card delay-150">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
            <!-- Kiri: Tab Jenis + Filter Status Pagu (Aman, Mendekati Limit, Over-Budget) -->
            <div class="flex flex-wrap items-center gap-2">
                <div class="inline-flex p-0.5 rounded-xl bg-stone-200/70 border border-stone-200 overflow-x-auto max-w-full">
                    <button type="button" wire:click="setTab('all')" class="px-3 py-1.5 rounded-lg text-xs font-bold transition cursor-pointer whitespace-nowrap {{ $activeTab === 'all' ? 'bg-white text-[#172620] shadow-2xs' : 'text-stone-600 hover:text-stone-900' }}">Semua</button>
                    <button type="button" wire:click="setTab('anggaran')" class="px-3 py-1.5 rounded-lg text-xs font-bold transition cursor-pointer whitespace-nowrap {{ $activeTab === 'anggaran' ? 'bg-white text-[#172620] shadow-2xs' : 'text-stone-600 hover:text-stone-900' }}">Anggaran</button>
                    <button type="button" wire:click="setTab('pembelian_langsung')" class="px-3 py-1.5 rounded-lg text-xs font-bold transition cursor-pointer whitespace-nowrap {{ $activeTab === 'pembelian_langsung' ? 'bg-white text-[#172620] shadow-2xs' : 'text-stone-600 hover:text-stone-900' }}">Pembelian Langsung</button>
                </div>

                <!-- Filter Status Pagu: Aman | Mendekati Limit | Over-Budget -->
                <div class="flex flex-wrap items-center gap-1.5">
                    <button
                        type="button"
                        wire:click="setPaguStatus('safe')"
                        class="h-8.5 px-2.5 rounded-xl border text-xs font-bold inline-flex items-center gap-1.5 transition cursor-pointer {{ $paguStatus === 'safe' ? 'bg-emerald-700 border-emerald-700 text-white shadow-2xs' : 'bg-white border-stone-200 text-stone-600 hover:border-emerald-300 hover:text-emerald-800' }}"
                        title="Anggaran dengan pemakaian di bawah 80% pagu"
                    >
                        <span class="w-1.5 h-1.5 rounded-full {{ $paguStatus === 'safe' ? 'bg-white' : 'bg-emerald-500' }}"></span>
                        <span>Aman</span>
                        <span class="px-1.5 py-0.2 rounded-md font-mono text-[10px] {{ $paguStatus === 'safe' ? 'bg-white/20 text-white' : 'bg-emerald-50 text-emerald-800' }}">{{ $safeBudgetCount }}</span>
                    </button>

                    <button
                        type="button"
                        wire:click="setPaguStatus('warning')"
                        class="h-8.5 px-2.5 rounded-xl border text-xs font-bold inline-flex items-center gap-1.5 transition cursor-pointer {{ $paguStatus === 'warning' ? 'bg-amber-600 border-amber-600 text-white shadow-2xs' : 'bg-white border-stone-200 text-stone-600 hover:border-amber-300 hover:text-amber-800' }}"
                        title="Anggaran dengan pemakaian 80% sampai 100% pagu"
                    >
                        <span class="w-1.5 h-1.5 rounded-full {{ $paguStatus === 'warning' ? 'bg-white' : 'bg-amber-500' }}"></span>
                        <span>Mendekati Limit</span>
                        <span class="px-1.5 py-0.2 rounded-md font-mono text-[10px] {{ $paguStatus === 'warning' ? 'bg-white/20 text-white' : 'bg-amber-50 text-amber-800' }}">{{ $warningBudgetCount }}</span>
                    </button>

                    <button
                        type="button"
                        wire:click="setPaguStatus('over')"
                        class="h-8.5 px-2.5 rounded-xl border text-xs font-bold inline-flex items-center gap-1.5 transition cursor-pointer {{ $paguStatus === 'over' ? 'bg-red-600 border-red-600 text-white shadow-2xs' : 'bg-white border-stone-200 text-stone-600 hover:border-red-300 hover:text-red-700' }}"
                        title="Anggaran yang pemakaiannya melebihi pagu"
                    >
                        <span class="w-1.5 h-1.5 rounded-full {{ $paguStatus === 'over' ? 'bg-white' : 'bg-red-500' }}"></span>
                        <span>Over-Budget</span>
                        <span class="px-1.5 py-0.2 rounded-md font-mono text-[10px] {{ $paguStatus === 'over' ? 'bg-white/20 text-white' : 'bg-red-50 text-red-700' }}">{{ $overBudgetCount }}</span>
                    </button>
                </div>
            </div>

            <!-- Kanan: Pencarian & Export CSV -->
            <div class="flex flex-wrap sm:flex-nowrap items-center gap-2">
                <div class="relative flex-1 sm:w-64">
                    <svg class="w-3.5 h-3.5 text-stone-400 absolute left-3 top-1/2 -translate-y-1/2" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                    </svg>
                    <input wire:model.live.debounce.300ms="search" type="text" placeholder="Cari keperluan, item belanja, nota..." class="w-full h-9 pl-9 pr-3 rounded-xl border border-stone-200 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 focus:border-[#172620] outline-none transition-colors">
                </div>

                <button
                    type="button"
                    wire:click="exportCsv"
                    wire:loading.attr="disabled"
                    wire:target="exportCsv"
                    class="h-9 px-3.5 rounded-xl bg-white hover:bg-emerald-50 border border-stone-200 hover:border-emerald-300 text-xs font-bold text-stone-700 hover:text-emerald-800 inline-flex items-center gap-1.5 transition active:scale-95 cursor-pointer shrink-0 disabled:opacity-60"
                    title="Unduh rekap Excel/CSV sesuai filter aktif"
                >
                    <svg class="w-3.5 h-3.5 text-emerald-700" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3" />
                    </svg>
                    <span wire:loading.remove wire:target="exportCsv">Export CSV</span>
                    <span wire:loading wire:target="exportCsv">Menyiapkan...</span>
                </button>
            </div>
        </div>

        <!-- Baris Filter Lanjutan: Periode, Audit Nota, Peminta, Tugas R&D -->
        <div class="flex flex-wrap items-center gap-2">
            <select
                wire:model.live="periodFilter"
                class="h-8.5 px-3 rounded-xl border border-stone-200 bg-white text-xs font-semibold text-stone-700 focus:border-[#172620] outline-none transition-colors cursor-pointer"
            >
                <option value="all">Semua Periode</option>
                <option value="this_month">Bulan Ini</option>
                <option value="last_month">Bulan Lalu</option>
                <option value="this_year">Tahun Ini</option>
                <option value="custom">Pilih Bulan...</option>
            </select>

            @if ($periodFilter === 'custom')
                <input
                    wire:model.live="customMonth"
                    type="month"
                    class="h-8.5 px-2.5 rounded-xl border border-stone-200 bg-white font-mono text-xs font-semibold text-stone-700 focus:border-[#172620] outline-none transition-colors"
                >
            @endif

            <!-- Filter Audit Nota -->
            <select
                wire:model.live="receiptFilter"
                class="h-8.5 px-3 rounded-xl border {{ $receiptFilter !== 'all' ? 'border-emerald-700 bg-emerald-50/50 text-emerald-950' : 'border-stone-200 bg-white text-stone-700' }} text-xs font-semibold focus:border-[#172620] outline-none transition-colors cursor-pointer"
            >
                <option value="all">Semua Status Nota</option>
                <option value="with_receipt">Ada Lampiran Nota</option>
                <option value="missing_receipt">Belum Ada Nota</option>
            </select>

            <!-- Filter Peminta -->
            <div
                x-data="{
                    open: false,
                    search: '',
                    top: 0,
                    left: 0,
                    selectedId: @entangle('filterPemintaId').live,
                    options: @js($karyawanOptions),
                    get selectedItem() {
                        return this.options.find(o => Number(o.id) === Number(this.selectedId)) || null;
                    },
                    get filtered() {
                        const q = this.search.trim().toLowerCase();
                        if (!q) return this.options;
                        return this.options.filter(o => o.name.toLowerCase().includes(q) || o.inisial.toLowerCase().includes(q));
                    },
                    toggle() {
                        this.open = !this.open;
                        if (this.open) {
                            this.updatePos();
                            this.$nextTick(() => this.$refs.filterPemintaInput?.focus());
                        }
                    },
                    updatePos() {
                        const rect = this.$refs.triggerBtn.getBoundingClientRect();
                        const dropdownWidth = 256;
                        this.top = rect.bottom + 6;
                        this.left = Math.min(rect.left, window.innerWidth - dropdownWidth - 12);
                    },
                    choose(id) {
                        this.selectedId = id;
                        this.search = '';
                        this.open = false;
                    }
                }"
                @scroll.window="if (open) updatePos()"
                @resize.window="if (open) updatePos()"
            >
                <button
                    x-ref="triggerBtn"
                    type="button"
                    @click="toggle()"
                    class="h-8.5 px-3 rounded-xl border text-xs font-semibold inline-flex items-center justify-between gap-2 min-w-[165px] max-w-[230px] transition-colors cursor-pointer"
                    :class="selectedItem ? 'border-[#172620] bg-[#172620]/5 text-[#172620]' : 'border-stone-200 bg-white text-stone-700 hover:border-stone-300'"
                >
                    <template x-if="selectedItem">
                        <span class="flex items-center gap-1.5 min-w-0">
                            <span class="px-1 py-0.2 rounded bg-[#172620]/10 font-mono text-[10px] font-bold text-[#172620] shrink-0" x-text="selectedItem.inisial"></span>
                            <span class="truncate" x-text="selectedItem.name"></span>
                        </span>
                    </template>
                    <template x-if="!selectedItem">
                        <span class="truncate">Semua Peminta</span>
                    </template>
                    <svg class="w-3.5 h-3.5 text-stone-400 shrink-0 transition-transform duration-200" :class="open ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                    </svg>
                </button>

                <template x-teleport="body">
                    <div
                        x-show="open"
                        @click.outside="open = false"
                        x-transition.opacity.duration.150ms
                        :style="`position: fixed; top: ${top}px; left: ${left}px;`"
                        class="w-64 bg-white border border-stone-200 rounded-2xl shadow-2xl z-[9999] overflow-hidden"
                    >
                        <div class="p-2 border-b border-stone-100 bg-stone-50">
                            <div class="relative">
                                <svg class="w-3.5 h-3.5 text-stone-400 absolute left-2.5 top-1/2 -translate-y-1/2" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                                </svg>
                                <input
                                    x-ref="filterPemintaInput"
                                    x-model="search"
                                    type="text"
                                    placeholder="Cari nama atau inisial..."
                                    class="w-full h-8 pl-8 pr-2.5 rounded-lg border border-stone-200 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 focus:border-[#172620] outline-none"
                                >
                            </div>
                        </div>
                        <ul class="max-h-52 overflow-y-auto divide-y divide-stone-50 text-xs">
                            <li>
                                <button
                                    type="button"
                                    @click="choose(null)"
                                    class="w-full px-3 py-2 text-left flex items-center justify-between hover:bg-stone-100/80 transition cursor-pointer"
                                    :class="!selectedId ? 'bg-[#172620]/8 text-[#172620] font-bold' : 'text-stone-600'"
                                >
                                    <span>Semua Peminta</span>
                                    <span x-show="!selectedId" class="font-bold">&#10003;</span>
                                </button>
                            </li>
                            <template x-for="opt in filtered" :key="opt.id">
                                <li>
                                    <button
                                        type="button"
                                        @click="choose(opt.id)"
                                        class="w-full px-3 py-2 text-left flex items-center justify-between gap-2 hover:bg-stone-100/80 transition cursor-pointer"
                                        :class="Number(selectedId) === Number(opt.id) ? 'bg-[#172620]/8 text-[#172620] font-bold' : 'text-stone-700'"
                                    >
                                        <div class="flex items-center gap-2 min-w-0">
                                            <span class="px-1.5 py-0.5 rounded bg-stone-100 font-mono text-[10px] font-bold text-stone-700 shrink-0" x-text="opt.inisial"></span>
                                            <span class="truncate" x-text="opt.name"></span>
                                        </div>
                                        <span x-show="Number(selectedId) === Number(opt.id)" class="font-bold shrink-0">&#10003;</span>
                                    </button>
                                </li>
                            </template>
                            <li x-show="filtered.length === 0" class="px-3 py-4 text-center text-stone-400">
                                Karyawan tidak ditemukan
                            </li>
                        </ul>
                    </div>
                </template>
            </div>

            <!-- Filter Pekerjaan R&D -->
            <div
                x-data="{
                    open: false,
                    search: '',
                    top: 0,
                    left: 0,
                    selectedId: @entangle('filterWorkOrderId').live,
                    options: @js($workOrderOptions),
                    get selectedItem() {
                        return this.options.find(o => Number(o.id) === Number(this.selectedId)) || null;
                    },
                    get filtered() {
                        const q = this.search.trim().toLowerCase();
                        if (!q) return this.options;
                        return this.options.filter(o => o.code.toLowerCase().includes(q) || o.name.toLowerCase().includes(q));
                    },
                    toggle() {
                        this.open = !this.open;
                        if (this.open) {
                            this.updatePos();
                            this.$nextTick(() => this.$refs.filterWoInput?.focus());
                        }
                    },
                    updatePos() {
                        const rect = this.$refs.triggerBtn.getBoundingClientRect();
                        const dropdownWidth = 288;
                        this.top = rect.bottom + 6;
                        this.left = Math.max(12, Math.min(rect.left, window.innerWidth - dropdownWidth - 12));
                    },
                    choose(id) {
                        this.selectedId = id;
                        this.search = '';
                        this.open = false;
                    }
                }"
                @scroll.window="if (open) updatePos()"
                @resize.window="if (open) updatePos()"
            >
                <button
                    x-ref="triggerBtn"
                    type="button"
                    @click="toggle()"
                    class="h-8.5 px-3 rounded-xl border text-xs font-semibold inline-flex items-center justify-between gap-2 min-w-[180px] max-w-[270px] transition-colors cursor-pointer"
                    :class="selectedItem ? 'border-[#9A6F26] bg-amber-50/70 text-amber-950' : 'border-stone-200 bg-white text-stone-700 hover:border-stone-300'"
                >
                    <template x-if="selectedItem">
                        <span class="flex items-center gap-1.5 min-w-0">
                            <span class="font-mono text-[10px] font-bold text-[#9A6F26] shrink-0" x-text="selectedItem.code"></span>
                            <span class="truncate" x-text="selectedItem.name"></span>
                        </span>
                    </template>
                    <template x-if="!selectedItem">
                        <span class="truncate">Semua Tugas R&amp;D</span>
                    </template>
                    <svg class="w-3.5 h-3.5 text-stone-400 shrink-0 transition-transform duration-200" :class="open ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                    </svg>
                </button>

                <template x-teleport="body">
                    <div
                        x-show="open"
                        @click.outside="open = false"
                        x-transition.opacity.duration.150ms
                        :style="`position: fixed; top: ${top}px; left: ${left}px;`"
                        class="w-72 bg-white border border-stone-200 rounded-2xl shadow-2xl z-[9999] overflow-hidden"
                    >
                        <div class="p-2 border-b border-stone-100 bg-stone-50">
                            <div class="relative">
                                <svg class="w-3.5 h-3.5 text-stone-400 absolute left-2.5 top-1/2 -translate-y-1/2" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                                </svg>
                                <input
                                    x-ref="filterWoInput"
                                    x-model="search"
                                    type="text"
                                    placeholder="Cari kode tiket atau nama tugas..."
                                    class="w-full h-8 pl-8 pr-2.5 rounded-lg border border-stone-200 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 focus:border-[#172620] outline-none"
                                >
                            </div>
                        </div>
                        <ul class="max-h-52 overflow-y-auto divide-y divide-stone-50 text-xs">
                            <li>
                                <button
                                    type="button"
                                    @click="choose(null)"
                                    class="w-full px-3 py-2 text-left flex items-center justify-between hover:bg-stone-100/80 transition cursor-pointer"
                                    :class="!selectedId ? 'bg-amber-50/80 text-amber-950 font-bold' : 'text-stone-600'"
                                >
                                    <span>Semua Tugas R&amp;D</span>
                                    <span x-show="!selectedId" class="font-bold">&#10003;</span>
                                </button>
                            </li>
                            <template x-for="opt in filtered" :key="opt.id">
                                <li>
                                    <button
                                        type="button"
                                        @click="choose(opt.id)"
                                        class="w-full px-3 py-2 text-left flex items-center justify-between gap-2 hover:bg-stone-100/80 transition cursor-pointer"
                                        :class="Number(selectedId) === Number(opt.id) ? 'bg-amber-50/80 text-amber-950 font-bold' : 'text-stone-700'"
                                    >
                                        <div class="flex items-center gap-2 min-w-0">
                                            <span class="font-mono text-[10px] font-bold text-[#9A6F26] shrink-0" x-text="opt.code"></span>
                                            <span class="truncate" x-text="opt.name"></span>
                                        </div>
                                        <span x-show="Number(selectedId) === Number(opt.id)" class="font-bold shrink-0">&#10003;</span>
                                    </button>
                                </li>
                            </template>
                            <li x-show="filtered.length === 0" class="px-3 py-4 text-center text-stone-400">
                                Tugas tidak ditemukan
                            </li>
                        </ul>
                    </div>
                </template>
            </div>

            @if ($activeTab !== 'all' || $paguStatus !== 'all' || $receiptFilter !== 'all' || $search !== '' || $periodFilter !== 'all' || $filterPemintaId || $filterWorkOrderId)
                <button
                    type="button"
                    wire:click="resetFilters"
                    class="h-8.5 px-2.5 rounded-xl text-[11px] font-bold text-stone-500 hover:text-red-600 hover:bg-red-50 transition cursor-pointer"
                >
                    &times; Reset Filter
                </button>
            @endif
        </div>
    </div>

    <!-- Grid Kartu -->
    <div
        id="grid-budgets"
        x-data="{ deletingId: null }"
        @animate-delete-budget.window="deletingId = Number($event.detail.id)"
        @notify.window="deletingId = null"
        wire:loading.class="opacity-50 pointer-events-none transition-opacity duration-200"
        wire:target="search, activeTab, setTab, paguStatus, setPaguStatus, receiptFilter, periodFilter, customMonth, filterPemintaId, filterWorkOrderId, filterByPeminta, filterByWorkOrder, resetFilters, gotoPage, previousPage, nextPage"
        class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 animate-card delay-225"
    >
        @forelse ($budgets as $budget)
            @php
                $used = (int) $budget->items->sum('amount');
                $limit = (int) $budget->limit_amount;
                $sisa = $limit - $used;
                $rawPercent = $limit > 0 ? round(($used / $limit) * 100) : 0;
                $percent = min(100, $rawPercent);
                $canManage = $this->canManageBudget($budget);
                $receiptCount = $budget->items->whereNotNull('receipt_path')->count();
                $totalItemsCount = $budget->items->count();
                $isNearLimit = $budget->type === 'anggaran' && $sisa >= 0 && $rawPercent >= 80;

                // Item yang cocok saat pencarian aktif
                $searchNeedle = trim(mb_strtolower($search));
                $matchedItems = $searchNeedle !== ''
                    ? $budget->items->filter(fn ($i) => str_contains(mb_strtolower($i->item_name), $searchNeedle) || str_contains(mb_strtolower((string) $i->note), $searchNeedle))
                    : collect();
                $displayItems = $matchedItems->isNotEmpty() ? $matchedItems : $budget->items->take(3);
            @endphp

            <div
                wire:key="budget-{{ $budget->id }}"
                data-card="true"
                data-id="{{ $budget->id }}"
                wire:click="openDetail({{ $budget->id }})"
                :class="deletingId === {{ $budget->id }} ? 'card-deleting' : 'card-hover'"
                class="bg-white border border-stone-200/90 hover:border-[#13201B]/30 rounded-2xl p-5 flex flex-col justify-between space-y-4 shadow-2xs hover:shadow-md cursor-pointer"
            >
                <div class="space-y-3">
                    <div class="flex items-center justify-between gap-2 flex-wrap">
                        <div class="flex items-center gap-1.5">
                            <span class="font-mono text-[11px] font-bold text-stone-500">{{ $budget->code }}</span>
                            @if ($receiptCount > 0)
                                <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-emerald-50 text-emerald-700 border border-emerald-200/80 font-mono text-[10px] font-bold" title="{{ $receiptCount }} dari {{ $totalItemsCount }} item memiliki bukti nota">
                                    <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m18.375 12.739-7.693 7.693a4.5 4.5 0 0 1-6.364-6.364l10.94-10.94A3 3 0 1 1 19.5 7.372L8.552 18.32m.009-.01-.01.01m5.699-9.941-7.81 7.81a1.5 1.5 0 0 0 2.112 2.13" /></svg>
                                    {{ $receiptCount }}/{{ $totalItemsCount }}
                                </span>
                            @else
                                <span class="inline-flex items-center px-1.5 py-0.5 rounded bg-stone-100 text-stone-500 font-mono text-[10px]" title="Belum ada nota terlampir">
                                    Tanpa Nota
                                </span>
                            @endif
                        </div>

                        <div class="flex items-center gap-1.5 flex-wrap">
                            @if ($budget->type === 'anggaran')
                                @if ($sisa < 0)
                                    <span class="px-2 py-0.5 rounded-md text-[10px] font-bold bg-red-50 text-red-700 border border-red-200">Over-Budget</span>
                                @elseif ($isNearLimit)
                                    <span class="px-2 py-0.5 rounded-md text-[10px] font-bold bg-amber-100 text-amber-900 border border-amber-300">Mendekati Limit ({{ $rawPercent }}%)</span>
                                @else
                                    <span class="px-2 py-0.5 rounded-md text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">Aman</span>
                                @endif
                            @endif

                            @if ($budget->type === 'anggaran')
                                <span class="px-2 py-0.5 rounded-md text-[10px] font-bold bg-amber-50 text-amber-800 border border-amber-200">Anggaran</span>
                            @else
                                <span class="px-2 py-0.5 rounded-md text-[10px] font-bold bg-sky-50 text-sky-800 border border-sky-200">Pembelian Langsung</span>
                            @endif
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <h3 class="text-sm font-extrabold text-stone-900 leading-snug">{{ $budget->title }}</h3>
                        <p class="text-xs text-stone-500 flex items-center gap-1.5">
                            <span>Peminta:</span>
                            @if ($budget->peminta)
                                <button
                                    type="button"
                                    @click.stop
                                    wire:click.stop="filterByPeminta({{ $budget->peminta->id }})"
                                    class="inline-flex items-center gap-1.5 hover:underline cursor-pointer"
                                    title="Filter catatan milik {{ $budget->peminta->name }}"
                                >
                                    <span class="px-1.5 py-0.5 rounded {{ $filterPemintaId === $budget->peminta->id ? 'bg-[#172620] text-white' : 'bg-stone-100 text-stone-700' }} font-mono text-[10px] font-bold">{{ $budget->peminta->inisial }}</span>
                                    <strong class="text-stone-800">{{ $budget->peminta->name }}</strong>
                                </button>
                            @else
                                <span>—</span>
                            @endif
                        </p>

                        @if ($budget->workOrder)
                            <div class="flex items-center gap-1.5">
                                <a href="{{ route('work-orders.show', $budget->workOrder) }}" wire:navigate @click.stop class="flex-1 min-w-0 flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg bg-[#172620]/5 hover:bg-[#172620]/10 border border-[#172620]/10 text-xs transition group" title="{{ $budget->workOrder->ticket_code }} — {{ $budget->workOrder->product_name }}">
                                    <svg class="w-3.5 h-3.5 text-[#9A6F26] shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m21 7.5-9-5.25L3 7.5m18 0-9 5.25m9-5.25v9l-9 5.25M3 7.5l9 5.25M3 7.5v9l9 5.25m0-9v9" /></svg>
                                    <span class="font-mono text-[10px] font-bold text-[#9A6F26] shrink-0">{{ $budget->workOrder->ticket_code }}</span>
                                    <span class="truncate font-semibold text-stone-800 group-hover:underline">{{ $budget->workOrder->product_name }}</span>
                                </a>
                                <button
                                    type="button"
                                    @click.stop
                                    wire:click.stop="filterByWorkOrder({{ $budget->workOrder->id }})"
                                    class="h-7.5 px-2 rounded-lg border text-[10px] font-bold transition cursor-pointer shrink-0 {{ $filterWorkOrderId === $budget->workOrder->id ? 'bg-[#9A6F26] border-[#9A6F26] text-white' : 'bg-white border-stone-200 text-stone-500 hover:text-stone-800' }}"
                                    title="Filter berdasarkan tugas ini"
                                >
                                    Filter
                                </button>
                            </div>
                        @endif
                    </div>

                    @if ($budget->type === 'anggaran')
                        <div class="p-3 rounded-xl {{ $sisa < 0 ? 'bg-red-50/40 border-red-200/80' : ($isNearLimit ? 'bg-amber-50/50 border-amber-200/80' : 'bg-stone-50 border-stone-200/70') }} border space-y-1.5">
                            <div class="flex justify-between text-[11px]"><span class="text-stone-500">Batas</span><span class="font-mono font-bold text-stone-900">Rp {{ number_format($limit, 0, ',', '.') }}</span></div>
                            <div class="flex justify-between text-[11px]"><span class="text-stone-500">Terpakai</span><span class="font-mono font-bold text-amber-700">Rp {{ number_format($used, 0, ',', '.') }}</span></div>
                            <div class="w-full h-1.5 rounded-full bg-stone-200 overflow-hidden">
                                <div class="h-full rounded-full {{ $sisa < 0 ? 'bg-red-600' : ($isNearLimit ? 'bg-amber-500' : 'bg-[#172620]') }} transition-all duration-700 ease-out" style="width: {{ $percent }}%"></div>
                            </div>
                            <div class="flex justify-between text-[11px]">
                                <span class="text-stone-500">{{ $sisa < 0 ? 'Defisit' : 'Sisa' }}</span>
                                <span class="font-mono font-extrabold {{ $sisa < 0 ? 'text-red-600' : 'text-emerald-700' }}">Rp {{ number_format(abs($sisa), 0, ',', '.') }}</span>
                            </div>
                        </div>
                    @else
                        <div class="p-3 rounded-xl bg-sky-50/50 border border-sky-200/60 flex items-center justify-between">
                            <span class="text-xs text-stone-600">Total</span>
                            <span class="font-mono text-sm font-extrabold text-sky-900">Rp {{ number_format($used, 0, ',', '.') }}</span>
                        </div>
                    @endif

                    <ul class="space-y-1 text-xs">
                        @foreach ($displayItems as $item)
                            @php
                                $isSearchMatch = $searchNeedle !== '' && (str_contains(mb_strtolower($item->item_name), $searchNeedle) || str_contains(mb_strtolower((string) $item->note), $searchNeedle));
                            @endphp
                            <li class="flex items-center justify-between gap-2 {{ $isSearchMatch ? 'px-2 py-1 rounded-lg bg-amber-100/80 text-amber-950 font-semibold' : 'text-stone-700' }}">
                                <span class="truncate flex items-center gap-1">
                                    <span>&bull; {{ $item->item_name }}</span>
                                    @if ($item->receipt_path)
                                        <span class="text-emerald-600 text-[10px]" title="Ada bukti nota">&#128206;</span>
                                    @endif
                                </span>
                                <span class="font-mono text-[11px] {{ $isSearchMatch ? 'text-amber-900 font-bold' : 'text-stone-500' }} shrink-0">Rp {{ number_format($item->amount, 0, ',', '.') }}</span>
                            </li>
                        @endforeach
                        @if ($matchedItems->isEmpty() && $budget->items->count() > 3)
                            <li class="text-[11px] text-stone-400">+{{ $budget->items->count() - 3 }} lainnya</li>
                        @elseif ($matchedItems->isNotEmpty() && $budget->items->count() > $matchedItems->count())
                            <li class="text-[10px] text-amber-800 font-semibold">Menampilkan {{ $matchedItems->count() }} item cocok dari total {{ $budget->items->count() }} item</li>
                        @endif
                    </ul>

                    @if ($budget->notes)
                        <p class="text-[11px] text-stone-500 bg-stone-50 px-2.5 py-1.5 rounded-lg border border-stone-100">{{ $budget->notes }}</p>
                    @endif
                </div>

                <div class="pt-3 border-t border-stone-100 flex items-center justify-between gap-2">
                    <span class="text-[11px] text-stone-400 font-mono">
                        {{ $budget->created_at->timezone('Asia/Jakarta')->format('d M Y • H:i') }} WIB
                    </span>

                    <div class="flex items-center gap-2">
                        @if ($canManage)
                            <button
                                type="button"
                                @click.stop
                                wire:click.stop="confirmDelete({{ $budget->id }})"
                                class="relative z-10 inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg bg-red-50/70 hover:bg-red-100 border border-transparent hover:border-red-200 text-[11px] font-bold text-red-600 transition-all active:scale-95 cursor-pointer"
                                title="Hapus Catatan"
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
                            wire:click.stop="openDetail({{ $budget->id }})"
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
            <div class="col-span-full bg-white border border-dashed border-stone-300 rounded-2xl p-10 text-center space-y-2.5">
                <p class="text-xs text-stone-500">Belum ada data yang sesuai dengan filter.</p>
                @if ($activeTab !== 'all' || $paguStatus !== 'all' || $receiptFilter !== 'all' || $search !== '' || $periodFilter !== 'all' || $filterPemintaId || $filterWorkOrderId)
                    <button type="button" wire:click="resetFilters" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-stone-100 hover:bg-stone-200 text-xs font-bold text-stone-700 transition cursor-pointer">
                        Reset Semua Filter
                    </button>
                @endif
            </div>
        @endforelse
    </div>

    @if ($budgets->hasPages())
        <div class="mt-6">{{ $budgets->links() }}</div>
    @endif

    <!-- MODAL FORM (CREATE & EDIT) -->
    @teleport('body')
        <div
            x-data="{
                formOpen: false,
                closeForm() { this.formOpen = false; }
            }"
            @budget-form-open.window="formOpen = true"
            @budget-form-saved.window="closeForm()"
            @keydown.escape.window="if (formOpen) closeForm()"
            @click.self="closeForm()"
            x-show="formOpen"
            x-transition:enter="transition ease-out duration-150"
            x-transition:enter-start="opacity-0"
            x-transition:enter-end="opacity-100"
            x-transition:leave="transition ease-in duration-120"
            x-transition:leave-start="opacity-100"
            x-transition:leave-end="opacity-0"
            style="display: none; z-index: 9999;"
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
                class="bg-white border border-stone-200/90 rounded-3xl w-full max-w-2xl shadow-2xl flex flex-col my-auto overflow-hidden"
            >
                <!-- Header Modal -->
                <div class="px-5 sm:px-6 py-4 border-b border-stone-100 flex items-start justify-between gap-4 bg-gradient-to-r from-stone-50/90 via-white to-amber-50/40 shrink-0">
                    <div class="flex items-center gap-3.5">
                        <div class="w-10 h-10 rounded-2xl bg-[#172620] text-[#E5C185] flex items-center justify-center shrink-0 shadow-sm">
                            <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18.75a60.07 60.07 0 0 1 15.797 2.101c.727.198 1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0 0 1 3 6h-.75m0 0v-.375c0-.621.504-1.125 1.125-1.125H20.25M2.25 6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375c.621 0 1.125.504 1.125 1.125v9.75c0 .621-.504 1.125-1.125 1.125h-.375m1.5-1.5H21a.75.75 0 0 0-.75.75v.75m0 0H3.75m0 0h-.375a1.125 1.125 0 0 1-1.125-1.125V15m1.5 1.5v-.75A.75.75 0 0 0 3 15h-.75M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Zm3 0h.008v.008H18V10.5Zm-12 0h.008v.008H6V10.5Z" /></svg>
                        </div>
                        <div>
                            <h3 class="text-base font-extrabold text-stone-900 tracking-tight">
                                {{ $editingId ? 'Edit Anggaran & Belanja' : 'Catat Anggaran & Belanja' }}
                            </h3>
                            <p class="text-xs text-stone-500 mt-0.5">
                                {{ $editingId ? 'Perbarui informasi utama, pagu, maupun rincian item pencatatan ini.' : 'Catat alokasi dana R&D atau transaksi pembelian langsung beserta rincian itemnya.' }}
                            </p>
                        </div>
                    </div>
                    <button type="button" @click="closeForm()" class="group w-8 h-8 rounded-xl border border-stone-200 bg-white text-stone-400 hover:text-stone-900 hover:border-stone-300 hover:bg-stone-50 active:scale-90 flex items-center justify-center transition-all duration-200 cursor-pointer shrink-0" title="Tutup">
                        <svg class="w-4 h-4 transition-transform duration-300 group-hover:rotate-90" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" /></svg>
                    </button>
                </div>

                <!-- Body Modal -->
                <div class="p-4 sm:p-6 space-y-4 overflow-y-auto">
                    <!-- Segmented Control Jenis -->
                    <div>
                        <label class="block text-xs font-bold text-stone-800 mb-1.5">Jenis Pencatatan <span class="text-red-500">*</span></label>
                        <div class="relative grid grid-cols-2 p-1 rounded-2xl bg-stone-100/90 border border-stone-200/80">
                            <div class="absolute top-1 bottom-1 w-[calc(50%-0.25rem)] rounded-xl bg-[#172620] shadow-sm transition-all duration-300 ease-[cubic-bezier(0.34,1.4,0.64,1)] pointer-events-none {{ $type === 'pembelian_langsung' ? 'translate-x-[calc(100%+0.25rem)]' : 'translate-x-0' }}"></div>
                            <button type="button" wire:click="$set('type', 'anggaran')" class="relative z-10 py-2 px-3 sm:px-4 rounded-xl text-xs font-bold flex items-center justify-center gap-2 transition-colors duration-200 cursor-pointer {{ $type === 'anggaran' ? 'text-white' : 'text-stone-600 hover:text-stone-900' }}">
                                <span class="w-2 h-2 rounded-full transition-colors duration-200 {{ $type === 'anggaran' ? 'bg-[#9EE2C4]' : 'bg-stone-400' }}"></span>
                                <span>Anggaran</span>
                            </button>
                            <button type="button" wire:click="$set('type', 'pembelian_langsung')" class="relative z-10 py-2 px-3 sm:px-4 rounded-xl text-xs font-bold flex items-center justify-center gap-2 transition-colors duration-200 cursor-pointer {{ $type === 'pembelian_langsung' ? 'text-white' : 'text-stone-600 hover:text-stone-900' }}">
                                <span class="w-2 h-2 rounded-full transition-colors duration-200 {{ $type === 'pembelian_langsung' ? 'bg-[#C89B54]' : 'bg-stone-400' }}"></span>
                                <span>Pembelian Langsung</span>
                            </button>
                        </div>
                    </div>

                    <!-- Baris 1: Keperluan & Peminta -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div>
                            <label class="block text-xs font-bold text-stone-800 mb-1.5">Keperluan <span class="text-red-500">*</span></label>
                            <input wire:model="title" type="text" placeholder="Contoh: Belanja komponen prototipe" class="w-full h-10 px-3.5 rounded-xl border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 transition-colors">
                            @error('title') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                        </div>

                        <div wire:key="peminta-select-{{ $formResetKey }}" class="relative" x-data="{ open: false, search: '', selectedId: @entangle('peminta_id'), options: @js($karyawanOptions), get selectedItem() { return this.options.find(o => Number(o.id) === Number(this.selectedId)) || null; }, get filtered() { const q = this.search.trim().toLowerCase(); if (!q) return this.options; return this.options.filter(o => o.name.toLowerCase().includes(q) || o.inisial.toLowerCase().includes(q)); }, choose(opt) { this.selectedId = opt.id; this.search = ''; this.open = false; } }" @click.outside="open = false">
                            <label class="block text-xs font-bold text-stone-800 mb-1.5">Peminta <span class="text-red-500">*</span></label>
                            <button type="button" @click="open = !open; $nextTick(() => { if (open) $refs.pemintaSearch?.focus() })" class="w-full h-10 px-3.5 rounded-xl border border-stone-300/90 bg-white text-xs text-left flex items-center justify-between gap-2 hover:border-stone-400 focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 outline-none transition-colors cursor-pointer">
                                <template x-if="selectedItem">
                                    <span class="flex items-center gap-2 min-w-0"><span class="px-1.5 py-0.5 rounded-md bg-[#172620]/10 font-mono text-[10px] font-bold text-[#172620] shrink-0" x-text="selectedItem.inisial"></span><span class="truncate font-semibold text-stone-900" x-text="selectedItem.name"></span></span>
                                </template>
                                <template x-if="!selectedItem"><span class="text-stone-400 truncate">Pilih karyawan...</span></template>
                                <svg class="w-4 h-4 text-stone-400 shrink-0 transition-transform duration-200" :class="open ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" /></svg>
                            </button>
                            <div x-show="open" x-transition class="absolute left-0 right-0 top-full mt-1.5 bg-white border border-stone-200 rounded-2xl shadow-xl z-50 overflow-hidden">
                                <div class="p-2 border-b border-stone-100 bg-stone-50">
                                    <div class="relative">
                                        <svg class="w-3.5 h-3.5 text-stone-400 absolute left-2.5 top-1/2 -translate-y-1/2" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" /></svg>
                                        <input x-ref="pemintaSearch" x-model="search" type="text" placeholder="Cari nama atau inisial..." class="w-full h-8 pl-8 pr-2.5 rounded-lg border border-stone-200 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 focus:border-[#172620] outline-none">
                                    </div>
                                </div>
                                <ul class="max-h-44 overflow-y-auto divide-y divide-stone-50 text-xs">
                                    <template x-for="opt in filtered" :key="opt.id">
                                        <li><button type="button" @click="choose(opt)" class="w-full px-3.5 py-2.5 text-left flex items-center justify-between gap-2 hover:bg-stone-100/80 transition cursor-pointer" :class="Number(selectedId) === Number(opt.id) ? 'bg-[#172620]/8 text-[#172620] font-bold' : 'text-stone-700'">
                                            <div class="flex items-center gap-2 min-w-0"><span class="px-1.5 py-0.5 rounded bg-stone-100 font-mono text-[10px] font-bold text-stone-700 shrink-0" x-text="opt.inisial"></span><span class="truncate" x-text="opt.name"></span></div>
                                            <span x-show="Number(selectedId) === Number(opt.id)" class="text-[#172620] font-bold shrink-0">&#10003;</span>
                                        </button></li>
                                    </template>
                                    <li x-show="filtered.length === 0" class="px-3 py-4 text-center text-stone-400">Karyawan tidak ditemukan</li>
                                </ul>
                            </div>
                            @error('peminta_id') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <!-- Baris 2: Batas Anggaran & Pekerjaan R&D -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div class="{{ $type === 'pembelian_langsung' ? 'opacity-50 pointer-events-none' : '' }}">
                            <label class="block text-xs font-bold text-stone-800 mb-1.5">Batas Anggaran {!! $type === 'anggaran' ? '<span class="text-red-500">*</span>' : '<span class="text-stone-400 font-normal">(hanya untuk Anggaran)</span>' !!}</label>
                            <div
                                wire:key="limit-input-{{ $formResetKey }}-{{ $type }}"
                                x-data="{
                                    format(val) {
                                        const digits = String(val ?? '').replace(/\D/g, '');
                                        return digits ? Number(digits).toLocaleString('id-ID') : '';
                                    }
                                }"
                                class="relative"
                            >
                                <span class="absolute left-3.5 top-1/2 -translate-y-1/2 text-xs font-mono font-bold text-stone-500 bg-stone-100 px-1.5 py-0.5 rounded">Rp</span>
                                <input
                                    type="text"
                                    inputmode="numeric"
                                    autocomplete="off"
                                    x-init="$el.value = format($wire.limit_amount); $watch('$wire.limit_amount', val => { const f = format(val); if ($el.value !== f) $el.value = f; })"
                                    @input="$el.value = format($el.value); $wire.limit_amount = $el.value.replace(/\D/g, '')"
                                    placeholder="1.000.000"
                                    {{ $type === 'pembelian_langsung' ? 'disabled' : '' }}
                                    class="w-full h-10 pl-12 pr-3.5 rounded-xl border border-stone-300/90 bg-white font-mono text-base sm:text-xs font-semibold text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 transition-colors"
                                >
                            </div>
                            @error('limit_amount') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                        </div>

                        <div wire:key="wo-select-{{ $formResetKey }}" class="relative" x-data="{ open: false, search: '', selectedId: @entangle('work_order_id'), options: @js($workOrderOptions), get selectedItem() { return this.options.find(o => Number(o.id) === Number(this.selectedId)) || null; }, get filtered() { const q = this.search.trim().toLowerCase(); if (!q) return this.options; return this.options.filter(o => o.code.toLowerCase().includes(q) || o.name.toLowerCase().includes(q)); }, choose(opt) { this.selectedId = opt.id; this.search = ''; this.open = false; }, clear() { this.selectedId = null; this.search = ''; this.open = false; } }" @click.outside="open = false">
                            <label class="block text-xs font-bold text-stone-800 mb-1.5">Pekerjaan R&amp;D <span class="text-stone-400 font-normal">(opsional)</span></label>
                            <button type="button" @click="open = !open; $nextTick(() => { if (open) $refs.woSearch?.focus() })" class="w-full h-10 px-3.5 rounded-xl border border-stone-300/90 bg-white text-xs text-left flex items-center justify-between gap-2 hover:border-stone-400 focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 outline-none transition-colors cursor-pointer">
                                <template x-if="selectedItem">
                                    <span class="flex items-center gap-2 min-w-0"><span class="font-mono text-[10px] font-bold text-[#9A6F26] bg-amber-50 border border-amber-200/70 px-1.5 py-0.5 rounded shrink-0" x-text="selectedItem.code"></span><span class="truncate font-semibold text-stone-900" x-text="selectedItem.name"></span></span>
                                </template>
                                <template x-if="!selectedItem"><span class="text-stone-400 truncate">Pilih tugas terkait...</span></template>
                                <svg class="w-4 h-4 text-stone-400 shrink-0 transition-transform duration-200" :class="open ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" /></svg>
                            </button>
                            <div x-show="open" x-transition class="absolute left-0 right-0 top-full mt-1.5 bg-white border border-stone-200 rounded-2xl shadow-xl z-50 overflow-hidden">
                                <div class="p-2 border-b border-stone-100 bg-stone-50 flex items-center gap-1.5">
                                    <div class="relative flex-1">
                                        <svg class="w-3.5 h-3.5 text-stone-400 absolute left-2.5 top-1/2 -translate-y-1/2" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" /></svg>
                                        <input x-ref="woSearch" x-model="search" type="text" placeholder="Cari kode atau nama tugas..." class="w-full h-8 pl-8 pr-2.5 rounded-lg border border-stone-200 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 focus:border-[#172620] outline-none">
                                    </div>
                                    <button type="button" x-show="selectedId" @click="clear()" class="h-8 px-2.5 rounded-lg text-[11px] font-semibold text-stone-500 hover:bg-stone-200/70 hover:text-stone-800 cursor-pointer">Reset</button>
                                </div>
                                <ul class="max-h-40 overflow-y-auto divide-y divide-stone-50 text-xs">
                                    <template x-for="opt in filtered" :key="opt.id">
                                        <li><button type="button" @click="choose(opt)" class="w-full px-3.5 py-2.5 text-left flex items-center justify-between gap-2 hover:bg-stone-100/80 transition cursor-pointer" :class="Number(selectedId) === Number(opt.id) ? 'bg-[#172620]/8 text-[#172620] font-bold' : 'text-stone-700'">
                                            <div class="flex items-center gap-2 min-w-0"><span class="font-mono text-[10px] font-bold text-[#9A6F26] shrink-0" x-text="opt.code"></span><span class="truncate" x-text="opt.name"></span></div>
                                            <span x-show="Number(selectedId) === Number(opt.id)" class="text-[#172620] font-bold shrink-0">&#10003;</span>
                                        </button></li>
                                    </template>
                                    <li x-show="filtered.length === 0" class="px-3 py-4 text-center text-stone-400">Tugas tidak ditemukan</li>
                                </ul>
                            </div>
                        </div>
                    </div>

                    <!-- Box Rincian Item + Upload Nota -->
                    <div
                        x-data="{
                            get totalRincian() {
                                const rows = $wire.items || [];
                                return rows.reduce((sum, r) => {
                                    const n = Number(String(r.amount ?? '').replace(/\D/g, ''));
                                    return sum + (isNaN(n) ? 0 : n);
                                }, 0);
                            },
                            get limitVal() {
                                return Number(String($wire.limit_amount ?? '').replace(/\D/g, '')) || 0;
                            },
                            get isFormOverBudget() {
                                return $wire.type === 'anggaran' && this.limitVal > 0 && this.totalRincian > this.limitVal;
                            },
                            get formOverBy() {
                                return Math.max(0, this.totalRincian - this.limitVal);
                            }
                        }"
                        class="p-3.5 rounded-2xl bg-stone-50/90 border border-stone-200/90 space-y-2.5"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <div>
                                <label class="text-xs font-extrabold text-stone-900 block">Rincian Item</label>
                                <span class="text-[11px] text-stone-500">Daftar pengeluaran beserta lampiran nota/struk (opsional)</span>
                            </div>
                            <button type="button" wire:click="addItemRow" class="h-8 px-3 rounded-xl bg-[#172620] hover:bg-[#22362E] active:scale-95 text-white text-[11px] font-bold flex items-center gap-1.5 shadow-2xs transition cursor-pointer shrink-0">
                                <span class="text-[#9EE2C4] font-extrabold">+</span>
                                <span>Tambah Item</span>
                            </button>
                        </div>

                        <div class="space-y-2.5 max-h-56 overflow-y-auto pr-0.5">
                            @foreach ($items as $index => $row)
                                <div wire:key="item-row-{{ $row['_uid'] ?? $index }}" class="bg-white p-2.5 rounded-xl border border-stone-200/90 shadow-2xs space-y-2">
                                    <div class="flex items-center gap-2">
                                        <span class="w-5 h-5 rounded-md bg-stone-100 text-stone-500 font-mono text-[10px] font-bold flex items-center justify-center shrink-0">{{ $index + 1 }}</span>
                                        <div class="flex-1">
                                            <input wire:model="items.{{ $index }}.item_name" type="text" placeholder="Nama item" class="w-full h-9 sm:h-8 px-2.5 rounded-lg border border-stone-200 bg-white text-base sm:text-xs font-medium text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] transition-colors">
                                        </div>
                                        @if (count($items) > 1)
                                            <button type="button" wire:click="removeItemRow({{ $index }})" class="group w-8 h-8 rounded-lg text-stone-400 hover:text-red-600 hover:bg-red-50 active:scale-90 flex items-center justify-center transition cursor-pointer shrink-0" title="Hapus baris">
                                                <svg class="w-3.5 h-3.5 transition-transform duration-200 group-hover:rotate-90" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" /></svg>
                                            </button>
                                        @endif
                                    </div>
                                    @error("items.{$index}.item_name") <p class="text-[10px] text-red-600 pl-7">{{ $message }}</p> @enderror

                                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 pl-0 sm:pl-7">
                                        <div
                                            x-data="{
                                                format(val) {
                                                    const digits = String(val ?? '').replace(/\D/g, '');
                                                    return digits ? Number(digits).toLocaleString('id-ID') : '';
                                                }
                                            }"
                                        >
                                            <input
                                                type="text"
                                                inputmode="numeric"
                                                autocomplete="off"
                                                x-init="$el.value = format($wire.get('items.{{ $index }}.amount'))"
                                                @input="$el.value = format($el.value); $wire.set('items.{{ $index }}.amount', $el.value.replace(/\D/g, ''), false)"
                                                placeholder="Nominal"
                                                class="w-full h-9 sm:h-8 px-2.5 rounded-lg border border-stone-200 bg-white font-mono placeholder:font-sans text-base sm:text-xs font-semibold text-stone-900 placeholder:text-stone-400 placeholder:font-normal outline-none focus:border-[#172620] transition-colors"
                                            >
                                        </div>
                                        <div>
                                            <input wire:model="items.{{ $index }}.note" type="text" placeholder="Catatan item (opsional)" class="w-full h-9 sm:h-8 px-2.5 rounded-lg border border-stone-200 bg-white text-base sm:text-xs text-stone-700 placeholder:text-stone-400 outline-none focus:border-[#172620] transition-colors">
                                        </div>
                                    </div>
                                    @error("items.{$index}.amount") <p class="text-[10px] text-red-600 pl-7">{{ $message }}</p> @enderror

                                    <!-- Upload / Preview Nota per Item -->
                                    <div wire:key="receipt-box-{{ $row['_uid'] ?? $index }}" class="pl-0 sm:pl-7 flex flex-wrap items-center justify-between gap-2 pt-0.5">
                                        <div class="flex items-center gap-2 text-[11px]">
                                            <label class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-stone-100 hover:bg-stone-200/80 text-stone-700 font-semibold cursor-pointer transition">
                                                <svg class="w-3.5 h-3.5 text-stone-500" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m18.375 12.739-7.693 7.693a4.5 4.5 0 0 1-6.364-6.364l10.94-10.94A3 3 0 1 1 19.5 7.372L8.552 18.32m.009-.01-.01.01m5.699-9.941-7.81 7.81a1.5 1.5 0 0 0 2.112 2.13" /></svg>
                                                <span>{{ ! empty($itemReceipts[$index]) || ! empty($row['receipt_path']) ? 'Ganti Nota' : 'Lampirkan Nota (JPG/PNG/PDF)' }}</span>
                                                <input type="file" wire:key="receipt-file-{{ $row['_uid'] ?? $index }}" wire:model="itemReceipts.{{ $index }}" accept=".jpg,.jpeg,.png,.webp,.pdf" class="hidden">
                                            </label>

                                            <span wire:loading wire:target="itemReceipts.{{ $index }}" class="text-[10px] text-amber-700 font-semibold">Mengunggah...</span>

                                            @if (! empty($itemReceipts[$index]))
                                                <span class="text-emerald-700 font-semibold truncate max-w-[180px]">
                                                    &#10003; {{ $itemReceipts[$index]->getClientOriginalName() }}
                                                </span>
                                            @elseif (! empty($row['receipt_path']))
                                                @php
                                                    $rowUrl = Storage::disk('public')->url($row['receipt_path']);
                                                    $rowIsPdf = str_ends_with(strtolower($row['receipt_path']), '.pdf');
                                                @endphp
                                                @if ($rowIsPdf)
                                                    <a href="{{ $rowUrl }}" target="_blank" class="text-emerald-700 hover:underline font-semibold">Lihat PDF Tersimpan</a>
                                                @else
                                                    <button type="button" @click="$dispatch('open-receipt-lightbox', { url: @js($rowUrl), title: @js($row['item_name'] ?: 'Bukti Nota') })" class="text-emerald-700 hover:underline font-semibold cursor-pointer">
                                                        Lihat Nota Tersimpan
                                                    </button>
                                                @endif
                                                <button type="button" wire:click="markFormItemReceiptRemoved({{ $index }})" class="text-red-500 hover:text-red-700 font-bold cursor-pointer" title="Hapus lampiran">&times;</button>
                                            @endif
                                        </div>
                                    </div>
                                    @error("itemReceipts.{$index}") <p class="text-[10px] text-red-600 pl-7">{{ $message }}</p> @enderror
                                </div>
                            @endforeach
                        </div>

                        <div class="pt-2 border-t border-stone-200/80 flex items-center justify-between text-xs">
                            <span class="font-semibold text-stone-500">Total Rincian ({{ count($items) }} item)</span>
                            <span class="font-mono text-sm font-extrabold" :class="isFormOverBudget ? 'text-red-600' : 'text-[#172620]'" x-text="'Rp ' + totalRincian.toLocaleString('id-ID')"></span>
                        </div>

                        <div x-show="isFormOverBudget" x-transition style="display: none;" class="p-2.5 rounded-xl bg-red-50 border border-red-200 text-red-800 text-[11px] flex items-start gap-2">
                            <span class="font-extrabold text-red-600 shrink-0">&#9888;</span>
                            <div>
                                <p class="font-bold">Total Rincian Melebihi Batas Anggaran!</p>
                                <p class="mt-0.5">Selisih defisit sebesar <strong class="font-mono text-red-700" x-text="'Rp ' + formOverBy.toLocaleString('id-ID')"></strong> dari pagu yang ditetapkan.</p>
                            </div>
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-stone-800 mb-1.5">Catatan <span class="text-stone-400 font-normal">(opsional)</span></label>
                        <textarea wire:model="notes" rows="2" placeholder="Tambahkan keterangan atau informasi pendukung jika ada..." class="w-full p-3 rounded-xl border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 resize-none transition-colors"></textarea>
                    </div>
                </div>

                <!-- Footer Modal -->
                <div class="px-5 sm:px-6 py-3.5 bg-stone-50/90 border-t border-stone-200/80 flex items-center justify-end gap-2.5 shrink-0">
                    <button type="button" @click="closeForm()" class="h-10 px-4 rounded-xl border border-stone-300 bg-white hover:bg-stone-100 active:scale-95 text-xs font-bold text-stone-700 transition cursor-pointer">Batal</button>
                    <button type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save, itemReceipts" class="h-10 px-5 rounded-xl bg-[#172620] hover:bg-[#21362D] active:scale-95 text-white text-xs font-bold flex items-center gap-2 shadow-sm transition cursor-pointer disabled:opacity-60">
                        <span wire:loading.remove wire:target="save">{{ $editingId ? 'Simpan Perubahan' : 'Simpan Catatan' }}</span>
                        <span wire:loading wire:target="save">Menyimpan...</span>
                    </button>
                </div>
            </div>
        </div>
    @endteleport

    <!-- MODAL DETAIL -->
    @if ($showDetailModal && $selectedBudget)
        @php
            $currentUsed = (int) $selectedBudget->items->sum('amount');
            $budgetLimit = (int) $selectedBudget->limit_amount;
            $currentRemaining = $budgetLimit - $currentUsed;
            $isBudgetType = $selectedBudget->type === 'anggaran';
            $percent = ($isBudgetType && $budgetLimit > 0) ? min(100, round(($currentUsed / $budgetLimit) * 100)) : 0;
            $canManageSelected = $this->canManageBudget($selectedBudget);
            $canDeleteSingleItem = $canManageSelected && $selectedBudget->items->count() > 1;
        @endphp
        @teleport('body')
        <div
            x-data="{
                closing: false,
                closeDetail() {
                    if (this.closing) return;
                    this.closing = true;
                    setTimeout(() => { $wire.set('showDetailModal', false); }, 220);
                }
            }"
            @keydown.escape.window="if (! $wire.showDeleteItemModal) closeDetail()"
            @click.self="closeDetail()"
            style="z-index: 9999;"
            :class="closing ? 'modal-backdrop-leave' : 'modal-backdrop-enter'"
            class="fixed inset-0 flex items-center justify-center bg-stone-950/60 p-3 sm:p-4 overflow-y-auto"
        >
            <div
                style="max-height: 90vh;"
                :class="closing ? 'modal-card-leave' : 'modal-card-enter'"
                class="bg-white border border-stone-200/90 rounded-3xl w-full max-w-xl shadow-[0_25px_65px_-15px_rgba(19,32,27,0.35)] overflow-hidden flex flex-col my-auto"
            >
                <!-- Header Modal -->
                <div class="px-5 sm:px-6 py-4 sm:py-5 border-b border-stone-100 flex items-start justify-between gap-4 bg-gradient-to-r from-stone-50/90 via-white {{ $isBudgetType ? 'to-amber-50/40' : 'to-sky-50/40' }} shrink-0">
                    <div class="flex items-start gap-3.5 min-w-0">
                        <div class="w-10 h-10 rounded-2xl bg-[#172620] {{ $isBudgetType ? 'text-[#E5C185]' : 'text-[#9EE2C4]' }} flex items-center justify-center shrink-0 shadow-sm mt-0.5">
                            @if ($isBudgetType)
                                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 18.75a60.07 60.07 0 0 1 15.797 2.101c.727.198 1.453-.342 1.453-1.096V18.75M3.75 4.5v.75A.75.75 0 0 1 3 6h-.75m0 0v-.375c0-.621.504-1.125 1.125-1.125H20.25M2.25 6v9m18-10.5v.75c0 .414.336.75.75.75h.75m-1.5-1.5h.375c.621 0 1.125.504 1.125 1.125v9.75c0 .621-.504 1.125-1.125 1.125h-.375m1.5-1.5H21a.75.75 0 0 0-.75.75v.75m0 0H3.75m0 0h-.375a1.125 1.125 0 0 1-1.125-1.125V15m1.5 1.5v-.75A.75.75 0 0 0 3 15h-.75M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Zm3 0h.008v.008H18V10.5Zm-12 0h.008v.008H6V10.5Z" />
                                </svg>
                            @else
                                <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 3h1.386c.51 0 .955.343 1.087.835l.383 1.437M7.5 14.25a3 3 0 0 0-3 3h15.75m-12.75-3h11.218c1.121-2.3 2.1-4.684 2.924-7.138a60.114 60.114 0 0 0-16.536-1.84M7.5 14.25 5.106 5.272M6 20.25a.75.75 0 1 1-1.5 0 .75.75 0 0 1 1.5 0Zm12.75 0a.75.75 0 1 1-1.5 0 .75.75 0 0 1 1.5 0Z" />
                                </svg>
                            @endif
                        </div>

                        <div class="min-w-0 space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-mono text-[11px] font-bold text-[#9A6F26]">{{ $selectedBudget->code }}</span>
                                @if ($isBudgetType)
                                    <span class="px-2 py-0.5 rounded-md text-[10px] font-bold bg-amber-50 text-amber-800 border border-amber-200">Anggaran</span>
                                @else
                                    <span class="px-2 py-0.5 rounded-md text-[10px] font-bold bg-sky-50 text-sky-800 border border-sky-200">Pembelian Langsung</span>
                                @endif
                            </div>
                            <h3 class="text-base font-extrabold text-stone-900 tracking-tight truncate">{{ $selectedBudget->title }}</h3>

                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5 pt-0.5 text-xs text-stone-500">
                                <span class="inline-flex items-center gap-1.5">
                                    <span>Peminta:</span>
                                    @if ($selectedBudget->peminta)
                                        <span class="px-1.5 py-0.5 rounded bg-stone-100 border border-stone-200/80 font-mono text-[10px] font-bold text-stone-700">{{ $selectedBudget->peminta->inisial }}</span>
                                        <strong class="text-stone-800">{{ $selectedBudget->peminta->name }}</strong>
                                    @else
                                        <span>—</span>
                                    @endif
                                </span>

                                @if ($selectedBudget->workOrder)
                                    <a
                                        href="{{ route('work-orders.show', $selectedBudget->workOrder) }}"
                                        wire:navigate
                                        class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-lg bg-[#172620]/5 hover:bg-[#172620]/10 border border-[#172620]/10 text-[11px] font-semibold text-[#172620] transition"
                                    >
                                        <span class="font-mono text-[10px] font-bold text-[#9A6F26]">{{ $selectedBudget->workOrder->ticket_code }}</span>
                                        <span class="truncate max-w-[160px] sm:max-w-[200px]">{{ $selectedBudget->workOrder->product_name }}</span>
                                    </a>
                                @endif
                            </div>
                        </div>
                    </div>

                    <button
                        type="button"
                        @click="closeDetail()"
                        class="group w-8 h-8 rounded-xl border border-stone-200 bg-white text-stone-400 hover:text-stone-900 hover:border-stone-300 hover:bg-stone-50 active:scale-90 flex items-center justify-center transition-all duration-200 cursor-pointer shrink-0"
                        title="Tutup"
                    >
                        <svg class="w-4 h-4 transition-transform duration-300 group-hover:rotate-90" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>

                <!-- Body Modal -->
                <div class="p-5 sm:p-6 space-y-4 overflow-y-auto">
                    <!-- Ringkasan Nominal -->
                    @if ($isBudgetType)
                        <div class="p-4 rounded-2xl {{ $currentRemaining < 0 ? 'bg-red-50/50 border-red-200/80' : 'bg-stone-50/90 border-stone-200/80' }} border space-y-3">
                            <div class="grid grid-cols-3 gap-2 sm:gap-3 text-center">
                                <div>
                                    <span class="text-[11px] font-medium text-stone-500 block">Batas</span>
                                    <span class="font-mono text-xs sm:text-sm font-extrabold text-stone-900 mt-0.5 block">Rp {{ number_format($budgetLimit, 0, ',', '.') }}</span>
                                </div>
                                <div class="border-x border-stone-200/80 px-1">
                                    <span class="text-[11px] font-medium text-stone-500 block">Terpakai</span>
                                    <span class="font-mono text-xs sm:text-sm font-extrabold text-amber-700 mt-0.5 block">Rp {{ number_format($currentUsed, 0, ',', '.') }}</span>
                                </div>
                                <div>
                                    <span class="text-[11px] font-medium text-stone-500 block">{{ $currentRemaining < 0 ? 'Defisit' : 'Sisa' }}</span>
                                    <span class="font-mono text-xs sm:text-sm font-extrabold {{ $currentRemaining < 0 ? 'text-red-600' : 'text-emerald-700' }} mt-0.5 block">Rp {{ number_format(abs($currentRemaining), 0, ',', '.') }}</span>
                                </div>
                            </div>
                            <div class="w-full h-1.5 rounded-full bg-stone-200/80 overflow-hidden">
                                <div class="h-full rounded-full {{ $currentRemaining < 0 ? 'bg-red-600' : 'bg-[#172620]' }} transition-all duration-500" style="width: {{ $percent }}%"></div>
                            </div>
                        </div>
                    @else
                        <div class="px-4 py-3.5 rounded-2xl bg-sky-50/60 border border-sky-200/70 flex items-center justify-between gap-3">
                            <div>
                                <span class="text-[11px] font-semibold text-sky-900/70 block">Total Pengeluaran</span>
                                <span class="text-[11px] text-sky-800/70">{{ $selectedBudget->items->count() }} item tercatat</span>
                            </div>
                            <span class="font-mono text-lg font-extrabold text-sky-950">Rp {{ number_format($currentUsed, 0, ',', '.') }}</span>
                        </div>
                    @endif

                    @if ($selectedBudget->notes)
                        <div class="px-3.5 py-2.5 rounded-xl bg-stone-50 border border-stone-200/70 text-xs text-stone-600">
                            <span class="font-bold text-stone-800">Catatan:</span> {{ $selectedBudget->notes }}
                        </div>
                    @endif

                    <!-- Daftar Item (dengan Thumbnail Gambar Nota + Lightbox Zoom, Inline Edit, & Hapus) -->
                    <div class="space-y-2">
                        <div class="flex items-center justify-between px-0.5">
                            <span class="text-xs font-extrabold text-stone-800">Rincian Item</span>
                            <span class="text-[11px] font-mono text-stone-400">{{ $selectedBudget->items->count() }} item</span>
                        </div>
                        <div class="divide-y divide-stone-100 border border-stone-200/90 rounded-2xl overflow-hidden shadow-2xs">
                            @foreach ($selectedBudget->items as $item)
                                @if ($canManageSelected && $editingItemId === $item->id)
                                    <!-- Form Edit Item Inline -->
                                    <form
                                        wire:key="detail-item-edit-{{ $item->id }}-{{ $editItemResetKey }}"
                                        wire:submit="updateExpenseItem"
                                        class="p-3.5 bg-amber-50/40 space-y-2.5"
                                    >
                                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                                            <div class="sm:col-span-2">
                                                <input
                                                    wire:model="editItemName"
                                                    type="text"
                                                    placeholder="Nama item"
                                                    class="w-full h-8 px-2.5 rounded-lg border border-stone-300 bg-white text-xs font-medium text-stone-900 outline-none focus:border-[#172620]"
                                                >
                                            </div>
                                            <div
                                                x-data="{
                                                    format(val) {
                                                        const digits = String(val ?? '').replace(/\D/g, '');
                                                        return digits ? Number(digits).toLocaleString('id-ID') : '';
                                                    }
                                                }"
                                                class="relative"
                                            >
                                                <span class="absolute left-2 top-1/2 -translate-y-1/2 text-[10px] font-mono font-bold text-stone-500">Rp</span>
                                                <input
                                                    type="text"
                                                    inputmode="numeric"
                                                    autocomplete="off"
                                                    x-init="$el.value = format($wire.editItemAmount)"
                                                    @input="$el.value = format($el.value); $wire.editItemAmount = $el.value.replace(/\D/g, '')"
                                                    placeholder="Nominal"
                                                    class="w-full h-8 pl-7 pr-2.5 rounded-lg border border-stone-300 bg-white font-mono text-xs font-semibold text-stone-900 outline-none focus:border-[#172620]"
                                                >
                                            </div>
                                            <div>
                                                <input
                                                    wire:model="editItemNote"
                                                    type="text"
                                                    placeholder="Catatan (opsional)"
                                                    class="w-full h-8 px-2.5 rounded-lg border border-stone-300 bg-white text-xs text-stone-700 outline-none focus:border-[#172620]"
                                                >
                                            </div>
                                        </div>

                                        <!-- Lampiran Nota saat Edit Item -->
                                        <div class="flex flex-wrap items-center gap-2 text-[11px]">
                                            <label class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-white hover:bg-stone-100 border border-stone-300 text-stone-700 font-semibold cursor-pointer transition">
                                                <svg class="w-3.5 h-3.5 text-stone-500" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m18.375 12.739-7.693 7.693a4.5 4.5 0 0 1-6.364-6.364l10.94-10.94A3 3 0 1 1 19.5 7.372L8.552 18.32m.009-.01-.01.01m5.699-9.941-7.81 7.81a1.5 1.5 0 0 0 2.112 2.13" /></svg>
                                                <span>{{ $editItemReceipt || ($editItemExistingReceipt && ! $removeEditItemReceipt) ? 'Ganti Nota' : 'Lampirkan Nota' }}</span>
                                                <input type="file" wire:model="editItemReceipt" accept=".jpg,.jpeg,.png,.webp,.pdf" class="hidden">
                                            </label>

                                            <span wire:loading wire:target="editItemReceipt" class="text-[10px] text-amber-700 font-semibold">Mengunggah...</span>

                                            @if ($editItemReceipt)
                                                <span class="text-emerald-700 font-semibold truncate max-w-[180px]">&#10003; {{ $editItemReceipt->getClientOriginalName() }}</span>
                                            @elseif ($editItemExistingReceipt && ! $removeEditItemReceipt)
                                                @php
                                                    $editReceiptUrl = Storage::disk('public')->url($editItemExistingReceipt);
                                                    $editReceiptIsPdf = str_ends_with(strtolower($editItemExistingReceipt), '.pdf');
                                                @endphp
                                                @if ($editReceiptIsPdf)
                                                    <a href="{{ $editReceiptUrl }}" target="_blank" class="text-emerald-700 hover:underline font-semibold">Lihat PDF</a>
                                                @else
                                                    <button type="button" @click="$dispatch('open-receipt-lightbox', { url: @js($editReceiptUrl), title: @js($item->item_name) })" class="text-emerald-700 hover:underline font-semibold cursor-pointer">Lihat Nota</button>
                                                @endif
                                                <button type="button" wire:click="$set('removeEditItemReceipt', true)" class="text-red-600 hover:underline font-semibold cursor-pointer">Hapus Nota</button>
                                            @endif
                                        </div>

                                        @error('editItemName') <p class="text-[11px] text-red-600 font-medium">{{ $message }}</p> @enderror
                                        @error('editItemAmount') <p class="text-[11px] text-red-600 font-medium">{{ $message }}</p> @enderror
                                        @error('editItemReceipt') <p class="text-[11px] text-red-600 font-medium">{{ $message }}</p> @enderror

                                        <div class="flex items-center justify-end gap-1.5">
                                            <button
                                                type="button"
                                                wire:click="cancelEditItem"
                                                class="h-7 px-2.5 rounded-lg border border-stone-300 bg-white hover:bg-stone-100 text-[11px] font-semibold text-stone-600 cursor-pointer"
                                            >Batal</button>
                                            <button
                                                type="submit"
                                                wire:loading.attr="disabled"
                                                wire:target="updateExpenseItem, editItemReceipt"
                                                class="h-7 px-3 rounded-lg bg-[#172620] hover:bg-[#21362D] text-[11px] font-bold text-white cursor-pointer disabled:opacity-60"
                                            >Simpan</button>
                                        </div>
                                    </form>
                                @else
                                    @php
                                        $receiptUrl = $item->receipt_path ? Storage::disk('public')->url($item->receipt_path) : null;
                                        $isPdfReceipt = $item->receipt_path && str_ends_with(strtolower($item->receipt_path), '.pdf');
                                    @endphp
                                    <!-- Baris Item Normal dengan Preview Thumbnail Nota -->
                                    <div wire:key="detail-item-{{ $item->id }}" class="px-4 py-3 flex items-start justify-between gap-3 text-xs bg-white hover:bg-stone-50/60 transition group">
                                        <div class="flex items-start gap-3 min-w-0">
                                            @if ($receiptUrl && ! $isPdfReceipt)
                                                <button
                                                    type="button"
                                                    @click="$dispatch('open-receipt-lightbox', { url: @js($receiptUrl), title: @js($item->item_name . ' — Rp ' . number_format($item->amount, 0, ',', '.')) })"
                                                    class="relative w-12 h-12 rounded-xl overflow-hidden border border-stone-200 bg-stone-100 shrink-0 group/thumb cursor-pointer shadow-2xs"
                                                    title="Klik untuk memperbesar foto nota"
                                                >
                                                    <img src="{{ $receiptUrl }}" alt="Nota {{ $item->item_name }}" class="w-full h-full object-cover group-hover/thumb:scale-110 transition-transform duration-200">
                                                    <span class="absolute inset-0 bg-black/0 group-hover/thumb:bg-black/35 flex items-center justify-center transition">
                                                        <svg class="w-4 h-4 text-white opacity-0 group-hover/thumb:opacity-100 transition" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                            <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607ZM10.5 7.5v6m3-3h-6" />
                                                        </svg>
                                                    </span>
                                                </button>
                                            @elseif ($receiptUrl && $isPdfReceipt)
                                                <a
                                                    href="{{ $receiptUrl }}"
                                                    target="_blank"
                                                    class="w-12 h-12 rounded-xl border border-red-200 bg-red-50/70 hover:bg-red-100/70 text-red-700 flex flex-col items-center justify-center shrink-0 transition"
                                                    title="Buka dokumen PDF nota"
                                                >
                                                    <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m2.25 0H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z" />
                                                    </svg>
                                                    <span class="font-mono text-[9px] font-extrabold mt-0.5">PDF</span>
                                                </a>
                                            @endif

                                            <div class="min-w-0 space-y-1">
                                                <div class="flex items-center gap-2 flex-wrap">
                                                    <p class="font-bold text-stone-900 truncate">{{ $item->item_name }}</p>
                                                    @if ($receiptUrl && ! $isPdfReceipt)
                                                        <button
                                                            type="button"
                                                            @click="$dispatch('open-receipt-lightbox', { url: @js($receiptUrl), title: @js($item->item_name . ' — Rp ' . number_format($item->amount, 0, ',', '.')) })"
                                                            class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-emerald-50 hover:bg-emerald-100 border border-emerald-200 text-[10px] font-bold text-emerald-800 shrink-0 transition cursor-pointer"
                                                        >
                                                            <span>Zoom Nota</span>
                                                        </button>
                                                    @endif
                                                </div>
                                                <p class="text-[11px] text-stone-400 font-mono">
                                                    {{ $item->created_at?->timezone('Asia/Jakarta')->format('d M Y, H:i') }} WIB
                                                    @if ($item->note)
                                                        &middot; <span class="font-sans text-stone-500">{{ $item->note }}</span>
                                                    @endif
                                                </p>
                                            </div>
                                        </div>

                                        <div class="flex items-center gap-2 shrink-0 pt-0.5">
                                            <span class="font-mono font-extrabold text-stone-800">Rp {{ number_format($item->amount, 0, ',', '.') }}</span>

                                            @if ($canManageSelected)
                                                <div class="flex items-center gap-1 pl-1 border-l border-stone-200/80">
                                                    <button
                                                        type="button"
                                                        wire:click="startEditItem({{ $item->id }})"
                                                        class="w-7 h-7 rounded-lg text-stone-400 hover:text-[#172620] hover:bg-stone-100 flex items-center justify-center transition cursor-pointer"
                                                        title="Edit Item"
                                                    >
                                                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                            <path stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L10.582 16.07a4.5 4.5 0 0 1-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 0 1 1.13-1.897l8.932-8.931Zm0 0L19.5 7.125" />
                                                        </svg>
                                                    </button>

                                                    @if ($canDeleteSingleItem)
                                                        <button
                                                            type="button"
                                                            wire:click="confirmDeleteItem({{ $item->id }})"
                                                            class="w-7 h-7 rounded-lg text-stone-400 hover:text-red-600 hover:bg-red-50 flex items-center justify-center transition cursor-pointer"
                                                            title="Hapus Item"
                                                        >
                                                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                                                <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                                                            </svg>
                                                        </button>
                                                    @endif
                                                </div>
                                            @endif
                                        </div>
                                    </div>
                                @endif
                            @endforeach
                        </div>
                    </div>

                    @if ($canManageSelected)
                        <!-- Form Tambah Item + Upload Nota + Indikator Over-Budget Real-Time -->
                        <form
                            wire:key="detail-add-form-{{ $selectedBudget->id }}-{{ $detailItemResetKey }}"
                            wire:submit="addExpenseItem"
                            x-data="{
                                draftAmount: 0,
                                used: {{ $currentUsed }},
                                limit: {{ $budgetLimit }},
                                isAnggaran: {{ $isBudgetType ? 'true' : 'false' }},
                                get projectedTotal() { return this.used + this.draftAmount; },
                                get overBy() { return Math.max(0, this.projectedTotal - this.limit); },
                                get isOverBudget() { return this.isAnggaran && this.limit > 0 && this.projectedTotal > this.limit; },
                                onNominalInput(e) {
                                    const digits = e.target.value.replace(/\D/g, '');
                                    e.target.value = digits ? Number(digits).toLocaleString('id-ID') : '';
                                    this.draftAmount = digits ? Number(digits) : 0;
                                    $wire.newItemAmount = digits;
                                }
                            }"
                            class="p-4 rounded-2xl bg-stone-50/90 border border-stone-200/90 space-y-3"
                        >
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-xs font-extrabold text-stone-900 flex items-center gap-1.5">
                                    <span class="w-5 h-5 rounded-md bg-[#172620] text-[#9EE2C4] flex items-center justify-center text-[11px] font-bold">+</span>
                                    <span>Tambah Item Baru</span>
                                </span>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                                <div class="sm:col-span-2">
                                    <input
                                        wire:model="newItemName"
                                        type="text"
                                        placeholder="Nama item / buat apa (contoh: Beli kabel USB-C)"
                                        class="w-full h-9 px-3 rounded-xl border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 transition"
                                    >
                                </div>

                                <div class="relative">
                                    <span class="absolute left-2.5 top-1/2 -translate-y-1/2 text-[10px] font-mono font-bold text-stone-500 bg-stone-100 px-1.5 py-0.5 rounded">Rp</span>
                                    <input
                                        type="text"
                                        inputmode="numeric"
                                        autocomplete="off"
                                        @input="onNominalInput($event)"
                                        placeholder="Nominal"
                                        class="w-full h-9 pl-10 pr-3 rounded-xl border border-stone-300/90 bg-white font-mono placeholder:font-sans text-base sm:text-xs font-semibold text-stone-900 placeholder:text-stone-400 placeholder:font-normal outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 transition"
                                    >
                                </div>

                                <div>
                                    <input
                                        wire:model="newItemNote"
                                        type="text"
                                        placeholder="Catatan (opsional)"
                                        class="w-full h-9 px-3 rounded-xl border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 transition"
                                    >
                                </div>

                                <div class="sm:col-span-2 flex flex-wrap items-center gap-2 text-[11px]">
                                    <label class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-white hover:bg-stone-100 border border-stone-300/90 text-stone-700 font-semibold cursor-pointer transition">
                                        <svg class="w-3.5 h-3.5 text-stone-500" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m18.375 12.739-7.693 7.693a4.5 4.5 0 0 1-6.364-6.364l10.94-10.94A3 3 0 1 1 19.5 7.372L8.552 18.32m.009-.01-.01.01m5.699-9.941-7.81 7.81a1.5 1.5 0 0 0 2.112 2.13" /></svg>
                                        <span>{{ $newItemReceipt ? 'Ganti Nota' : 'Lampirkan Nota / Struk (JPG/PNG/PDF, opsional)' }}</span>
                                        <input type="file" wire:model="newItemReceipt" accept=".jpg,.jpeg,.png,.webp,.pdf" class="hidden">
                                    </label>

                                    <span wire:loading wire:target="newItemReceipt" class="text-[10px] text-amber-700 font-semibold">Mengunggah file...</span>

                                    @if ($newItemReceipt)
                                        <span class="text-emerald-700 font-semibold truncate max-w-[200px]">
                                            &#10003; {{ $newItemReceipt->getClientOriginalName() }}
                                        </span>
                                        <button type="button" wire:click="$set('newItemReceipt', null)" class="text-red-500 hover:text-red-700 font-bold cursor-pointer">&times;</button>
                                    @endif
                                </div>
                            </div>

                            @error('newItemName') <p class="text-[11px] text-red-600 font-medium">{{ $message }}</p> @enderror
                            @error('newItemAmount') <p class="text-[11px] text-red-600 font-medium">{{ $message }}</p> @enderror
                            @error('newItemReceipt') <p class="text-[11px] text-red-600 font-medium">{{ $message }}</p> @enderror

                            <!-- Banner Peringatan Over-Budget -->
                            <div
                                x-show="isOverBudget"
                                x-transition
                                style="display: none;"
                                class="p-2.5 rounded-xl bg-red-50 border border-red-200 text-red-800 text-[11px] flex items-start gap-2"
                            >
                                <span class="font-extrabold text-red-600 shrink-0">&#9888;</span>
                                <div>
                                    <p class="font-bold">Melebihi Batas Anggaran (Over-Budget)!</p>
                                    <p class="mt-0.5">
                                        Total pemakaian akan menjadi <strong class="font-mono" x-text="'Rp ' + projectedTotal.toLocaleString('id-ID')"></strong>
                                        (defisit <strong class="font-mono text-red-700" x-text="'Rp ' + overBy.toLocaleString('id-ID')"></strong> dari pagu Rp {{ number_format($budgetLimit, 0, ',', '.') }}).
                                    </p>
                                </div>
                            </div>

                            <div class="flex justify-end">
                                <button
                                    type="submit"
                                    wire:loading.attr="disabled"
                                    wire:target="addExpenseItem, newItemReceipt"
                                    class="h-9 px-4 rounded-xl text-white text-xs font-bold active:scale-95 shadow-2xs transition cursor-pointer disabled:opacity-60"
                                    :class="isOverBudget ? 'bg-red-600 hover:bg-red-700' : 'bg-[#172620] hover:bg-[#21362D]'"
                                    x-text="isOverBudget ? 'Tetap Tambah (Over-Budget)' : '+ Tambah Item'"
                                ></button>
                            </div>
                        </form>
                    @else
                        <div class="px-3.5 py-2.5 rounded-xl bg-stone-50 border border-stone-200/80 text-[11px] text-stone-500">
                            Mode baca saja — hanya pembuat catatan atau Admin yang dapat menambah, mengubah, maupun menghapus catatan ini.
                        </div>
                    @endif
                </div>

                <!-- Footer Modal -->
                <div class="px-5 sm:px-6 py-3.5 bg-stone-50/90 border-t border-stone-200/80 flex items-center justify-between gap-2 shrink-0">
                    <div class="flex items-center gap-2">
                        @if ($canManageSelected)
                            <button
                                type="button"
                                wire:click="confirmDelete({{ $selectedBudget->id }})"
                                class="inline-flex items-center gap-1.5 h-9 px-3.5 rounded-xl bg-red-50/80 hover:bg-red-100 border border-red-200/60 hover:border-red-200 text-xs font-bold text-red-600 active:scale-95 transition cursor-pointer"
                            >
                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                                </svg>
                                <span>Hapus</span>
                            </button>

                            <button
                                type="button"
                                wire:click="openEditModal({{ $selectedBudget->id }})"
                                class="inline-flex items-center gap-1.5 h-9 px-3.5 rounded-xl bg-amber-50 hover:bg-amber-100 border border-amber-200/80 text-xs font-bold text-amber-900 active:scale-95 transition cursor-pointer"
                            >
                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m16.862 4.487 1.687-1.688a1.875 1.875 0 1 1 2.652 2.652L10.582 16.07a4.5 4.5 0 0 1-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 0 1 1.13-1.897l8.932-8.931Zm0 0L19.5 7.125" />
                                </svg>
                                <span>Edit</span>
                            </button>
                        @endif
                    </div>

                    <button
                        type="button"
                        @click="closeDetail()"
                        class="h-9 px-4 rounded-xl border border-stone-300 bg-white hover:bg-stone-100 text-xs font-bold text-stone-700 active:scale-95 transition cursor-pointer"
                    >
                        Tutup
                    </button>
                </div>
            </div>
        </div>
        @endteleport
    @endif

    <!-- LIGHTBOX ZOOM FOTO NOTA -->
    @teleport('body')
        <div
            x-show="lightboxOpen"
            x-transition.opacity.duration.150ms
            @keydown.escape.window="if (lightboxOpen) closeLightbox()"
            @click.self="closeLightbox()"
            style="display: none; z-index: 10050;"
            class="fixed inset-0 bg-stone-950/90 backdrop-blur-xs flex flex-col items-center justify-center p-4"
        >
            <div class="w-full max-w-4xl flex items-center justify-between gap-3 text-white mb-3">
                <p class="text-xs sm:text-sm font-bold truncate" x-text="lightboxTitle"></p>
                <div class="flex items-center gap-2 shrink-0">
                    <a
                        :href="lightboxUrl"
                        target="_blank"
                        class="h-8 px-3 rounded-xl bg-white/15 hover:bg-white/25 text-xs font-semibold text-white inline-flex items-center gap-1.5 transition"
                    >
                        <span>Buka Tab Baru</span>
                    </a>
                    <button
                        type="button"
                        @click="closeLightbox()"
                        class="w-8 h-8 rounded-xl bg-white/15 hover:bg-white/25 text-white flex items-center justify-center transition cursor-pointer"
                        title="Tutup (ESC)"
                    >
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" />
                        </svg>
                    </button>
                </div>
            </div>

            <div class="max-w-4xl max-h-[82vh] flex items-center justify-center overflow-hidden rounded-2xl bg-stone-900 border border-white/10 shadow-2xl">
                <img
                    :src="lightboxUrl"
                    :alt="lightboxTitle"
                    class="max-w-full max-h-[82vh] object-contain select-none"
                >
            </div>
        </div>
    @endteleport

    <!-- MODAL KONFIRMASI HAPUS ITEM -->
    @if ($showDeleteItemModal)
        @teleport('body')
        <div
            x-data="{
                closing: false,
                closeDeleteItem() {
                    if (this.closing) return;
                    this.closing = true;
                    setTimeout(() => {
                        $wire.set('showDeleteItemModal', false);
                    }, 180);
                }
            }"
            @keydown.escape.window="closeDeleteItem()"
            @click.self="closeDeleteItem()"
            style="z-index: 10000;"
            :class="closing ? 'modal-backdrop-leave' : 'modal-backdrop-enter'"
            class="fixed inset-0 flex items-center justify-center bg-stone-950/60 p-4 overflow-y-auto"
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

                    <h3 class="text-base font-extrabold text-stone-900">Hapus Item Ini?</h3>
                    <p class="text-xs text-stone-500 leading-relaxed">
                        Item <span class="font-bold text-stone-800">"{{ $deletingItemName }}"</span> akan dihapus permanen beserta lampiran notanya.
                    </p>
                </div>

                <div class="px-6 py-3.5 bg-stone-50 border-t border-stone-100 flex items-center justify-end gap-2">
                    <button
                        type="button"
                        @click="closeDeleteItem()"
                        class="h-9 px-4 rounded-xl border border-stone-300 bg-white hover:bg-stone-50 active:scale-95 text-xs font-semibold text-stone-700 transition cursor-pointer"
                    >
                        Batal
                    </button>
                    <button
                        type="button"
                        wire:click="executeDeleteItem"
                        wire:loading.attr="disabled"
                        class="h-9 px-4 rounded-xl bg-red-600 hover:bg-red-700 active:scale-95 text-white text-xs font-semibold shadow-xs transition cursor-pointer disabled:opacity-60"
                    >
                        <span wire:loading.remove wire:target="executeDeleteItem">Ya, Hapus</span>
                        <span wire:loading wire:target="executeDeleteItem">Menghapus...</span>
                    </button>
                </div>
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
                    <h3 class="text-base font-extrabold text-stone-900">Hapus Catatan Ini?</h3>
                    <p class="text-xs text-stone-500 leading-relaxed"><span class="font-mono font-bold text-stone-800">{{ $deletingCode }}</span> — {{ $deletingTitle }} akan dihapus permanen beserta seluruh rincian itemnya.</p>
                </div>
                <div class="px-6 py-3.5 bg-stone-50/90 border-t border-stone-200/80 flex items-center justify-end gap-2">
                    <button type="button" @click="closeDelete()" class="h-9 px-4 rounded-xl border border-stone-300 bg-white hover:bg-stone-100 active:scale-95 text-xs font-semibold text-stone-700 transition cursor-pointer">Batal</button>
                    <button
                        type="button"
                        @click="
                            closing = true;
                            if (typeof window.flipDelete === 'function') {
                                window.flipDelete('#grid-budgets', 'animate-delete-budget', {{ (int) $deletingId }}, () => $wire.executeDelete());
                            } else {
                                $wire.executeDelete();
                            }
                        "
                        class="h-9 px-4 rounded-xl bg-red-600 hover:bg-red-700 active:scale-95 text-white text-xs font-semibold shadow-xs transition cursor-pointer"
                    >Ya, Hapus</button>
                </div>
            </div>
        </div>
        @endteleport
    @endif
</div>