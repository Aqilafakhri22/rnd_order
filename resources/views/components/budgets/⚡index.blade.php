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

    public string $activeTab = 'all';
    public string $paguStatus = 'all';
    public string $receiptFilter = 'all';
    public string $search = '';
    public string $periodFilter = 'all';
    public string $customMonth = '';
    public ?int $filterPemintaId = null;
    public ?int $filterWorkOrderId = null;
    public bool $showProjectRecap = false;

    public ?int $editingId = null;
    public int $formResetKey = 0;

    public string $type = 'anggaran';
    public string $title = '';
    public ?int $peminta_id = null;
    public ?int $work_order_id = null;
    public $limit_amount = '';
    public string $notes = '';

    public array $items = [];
    public array $itemReceipts = [];

    public bool $showDetailModal = false;
    public ?Budget $selectedBudget = null;
    public string $newItemName = '';
    public $newItemAmount = '';
    public string $newItemNote = '';
    public $newItemReceipt = null;
    public int $detailItemResetKey = 0;

    public ?int $editingItemId = null;
    public string $editItemName = '';
    public $editItemAmount = '';
    public string $editItemNote = '';
    public ?string $editItemExistingReceipt = null;
    public bool $removeEditItemReceipt = false;
    public $editItemReceipt = null;
    public int $editItemResetKey = 0;

    public bool $showDeleteModal = false;
    public ?int $deletingId = null;
    public string $deletingCode = '';
    public string $deletingTitle = '';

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
            ->when($this->receiptFilter === 'partial_receipt', function (Builder $q) {
                $q->whereHas('items', fn ($i) => $i->whereNotNull('receipt_path')->where('receipt_path', '!=', ''))
                  ->whereHas('items', fn ($i) => $i->whereNull('receipt_path')->orWhere('receipt_path', ''));
            })
            ->when($this->receiptFilter === 'missing_receipt', function (Builder $q) {
                $q->whereDoesntHave('items', fn ($i) => $i->whereNotNull('receipt_path')->where('receipt_path', '!=', ''));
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
                <p title="Rp {{ number_format($totalLimit, 0, ',', '.') }}" class="text-lg sm:text-xl xl:text-[22px] font-extrabold tracking-tight text-stone-900 mt-2 truncate">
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
                <p title="Rp {{ number_format($totalUsedAnggaran, 0, ',', '.') }}" class="text-lg sm:text-xl xl:text-[22px] font-extrabold tracking-tight text-amber-700 mt-2 truncate">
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
                <p title="{{ $totalRemaining < 0 ? '-' : '' }}Rp {{ number_format(abs($totalRemaining), 0, ',', '.') }}" class="text-lg sm:text-xl xl:text-[22px] font-extrabold tracking-tight {{ $totalRemaining < 0 ? 'text-red-600' : 'text-emerald-700' }} mt-2 truncate">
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
                <p title="Rp {{ number_format($totalDirectPurchase, 0, ',', '.') }}" class="text-lg sm:text-xl xl:text-[22px] font-extrabold tracking-tight text-[#9EE2C4] mt-2 truncate">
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

    <!-- Panel Rekap Serapan Biaya per Proyek R&D -->
    @if ($projectRecapList->isNotEmpty())
        <div class="bg-white border border-stone-200/90 rounded-2xl shadow-2xs overflow-hidden animate-card delay-150">
            <button type="button" wire:click="$toggle('showProjectRecap')" class="w-full px-5 py-3.5 flex items-center justify-between gap-3 text-left hover:bg-stone-50/80 transition cursor-pointer">
                <div class="flex items-center gap-2.5 min-w-0">
                    <span class="w-7 h-7 rounded-lg bg-[#172620] text-[#E5C185] flex items-center justify-center shrink-0">
                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 0 1 3 19.875v-6.75ZM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V8.625ZM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 0 1-1.125-1.125V4.125Z" />
                        </svg>
                    </span>
                    <div class="min-w-0">
                        <span class="text-xs sm:text-sm font-extrabold text-stone-900 block">Rekap Serapan Biaya per Proyek R&amp;D</span>
                        <span class="text-[11px] text-stone-500 block truncate">Ringkasan total realisasi dana &amp; status kelengkapan nota untuk {{ $projectRecapList->count() }} kelompok proyek/keperluan</span>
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
                                            <button type="button" wire:click="filterByWorkOrder({{ $recap['work_order_id'] }})" class="px-2.5 py-1 rounded-lg border text-[10px] font-bold transition cursor-pointer {{ $filterWorkOrderId === $recap['work_order_id'] ? 'bg-[#172620] border-[#172620] text-white' : 'bg-white border-stone-200 text-stone-700 hover:border-[#172620]' }}">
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
            <div class="flex flex-wrap items-center gap-2">
                <div class="inline-flex p-0.5 rounded-xl bg-stone-200/70 border border-stone-200 overflow-x-auto max-w-full">
                    <button type="button" wire:click="setTab('all')" class="px-3 py-1.5 rounded-lg text-xs font-bold transition cursor-pointer whitespace-nowrap {{ $activeTab === 'all' ? 'bg-white text-[#172620] shadow-2xs' : 'text-stone-600 hover:text-stone-900' }}">Semua</button>
                    <button type="button" wire:click="setTab('anggaran')" class="px-3 py-1.5 rounded-lg text-xs font-bold transition cursor-pointer whitespace-nowrap {{ $activeTab === 'anggaran' ? 'bg-white text-[#172620] shadow-2xs' : 'text-stone-600 hover:text-stone-900' }}">Anggaran</button>
                    <button type="button" wire:click="setTab('pembelian_langsung')" class="px-3 py-1.5 rounded-lg text-xs font-bold transition cursor-pointer whitespace-nowrap {{ $activeTab === 'pembelian_langsung' ? 'bg-white text-[#172620] shadow-2xs' : 'text-stone-600 hover:text-stone-900' }}">Pembelian Langsung</button>
                </div>

                <div class="flex flex-wrap items-center gap-1.5">
                    <button type="button" wire:click="setPaguStatus('safe')" class="h-8.5 px-2.5 rounded-xl border text-xs font-bold inline-flex items-center gap-1.5 transition cursor-pointer {{ $paguStatus === 'safe' ? 'bg-emerald-700 border-emerald-700 text-white shadow-2xs' : 'bg-white border-stone-200 text-stone-600 hover:border-emerald-300 hover:text-emerald-800' }}" title="Anggaran dengan pemakaian di bawah 80% pagu">
                        <span class="w-1.5 h-1.5 rounded-full {{ $paguStatus === 'safe' ? 'bg-white' : 'bg-emerald-500' }}"></span>
                        <span>Aman</span>
                        <span class="px-1.5 py-0.2 rounded-md font-mono text-[10px] {{ $paguStatus === 'safe' ? 'bg-white/20 text-white' : 'bg-emerald-50 text-emerald-800' }}">{{ $safeBudgetCount }}</span>
                    </button>

                    <button type="button" wire:click="setPaguStatus('warning')" class="h-8.5 px-2.5 rounded-xl border text-xs font-bold inline-flex items-center gap-1.5 transition cursor-pointer {{ $paguStatus === 'warning' ? 'bg-amber-600 border-amber-600 text-white shadow-2xs' : 'bg-white border-stone-200 text-stone-600 hover:border-amber-300 hover:text-amber-800' }}" title="Anggaran dengan pemakaian 80% sampai 100% pagu">
                        <span class="w-1.5 h-1.5 rounded-full {{ $paguStatus === 'warning' ? 'bg-white' : 'bg-amber-500' }}"></span>
                        <span>Mendekati Limit</span>
                        <span class="px-1.5 py-0.2 rounded-md font-mono text-[10px] {{ $paguStatus === 'warning' ? 'bg-white/20 text-white' : 'bg-amber-50 text-amber-800' }}">{{ $warningBudgetCount }}</span>
                    </button>

                    <button type="button" wire:click="setPaguStatus('over')" class="h-8.5 px-2.5 rounded-xl border text-xs font-bold inline-flex items-center gap-1.5 transition cursor-pointer {{ $paguStatus === 'over' ? 'bg-red-600 border-red-600 text-white shadow-2xs' : 'bg-white border-stone-200 text-stone-600 hover:border-red-300 hover:text-red-700' }}" title="Anggaran yang pemakaiannya melebihi pagu">
                        <span class="w-1.5 h-1.5 rounded-full {{ $paguStatus === 'over' ? 'bg-white' : 'bg-red-500' }}"></span>
                        <span>Over-Budget</span>
                        <span class="px-1.5 py-0.2 rounded-md font-mono text-[10px] {{ $paguStatus === 'over' ? 'bg-white/20 text-white' : 'bg-red-50 text-red-700' }}">{{ $overBudgetCount }}</span>
                    </button>
                </div>
            </div>

            <div class="flex flex-wrap sm:flex-nowrap items-center gap-2">
                <div class="relative flex-1 sm:w-64">
                    <svg class="w-3.5 h-3.5 text-stone-400 absolute left-3 top-1/2 -translate-y-1/2" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                    </svg>
                    <input wire:model.live.debounce.300ms="search" type="text" placeholder="Cari keperluan, item belanja, nota..." class="w-full h-9 pl-9 pr-3 rounded-xl border border-stone-200 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 focus:border-[#172620] outline-none transition-colors">
                </div>

                <button type="button" wire:click="exportCsv" wire:loading.attr="disabled" wire:target="exportCsv" class="h-9 px-3.5 rounded-xl bg-white hover:bg-emerald-50 border border-stone-200 hover:border-emerald-300 text-xs font-bold text-stone-700 hover:text-emerald-800 inline-flex items-center gap-1.5 transition active:scale-95 cursor-pointer shrink-0 disabled:opacity-60" title="Unduh rekap Excel/CSV sesuai filter aktif">
                    <svg class="w-3.5 h-3.5 text-emerald-700" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5v2.25A2.25 2.25 0 0 0 5.25 21h13.5A2.25 2.25 0 0 0 21 18.75V16.5M16.5 12 12 16.5m0 0L7.5 12m4.5 4.5V3" />
                    </svg>
                    <span wire:loading.remove wire:target="exportCsv">Export CSV</span>
                    <span wire:loading wire:target="exportCsv">Menyiapkan...</span>
                </button>
            </div>
        </div>

        <!-- Baris Filter Lanjutan -->
        <div class="flex flex-wrap items-center gap-2">
            <select wire:model.live="periodFilter" class="h-8.5 px-3 rounded-xl border border-stone-200 bg-white text-xs font-semibold text-stone-700 focus:border-[#172620] outline-none transition-colors cursor-pointer">
                <option value="all">Semua Periode</option>
                <option value="this_month">Bulan Ini</option>
                <option value="last_month">Bulan Lalu</option>
                <option value="this_year">Tahun Ini</option>
                <option value="custom">Pilih Bulan...</option>
            </select>

            @if ($periodFilter === 'custom')
                <input wire:model.live="customMonth" type="month" class="h-8.5 px-2.5 rounded-xl border border-stone-200 bg-white font-mono text-xs font-semibold text-stone-700 focus:border-[#172620] outline-none transition-colors">
            @endif

            <!-- Filter Audit Nota (UPDATED: 4 opsi) -->
            <select
                wire:model.live="receiptFilter"
                class="h-8.5 px-3 rounded-xl border {{ $receiptFilter !== 'all' ? 'border-emerald-700 bg-emerald-50/50 text-emerald-950' : 'border-stone-200 bg-white text-stone-700' }} text-xs font-semibold focus:border-[#172620] outline-none transition-colors cursor-pointer"
            >
                <option value="all">Semua Status Nota</option>
                <option value="with_receipt">Ada Lampiran Nota</option>
                <option value="partial_receipt">Nota Sebagian (Belum Lengkap)</option>
                <option value="missing_receipt">Tanpa Nota (0 Lampiran)</option>
            </select>

            <!-- Filter Peminta -->
            <div x-data="{ open: false, search: '', top: 0, left: 0, selectedId: @entangle('filterPemintaId').live, options: @js($karyawanOptions), get selectedItem() { return this.options.find(o => Number(o.id) === Number(this.selectedId)) || null; }, get filtered() { const q = this.search.trim().toLowerCase(); if (!q) return this.options; return this.options.filter(o => o.name.toLowerCase().includes(q) || o.inisial.toLowerCase().includes(q)); }, toggle() { this.open = !this.open; if (this.open) { this.updatePos(); this.$nextTick(() => this.$refs.filterPemintaInput?.focus()); } }, updatePos() { const rect = this.$refs.triggerBtn.getBoundingClientRect(); const dropdownWidth = 256; this.top = rect.bottom + 6; this.left = Math.min(rect.left, window.innerWidth - dropdownWidth - 12); }, choose(id) { this.selectedId = id; this.search = ''; this.open = false; } }" @scroll.window="if (open) updatePos()" @resize.window="if (open) updatePos()">
                <button x-ref="triggerBtn" type="button" @click="toggle()" class="h-8.5 px-3 rounded-xl border text-xs font-semibold inline-flex items-center justify-between gap-2 min-w-[165px] max-w-[230px] transition-colors cursor-pointer" :class="selectedItem ? 'border-[#172620] bg-[#172620]/5 text-[#172620]' : 'border-stone-200 bg-white text-stone-700 hover:border-stone-300'">
                    <template x-if="selectedItem"><span class="flex items-center gap-1.5 min-w-0"><span class="px-1 py-0.2 rounded bg-[#172620]/10 font-mono text-[10px] font-bold text-[#172620] shrink-0" x-text="selectedItem.inisial"></span><span class="truncate" x-text="selectedItem.name"></span></span></template>
                    <template x-if="!selectedItem"><span class="truncate">Semua Peminta</span></template>
                    <svg class="w-3.5 h-3.5 text-stone-400 shrink-0 transition-transform duration-200" :class="open ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" /></svg>
                </button>
                <template x-teleport="body">
                    <div x-show="open" @click.outside="open = false" x-transition.opacity.duration.150ms :style="`position: fixed; top: ${top}px; left: ${left}px;`" class="w-64 bg-white border border-stone-200 rounded-2xl shadow-2xl z-[9999] overflow-hidden">
                        <div class="p-2 border-b border-stone-100 bg-stone-50">
                            <div class="relative">
                                <svg class="w-3.5 h-3.5 text-stone-400 absolute left-2.5 top-1/2 -translate-y-1/2" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" /></svg>
                                <input x-ref="filterPemintaInput" x-model="search" type="text" placeholder="Cari nama atau inisial..." class="w-full h-8 pl-8 pr-2.5 rounded-lg border border-stone-200 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 focus:border-[#172620] outline-none">
                            </div>
                        </div>
                        <ul class="max-h-52 overflow-y-auto divide-y divide-stone-50 text-xs">
                            <li><button type="button" @click="choose(null)" class="w-full px-3 py-2 text-left flex items-center justify-between hover:bg-stone-100/80 transition cursor-pointer" :class="!selectedId ? 'bg-[#172620]/8 text-[#172620] font-bold' : 'text-stone-600'"><span>Semua Peminta</span><span x-show="!selectedId" class="font-bold">&#10003;</span></button></li>
                            <template x-for="opt in filtered" :key="opt.id">
                                <li><button type="button" @click="choose(opt.id)" class="w-full px-3 py-2 text-left flex items-center justify-between gap-2 hover:bg-stone-100/80 transition cursor-pointer" :class="Number(selectedId) === Number(opt.id) ? 'bg-[#172620]/8 text-[#172620] font-bold' : 'text-stone-700'"><div class="flex items-center gap-2 min-w-0"><span class="px-1.5 py-0.5 rounded bg-stone-100 font-mono text-[10px] font-bold text-stone-700 shrink-0" x-text="opt.inisial"></span><span class="truncate" x-text="opt.name"></span></div><span x-show="Number(selectedId) === Number(opt.id)" class="font-bold shrink-0">&#10003;</span></button></li>
                            </template>
                            <li x-show="filtered.length === 0" class="px-3 py-4 text-center text-stone-400">Karyawan tidak ditemukan</li>
                        </ul>
                    </div>
                </template>
            </div>

            <!-- Filter Pekerjaan R&D -->
            <div x-data="{ open: false, search: '', top: 0, left: 0, selectedId: @entangle('filterWorkOrderId').live, options: @js($workOrderOptions), get selectedItem() { return this.options.find(o => Number(o.id) === Number(this.selectedId)) || null; }, get filtered() { const q = this.search.trim().toLowerCase(); if (!q) return this.options; return this.options.filter(o => o.code.toLowerCase().includes(q) || o.name.toLowerCase().includes(q)); }, toggle() { this.open = !this.open; if (this.open) { this.updatePos(); this.$nextTick(() => this.$refs.filterWoInput?.focus()); } }, updatePos() { const rect = this.$refs.triggerBtn.getBoundingClientRect(); const dropdownWidth = 288; this.top = rect.bottom + 6; this.left = Math.max(12, Math.min(rect.left, window.innerWidth - dropdownWidth - 12)); }, choose(id) { this.selectedId = id; this.search = ''; this.open = false; } }" @scroll.window="if (open) updatePos()" @resize.window="if (open) updatePos()">
                <button x-ref="triggerBtn" type="button" @click="toggle()" class="h-8.5 px-3 rounded-xl border text-xs font-semibold inline-flex items-center justify-between gap-2 min-w-[180px] max-w-[270px] transition-colors cursor-pointer" :class="selectedItem ? 'border-[#9A6F26] bg-amber-50/70 text-amber-950' : 'border-stone-200 bg-white text-stone-700 hover:border-stone-300'">
                    <template x-if="selectedItem"><span class="flex items-center gap-1.5 min-w-0"><span class="font-mono text-[10px] font-bold text-[#9A6F26] shrink-0" x-text="selectedItem.code"></span><span class="truncate" x-text="selectedItem.name"></span></span></template>
                    <template x-if="!selectedItem"><span class="truncate">Semua Tugas R&amp;D</span></template>
                    <svg class="w-3.5 h-3.5 text-stone-400 shrink-0 transition-transform duration-200" :class="open ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" /></svg>
                </button>
                <template x-teleport="body">
                    <div x-show="open" @click.outside="open = false" x-transition.opacity.duration.150ms :style="`position: fixed; top: ${top}px; left: ${left}px;`" class="w-72 bg-white border border-stone-200 rounded-2xl shadow-2xl z-[9999] overflow-hidden">
                        <div class="p-2 border-b border-stone-100 bg-stone-50">
                            <div class="relative">
                                <svg class="w-3.5 h-3.5 text-stone-400 absolute left-2.5 top-1/2 -translate-y-1/2" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" /></svg>
                                <input x-ref="filterWoInput" x-model="search" type="text" placeholder="Cari kode tiket atau nama tugas..." class="w-full h-8 pl-8 pr-2.5 rounded-lg border border-stone-200 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 focus:border-[#172620] outline-none">
                            </div>
                        </div>
                        <ul class="max-h-52 overflow-y-auto divide-y divide-stone-50 text-xs">
                            <li><button type="button" @click="choose(null)" class="w-full px-3 py-2 text-left flex items-center justify-between hover:bg-stone-100/80 transition cursor-pointer" :class="!selectedId ? 'bg-amber-50/80 text-amber-950 font-bold' : 'text-stone-600'"><span>Semua Tugas R&amp;D</span><span x-show="!selectedId" class="font-bold">&#10003;</span></button></li>
                            <template x-for="opt in filtered" :key="opt.id">
                                <li><button type="button" @click="choose(opt.id)" class="w-full px-3 py-2 text-left flex items-center justify-between gap-2 hover:bg-stone-100/80 transition cursor-pointer" :class="Number(selectedId) === Number(opt.id) ? 'bg-amber-50/80 text-amber-950 font-bold' : 'text-stone-700'"><div class="flex items-center gap-2 min-w-0"><span class="font-mono text-[10px] font-bold text-[#9A6F26] shrink-0" x-text="opt.code"></span><span class="truncate" x-text="opt.name"></span></div><span x-show="Number(selectedId) === Number(opt.id)" class="font-bold shrink-0">&#10003;</span></button></li>
                            </template>
                            <li x-show="filtered.length === 0" class="px-3 py-4 text-center text-stone-400">Tugas tidak ditemukan</li>
                        </ul>
                    </div>
                </template>
            </div>

            @if ($activeTab !== 'all' || $paguStatus !== 'all' || $receiptFilter !== 'all' || $search !== '' || $periodFilter !== 'all' || $filterPemintaId || $filterWorkOrderId)
                <button type="button" wire:click="resetFilters" class="h-8.5 px-2.5 rounded-xl text-[11px] font-bold text-stone-500 hover:text-red-600 hover:bg-red-50 transition cursor-pointer">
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
                $receiptCount = $budget->items->whereNotNull('receipt_path')->where('receipt_path', '!=', '')->count();
                $totalItemsCount = $budget->items->count();
                $isNearLimit = $budget->type === 'anggaran' && $sisa >= 0 && $rawPercent >= 80;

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
                            @if ($receiptCount === 0)
                                <span class="inline-flex items-center px-1.5 py-0.5 rounded bg-stone-100 text-stone-500 font-mono text-[10px]" title="Belum ada nota terlampir">
                                    Tanpa Nota
                                </span>
                            @elseif ($receiptCount < $totalItemsCount)
                                <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-amber-50 text-amber-800 border border-amber-200/80 font-mono text-[10px] font-bold" title="{{ $receiptCount }} dari {{ $totalItemsCount }} item memiliki bukti nota">
                                    Nota Sebagian ({{ $receiptCount }}/{{ $totalItemsCount }})
                                </span>
                            @else
                                <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-emerald-50 text-emerald-700 border border-emerald-200/80 font-mono text-[10px] font-bold" title="Semua item memiliki bukti nota">
                                    Nota Lengkap ({{ $receiptCount }}/{{ $totalItemsCount }})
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
                                <button type="button" @click.stop wire:click.stop="filterByPeminta({{ $budget->peminta->id }})" class="inline-flex items-center gap-1.5 hover:underline cursor-pointer" title="Filter catatan milik {{ $budget->peminta->name }}">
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
                                <button type="button" @click.stop wire:click.stop="filterByWorkOrder({{ $budget->workOrder->id }})" class="h-7.5 px-2 rounded-lg border text-[10px] font-bold transition cursor-pointer shrink-0 {{ $filterWorkOrderId === $budget->workOrder->id ? 'bg-[#9A6F26] border-[#9A6F26] text-white' : 'bg-white border-stone-200 text-stone-500 hover:text-stone-800' }}" title="Filter berdasarkan tugas ini">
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
                            <button type="button" @click.stop wire:click.stop="confirmDelete({{ $budget->id }})" class="relative z-10 inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg bg-red-50/70 hover:bg-red-100 border border-transparent hover:border-red-200 text-[11px] font-bold text-red-600 transition-all active:scale-95 cursor-pointer" title="Hapus Catatan">
                                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" />
                                </svg>
                                <span>Hapus</span>
                            </button>
                        @endif

                        <button type="button" @click.stop wire:click.stop="openDetail({{ $budget->id }})" class="group inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-[#13201B] hover:bg-[#1E332B] text-[11px] font-bold text-white shadow-2xs transition-all active:scale-95 cursor-pointer">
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
            x-data="{ formOpen: false, closeForm() { this.formOpen = false; } }"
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

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div>
                            <label class="block text-xs font-bold text-stone-800 mb-1.5">Keperluan <span class="text-red-500">*</span></label>
                            <input wire:model="title" type="text" placeholder="Contoh: Belanja komponen prototipe" class="w-full h-10 px-3.5 rounded-xl border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 transition-colors">
                            @error('title') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                        </div>

                        <div wire:key="peminta-select-{{ $formResetKey }}" class="relative" x-data="{ open: false, search: '', selectedId: @entangle('peminta_id'), options: @js($karyawanOptions), get selectedItem() { return this.options.find(o => Number(o.id) === Number(this.selectedId)) || null; }, get filtered() { const q = this.search.trim().toLowerCase(); if (!q) return this.options; return this.options.filter(o => o.name.toLowerCase().includes(q) || o.inisial.toLowerCase().includes(q)); }, choose(opt) { this.selectedId = opt.id; this.search = ''; this.open = false; } }" @click.outside="open = false">
                            <label class="block text-xs font-bold text-stone-800 mb-1.5">Peminta <span class="text-red-500">*</span></label>
                            <button type="button" @click="open = !open; $nextTick(() => { if (open) $refs.pemintaSearch?.focus() })" class="w-full h-10 px-3.5 rounded-xl border border-stone-300/90 bg-white text-xs text-left flex items-center justify-between gap-2 hover:border-stone-400 focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 outline-none transition-colors cursor-pointer">
                                <template x-if="selectedItem"><span class="flex items-center gap-2 min-w-0"><span class="px-1.5 py-0.5 rounded-md bg-[#172620]/10 font-mono text-[10px] font-bold text-[#172620] shrink-0" x-text="selectedItem.inisial"></span><span class="truncate font-semibold text-stone-900" x-text="selectedItem.name"></span></span></template>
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
                                        <li><button type="button" @click="choose(opt)" class="w-full px-3.5 py-2.5 text-left flex items-center justify-between gap-2 hover:bg-stone-100/80 transition cursor-pointer" :class="Number(selectedId) === Number(opt.id) ? 'bg-[#172620]/8 text-[#172620] font-bold' : 'text-stone-700'"><div class="flex items-center gap-2 min-w-0"><span class="px-1.5 py-0.5 rounded bg-stone-100 font-mono text-[10px] font-bold text-stone-700 shrink-0" x-text="opt.inisial"></span><span class="truncate" x-text="opt.name"></span></div><span x-show="Number(selectedId) === Number(opt.id)" class="text-[#172620] font-bold shrink-0">&#10003;</span></button></li>
                                    </template>
                                    <li x-show="filtered.length === 0" class="px-3 py-4 text-center text-stone-400">Karyawan tidak ditemukan</li>
                                </ul>
                            </div>
                            @error('peminta_id') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                        <div class="{{ $type === 'pembelian_langsung' ? 'opacity-50 pointer-events-none' : '' }}">
                            <label class="block text-xs font-bold text-stone-800 mb-1.5">Batas Anggaran {!! $type === 'anggaran' ? '<span class="text-red-500">*</span>' : '' !!}</label>
                            <div class="relative">
                                <span class="absolute left-3.5 top-1/2 -translate-y-1/2 text-xs font-bold text-stone-400 pointer-events-none">Rp</span>
                                <input
                                    wire:model.live.debounce.300ms="limit_amount"
                                    type="text"
                                    inputmode="numeric"
                                    x-on:input="$el.value = $el.value.replace(/[^0-9]/g, '').replace(/\B(?=(\d{3})+(?!\d))/g, '.')"
                                    placeholder="0"
                                    class="w-full h-10 pl-9 pr-3.5 rounded-xl border border-stone-300/90 bg-white font-mono text-base sm:text-xs font-bold text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 transition-colors"
                                >
                            </div>
                            @error('limit_amount') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                        </div>

                        <div wire:key="wo-select-{{ $formResetKey }}" class="relative" x-data="{ open: false, search: '', selectedId: @entangle('work_order_id'), options: @js($workOrderOptions), get selectedItem() { return this.options.find(o => Number(o.id) === Number(this.selectedId)) || null; }, get filtered() { const q = this.search.trim().toLowerCase(); if (!q) return this.options; return this.options.filter(o => o.code.toLowerCase().includes(q) || o.name.toLowerCase().includes(q)); }, choose(opt) { this.selectedId = opt.id; this.search = ''; this.open = false; } }" @click.outside="open = false">
                            <label class="block text-xs font-bold text-stone-800 mb-1.5">Tugas R&amp;D (Opsional)</label>
                            <button type="button" @click="open = !open; $nextTick(() => { if (open) $refs.woSearch?.focus() })" class="w-full h-10 px-3.5 rounded-xl border border-stone-300/90 bg-white text-xs text-left flex items-center justify-between gap-2 hover:border-stone-400 focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 outline-none transition-colors cursor-pointer">
                                <template x-if="selectedItem"><span class="flex items-center gap-1.5 min-w-0"><span class="font-mono text-[10px] font-bold text-[#9A6F26] shrink-0" x-text="selectedItem.code"></span><span class="truncate font-semibold text-stone-900" x-text="selectedItem.name"></span></span></template>
                                <template x-if="!selectedItem"><span class="text-stone-400 truncate">Tautkan ke tugas R&amp;D...</span></template>
                                <svg class="w-4 h-4 text-stone-400 shrink-0 transition-transform duration-200" :class="open ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" /></svg>
                            </button>
                            <div x-show="open" x-transition class="absolute left-0 right-0 top-full mt-1.5 bg-white border border-stone-200 rounded-2xl shadow-xl z-50 overflow-hidden">
                                <div class="p-2 border-b border-stone-100 bg-stone-50">
                                    <div class="relative">
                                        <svg class="w-3.5 h-3.5 text-stone-400 absolute left-2.5 top-1/2 -translate-y-1/2" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" /></svg>
                                        <input x-ref="woSearch" x-model="search" type="text" placeholder="Cari kode tiket atau nama tugas..." class="w-full h-8 pl-8 pr-2.5 rounded-lg border border-stone-200 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 focus:border-[#172620] outline-none">
                                    </div>
                                </div>
                                <ul class="max-h-44 overflow-y-auto divide-y divide-stone-50 text-xs">
                                    <li><button type="button" @click="choose({id: null})" class="w-full px-3.5 py-2.5 text-left flex items-center justify-between hover:bg-stone-100/80 transition cursor-pointer" :class="!selectedId ? 'bg-amber-50/80 text-amber-950 font-bold' : 'text-stone-600'"><span>Tanpa Tugas R&amp;D</span><span x-show="!selectedId" class="font-bold">&#10003;</span></button></li>
                                    <template x-for="opt in filtered" :key="opt.id">
                                        <li><button type="button" @click="choose(opt)" class="w-full px-3.5 py-2.5 text-left flex items-center justify-between gap-2 hover:bg-stone-100/80 transition cursor-pointer" :class="Number(selectedId) === Number(opt.id) ? 'bg-amber-50/80 text-amber-950 font-bold' : 'text-stone-700'"><div class="flex items-center gap-2 min-w-0"><span class="font-mono text-[10px] font-bold text-[#9A6F26] shrink-0" x-text="opt.code"></span><span class="truncate" x-text="opt.name"></span></div><span x-show="Number(selectedId) === Number(opt.id)" class="font-bold shrink-0">&#10003;</span></button></li>
                                    </template>
                                    <li x-show="filtered.length === 0" class="px-3 py-4 text-center text-stone-400">Tugas tidak ditemukan</li>
                                </ul>
                            </div>
                            @error('work_order_id') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-stone-800 mb-1.5">Catatan Umum (Opsional)</label>
                        <textarea wire:model="notes" rows="2" placeholder="Keterangan tambahan mengenai pencatatan ini..." class="w-full p-3 rounded-xl border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] focus:ring-3 focus:ring-[#172620]/10 transition-colors"></textarea>
                        @error('notes') <p class="text-[11px] text-red-600 mt-1 font-medium">{{ $message }}</p> @enderror
                    </div>

                    <!-- Rincian Item -->
                    <div class="pt-3 border-t border-stone-100 space-y-3">
                        <div class="flex items-center justify-between">
                            <div>
                                <h4 class="text-xs font-bold text-stone-900">Rincian Item &amp; Bukti Nota</h4>
                                <p class="text-[11px] text-stone-500">Tambahkan item pengeluaran beserta nominalnya (opsional lampirkan foto/PDF nota).</p>
                            </div>
                            <button type="button" wire:click="addItemRow" class="h-8 px-3 rounded-lg bg-stone-100 hover:bg-stone-200 text-[11px] font-bold text-stone-800 inline-flex items-center gap-1.5 transition active:scale-95 cursor-pointer shrink-0">
                                <span>+ Tambah Baris</span>
                            </button>
                        </div>

                        <div class="space-y-2.5">
                            @foreach ($items as $i => $row)
                                <div wire:key="item-row-{{ $row['_uid'] ?? $i }}" class="p-3 rounded-xl border border-stone-200 bg-stone-50/70 space-y-2">
                                    <div class="flex items-start gap-2">
                                        <div class="flex-1 grid grid-cols-1 sm:grid-cols-12 gap-2">
                                            <div class="sm:col-span-5">
                                                <input wire:model="items.{{ $i }}.item_name" type="text" placeholder="Nama item" class="w-full h-9 px-3 rounded-lg border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] transition-colors">
                                                @error("items.{$i}.item_name") <p class="text-[11px] text-red-600 mt-1">{{ $message }}</p> @enderror
                                            </div>
                                            <div class="sm:col-span-3">
                                                <div class="relative">
                                                    <span class="absolute left-2.5 top-1/2 -translate-y-1/2 text-[11px] font-bold text-stone-400 pointer-events-none">Rp</span>
                                                    <input
                                                        wire:model="items.{{ $i }}.amount"
                                                        type="text"
                                                        inputmode="numeric"
                                                        x-on:input="$el.value = $el.value.replace(/[^0-9]/g, '').replace(/\B(?=(\d{3})+(?!\d))/g, '.')"
                                                        placeholder="0"
                                                        class="w-full h-9 pl-7 pr-2.5 rounded-lg border border-stone-300/90 bg-white font-mono text-base sm:text-xs font-bold text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] transition-colors"
                                                    >
                                                </div>
                                                @error("items.{$i}.amount") <p class="text-[11px] text-red-600 mt-1">{{ $message }}</p> @enderror
                                            </div>
                                            <div class="sm:col-span-4">
                                                <input wire:model="items.{{ $i }}.note" type="text" placeholder="Catatan item (opsional)" class="w-full h-9 px-3 rounded-lg border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] transition-colors">
                                                @error("items.{$i}.note") <p class="text-[11px] text-red-600 mt-1">{{ $message }}</p> @enderror
                                            </div>
                                        </div>

                                        @if (count($items) > 1)
                                            <button type="button" wire:click="removeItemRow({{ $i }})" class="w-9 h-9 rounded-lg border border-stone-200 bg-white hover:bg-red-50 hover:border-red-200 text-stone-400 hover:text-red-600 flex items-center justify-center transition active:scale-95 cursor-pointer shrink-0" title="Hapus baris item">
                                                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" /></svg>
                                            </button>
                                        @endif
                                    </div>

                                    <!-- Lampiran Nota per Item -->
                                    <div class="flex flex-wrap items-center gap-2 pt-1">
                                        <label class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg bg-white hover:bg-stone-100 border border-stone-200 text-[11px] font-semibold text-stone-700 transition cursor-pointer">
                                            <svg class="w-3.5 h-3.5 text-stone-500" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m18.375 12.739-7.693 7.693a4.5 4.5 0 0 1-6.364-6.364l10.94-10.94A3 3 0 1 1 19.5 7.372L8.552 18.32m.009-.01-.01.01m5.699-9.941-7.81 7.81a1.5 1.5 0 0 0 2.112 2.13" /></svg>
                                            <span>{{ ! empty($row['receipt_path']) ? 'Ganti Nota' : 'Lampirkan Nota' }}</span>
                                            <input type="file" wire:model="itemReceipts.{{ $i }}" accept="image/jpeg,image/png,image/webp,application/pdf" class="hidden">
                                        </label>

                                        <span wire:loading wire:target="itemReceipts.{{ $i }}" class="text-[11px] text-amber-700 font-medium">Mengunggah...</span>

                                        @if (! empty($row['receipt_path']) && empty($row['remove_receipt']))
                                            <a href="{{ Storage::disk('public')->url($row['receipt_path']) }}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 px-2 py-1 rounded-md bg-emerald-50 border border-emerald-200 text-[10px] font-bold text-emerald-800 hover:bg-emerald-100 transition">
                                                <span>Lihat Nota Tersimpan</span>
                                            </a>
                                            <button type="button" wire:click="markFormItemReceiptRemoved({{ $i }})" class="inline-flex items-center px-2 py-1 rounded-md bg-red-50 border border-red-200 text-[10px] font-bold text-red-700 hover:bg-red-100 transition cursor-pointer">
                                                Hapus Nota
                                            </button>
                                        @elseif (! empty($row['remove_receipt']))
                                            <span class="inline-flex items-center px-2 py-1 rounded-md bg-amber-50 border border-amber-200 text-[10px] font-bold text-amber-800">Nota akan dihapus saat disimpan</span>
                                        @else
                                            <span class="text-[11px] text-stone-400">Belum ada nota</span>
                                        @endif
                                    </div>
                                    @error("itemReceipts.{$i}") <p class="text-[11px] text-red-600 mt-1">{{ $message }}</p> @enderror
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>

                <!-- Footer Modal -->
                <div class="px-5 sm:px-6 py-3.5 border-t border-stone-100 bg-stone-50/80 flex items-center justify-end gap-2.5 shrink-0">
                    <button type="button" @click="closeForm()" class="h-10 px-4 rounded-xl border border-stone-300 bg-white hover:bg-stone-100 text-stone-700 text-xs font-semibold transition cursor-pointer">
                        Batal
                    </button>
                    <button type="button" wire:click="save" wire:loading.attr="disabled" wire:target="save, itemReceipts" class="h-10 px-5 rounded-xl bg-[#172620] hover:bg-[#21362D] active:scale-95 text-white text-xs font-bold inline-flex items-center gap-2 transition disabled:opacity-60 cursor-pointer shadow-sm">
                        <span wire:loading.remove wire:target="save">{{ $editingId ? 'Simpan Perubahan' : 'Simpan Catatan' }}</span>
                        <span wire:loading wire:target="save">Menyimpan...</span>
                    </button>
                </div>
            </div>
        </div>
    @endteleport

    <!-- MODAL DETAIL & ITEM MANAGEMENT -->
    @teleport('body')
        <div
            x-data="{ detailOpen: @entangle('showDetailModal').live }"
            x-show="detailOpen"
            @keydown.escape.window="if (detailOpen) $wire.set('showDetailModal', false)"
            @click.self="$wire.set('showDetailModal', false)"
            x-transition:enter="transition ease-out duration-150"
            x-transition:enter-start="opacity-0"
            x-transition:enter-end="opacity-100"
            x-transition:leave="transition ease-in duration-120"
            x-transition:leave-start="opacity-100"
            x-transition:leave-end="opacity-0"
            style="display: none; z-index: 9998;"
            class="fixed inset-0 flex items-center justify-center bg-stone-950/60 p-3 sm:p-4 overflow-y-auto"
        >
            @if ($selectedBudget)
                <div
                    x-show="detailOpen"
                    x-transition:enter="transition ease-out duration-200"
                    x-transition:enter-start="opacity-0 scale-95 translate-y-2"
                    x-transition:enter-end="opacity-100 scale-100 translate-y-0"
                    x-transition:leave="transition ease-in duration-120"
                    x-transition:leave-start="opacity-100 scale-100 translate-y-0"
                    x-transition:leave-end="opacity-0 scale-95 translate-y-2"
                    style="max-height: 92vh;"
                    class="bg-white border border-stone-200/90 rounded-3xl w-full max-w-3xl shadow-2xl flex flex-col my-auto overflow-hidden"
                >
                    <!-- Header Detail -->
                    <div class="px-5 sm:px-6 py-4 border-b border-stone-100 flex items-start justify-between gap-4 bg-gradient-to-r from-stone-50/90 via-white to-emerald-50/30 shrink-0">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-mono text-[11px] font-bold text-stone-500">{{ $selectedBudget->code }}</span>
                                @if ($selectedBudget->type === 'anggaran')
                                    <span class="px-2 py-0.5 rounded-md text-[10px] font-bold bg-amber-50 text-amber-800 border border-amber-200">Anggaran</span>
                                @else
                                    <span class="px-2 py-0.5 rounded-md text-[10px] font-bold bg-sky-50 text-sky-800 border border-sky-200">Pembelian Langsung</span>
                                @endif
                            </div>
                            <h3 class="text-base font-extrabold text-stone-900 tracking-tight mt-1 truncate">{{ $selectedBudget->title }}</h3>
                            <p class="text-[11px] text-stone-500 mt-0.5">
                                Peminta: <strong class="text-stone-800">{{ $selectedBudget->peminta?->name ?? '—' }}</strong>
                                @if ($selectedBudget->workOrder)
                                    &middot; {{ $selectedBudget->workOrder->ticket_code }}
                                @endif
                            </p>
                        </div>
                        <button type="button" wire:click="$set('showDetailModal', false)" class="group w-8 h-8 rounded-xl border border-stone-200 bg-white text-stone-400 hover:text-stone-900 hover:border-stone-300 hover:bg-stone-50 active:scale-90 flex items-center justify-center transition-all duration-200 cursor-pointer shrink-0" title="Tutup">
                            <svg class="w-4 h-4 transition-transform duration-300 group-hover:rotate-90" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12" /></svg>
                        </button>
                    </div>

                    <!-- Body Detail -->
                    <div class="p-4 sm:p-6 space-y-4 overflow-y-auto">
                        <!-- Ringkasan Angka -->
                        <div class="grid grid-cols-3 gap-3">
                            <div class="rounded-xl bg-stone-50 border border-stone-200/80 p-3">
                                <span class="text-[10px] uppercase tracking-wider font-mono text-stone-500 block">Batas</span>
                                <p class="font-mono text-sm font-extrabold text-stone-900 mt-1">
                                    Rp {{ number_format((int) $selectedBudget->limit_amount, 0, ',', '.') }}
                                </p>
                            </div>
                            <div class="rounded-xl bg-amber-50/60 border border-amber-200/80 p-3">
                                <span class="text-[10px] uppercase tracking-wider font-mono text-stone-500 block">Terpakai</span>
                                <p class="font-mono text-sm font-extrabold text-amber-800 mt-1">
                                    Rp {{ number_format((int) $selectedBudget->items->sum('amount'), 0, ',', '.') }}
                                </p>
                            </div>
                            <div class="rounded-xl {{ ((int) $selectedBudget->limit_amount - (int) $selectedBudget->items->sum('amount')) < 0 ? 'bg-red-50 border-red-200' : 'bg-emerald-50 border-emerald-200' }} p-3">
                                <span class="text-[10px] uppercase tracking-wider font-mono text-stone-500 block">
                                    {{ ((int) $selectedBudget->limit_amount - (int) $selectedBudget->items->sum('amount')) < 0 ? 'Defisit' : 'Sisa' }}
                                </span>
                                <p class="font-mono text-sm font-extrabold {{ ((int) $selectedBudget->limit_amount - (int) $selectedBudget->items->sum('amount')) < 0 ? 'text-red-700' : 'text-emerald-700' }} mt-1">
                                    Rp {{ number_format(abs((int) $selectedBudget->limit_amount - (int) $selectedBudget->items->sum('amount')), 0, ',', '.') }}
                                </p>
                            </div>
                        </div>

                        @if ($selectedBudget->notes)
                            <div class="rounded-xl bg-stone-50 border border-stone-200/80 p-3.5 text-xs text-stone-700 leading-relaxed">
                                {{ $selectedBudget->notes }}
                            </div>
                        @endif

                        <!-- Daftar Item -->
                        <div class="space-y-2.5">
                            <div class="flex items-center justify-between">
                                <h4 class="text-xs font-bold text-stone-900">Rincian Item ({{ $selectedBudget->items->count() }})</h4>
                            </div>

                            <div class="space-y-2">
                                @foreach ($selectedBudget->items as $item)
                                    <div wire:key="detail-item-{{ $item->id }}" class="p-3 rounded-xl border border-stone-200 bg-white space-y-2">
                                        @if ($editingItemId === $item->id)
                                            <div class="space-y-2">
                                                <div class="grid grid-cols-1 sm:grid-cols-12 gap-2">
                                                    <div class="sm:col-span-6">
                                                        <input wire:model="editItemName" type="text" placeholder="Nama item" class="w-full h-9 px-3 rounded-lg border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 outline-none focus:border-[#172620] transition-colors">
                                                        @error('editItemName') <p class="text-[11px] text-red-600 mt-1">{{ $message }}</p> @enderror
                                                    </div>
                                                    <div class="sm:col-span-3">
                                                        <div class="relative">
                                                            <span class="absolute left-2.5 top-1/2 -translate-y-1/2 text-[11px] font-bold text-stone-400 pointer-events-none">Rp</span>
                                                            <input wire:model="editItemAmount" type="text" inputmode="numeric" x-on:input="$el.value = $el.value.replace(/[^0-9]/g, '').replace(/\B(?=(\d{3})+(?!\d))/g, '.')" class="w-full h-9 pl-7 pr-2.5 rounded-lg border border-stone-300/90 bg-white font-mono text-base sm:text-xs font-bold text-stone-900 outline-none focus:border-[#172620] transition-colors">
                                                        </div>
                                                        @error('editItemAmount') <p class="text-[11px] text-red-600 mt-1">{{ $message }}</p> @enderror
                                                    </div>
                                                    <div class="sm:col-span-3">
                                                        <input wire:model="editItemNote" type="text" placeholder="Catatan" class="w-full h-9 px-3 rounded-lg border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 outline-none focus:border-[#172620] transition-colors">
                                                        @error('editItemNote') <p class="text-[11px] text-red-600 mt-1">{{ $message }}</p> @enderror
                                                    </div>
                                                </div>
                                                <div class="flex items-center gap-2">
                                                    <label class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg bg-white hover:bg-stone-100 border border-stone-200 text-[11px] font-semibold text-stone-700 transition cursor-pointer">
                                                        <span>Lampirkan Nota Baru</span>
                                                        <input type="file" wire:model="editItemReceipt" accept="image/jpeg,image/png,image/webp,application/pdf" class="hidden">
                                                    </label>
                                                    @if ($editItemExistingReceipt && ! $removeEditItemReceipt)
                                                        <button type="button" wire:click="$set('removeEditItemReceipt', true)" class="text-[11px] font-bold text-red-600 hover:underline cursor-pointer">Hapus Nota</button>
                                                    @endif
                                                    @if ($removeEditItemReceipt)
                                                        <button type="button" wire:click="$set('removeEditItemReceipt', false)" class="text-[11px] font-bold text-amber-700 hover:underline cursor-pointer">Batal Hapus</button>
                                                    @endif
                                                    <span wire:loading wire:target="editItemReceipt" class="text-[11px] text-amber-700 font-medium">Mengunggah...</span>
                                                </div>
                                                @error('editItemReceipt') <p class="text-[11px] text-red-600 mt-1">{{ $message }}</p> @enderror
                                                <div class="flex items-center justify-end gap-2 pt-1">
                                                    <button type="button" wire:click="cancelEditItem" class="h-8 px-3 rounded-lg border border-stone-300 bg-white hover:bg-stone-100 text-stone-700 text-[11px] font-semibold transition cursor-pointer">Batal</button>
                                                    <button type="button" wire:click="updateExpenseItem" class="h-8 px-3 rounded-lg bg-[#172620] hover:bg-[#21362D] text-white text-[11px] font-bold transition cursor-pointer">Simpan Perubahan</button>
                                                </div>
                                            </div>
                                        @else
                                            <div class="flex items-start justify-between gap-2">
                                                <div class="min-w-0">
                                                    <p class="text-xs font-bold text-stone-900 truncate">{{ $item->item_name }}</p>
                                                    @if ($item->note)
                                                        <p class="text-[11px] text-stone-500 mt-0.5">{{ $item->note }}</p>
                                                    @endif
                                                    <p class="text-[11px] text-stone-400 mt-0.5 font-mono">
                                                        {{ $item->created_at?->timezone('Asia/Jakarta')->format('d M Y, H:i') }} WIB
                                                    </p>
                                                </div>
                                                <div class="text-right shrink-0">
                                                    <p class="font-mono text-xs font-extrabold text-stone-900">Rp {{ number_format((int) $item->amount, 0, ',', '.') }}</p>
                                                </div>
                                            </div>
                                            <div class="flex flex-wrap items-center gap-2 pt-1">
                                                @if ($item->receipt_path)
                                                    <button type="button" wire:click="$dispatch('open-receipt-lightbox', { url: '{{ Storage::disk('public')->url($item->receipt_path) }}', title: '{{ e($item->item_name) }}' })" class="inline-flex items-center gap-1 px-2 py-1 rounded-md bg-emerald-50 border border-emerald-200 text-[10px] font-bold text-emerald-800 hover:bg-emerald-100 transition cursor-pointer">
                                                        Lihat Nota
                                                    </button>
                                                @else
                                                    <span class="inline-flex items-center px-2 py-0.5 rounded bg-stone-100 text-stone-500 text-[10px] font-semibold">Tanpa Nota</span>
                                                @endif

                                                <button type="button" wire:click="startEditItem({{ $item->id }})" class="text-[11px] font-semibold text-stone-600 hover:text-stone-900 hover:underline cursor-pointer">Edit</button>
                                                <button type="button" wire:click="confirmDeleteItem({{ $item->id }})" class="text-[11px] font-semibold text-red-600 hover:text-red-700 hover:underline cursor-pointer">Hapus</button>
                                            </div>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </div>

                        <!-- Form Tambah Item Baru -->
                        <div class="pt-3 border-t border-stone-100 space-y-2.5">
                            <h4 class="text-xs font-bold text-stone-900">Tambah Item Pengeluaran</h4>
                            <div wire:key="add-item-form-{{ $detailItemResetKey }}" class="grid grid-cols-1 sm:grid-cols-12 gap-2">
                                <div class="sm:col-span-5">
                                    <input wire:model="newItemName" type="text" placeholder="Nama item baru" class="w-full h-9 px-3 rounded-lg border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] transition-colors">
                                    @error('newItemName') <p class="text-[11px] text-red-600 mt-1">{{ $message }}</p> @enderror
                                </div>
                                <div class="sm:col-span-3">
                                    <div class="relative">
                                        <span class="absolute left-2.5 top-1/2 -translate-y-1/2 text-[11px] font-bold text-stone-400 pointer-events-none">Rp</span>
                                        <input wire:model="newItemAmount" type="text" inputmode="numeric" x-on:input="$el.value = $el.value.replace(/[^0-9]/g, '').replace(/\B(?=(\d{3})+(?!\d))/g, '.')" placeholder="0" class="w-full h-9 pl-7 pr-2.5 rounded-lg border border-stone-300/90 bg-white font-mono text-base sm:text-xs font-bold text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] transition-colors">
                                    </div>
                                    @error('newItemAmount') <p class="text-[11px] text-red-600 mt-1">{{ $message }}</p> @enderror
                                </div>
                                <div class="sm:col-span-4">
                                    <input wire:model="newItemNote" type="text" placeholder="Catatan (opsional)" class="w-full h-9 px-3 rounded-lg border border-stone-300/90 bg-white text-base sm:text-xs text-stone-900 placeholder:text-stone-400 outline-none focus:border-[#172620] transition-colors">
                                    @error('newItemNote') <p class="text-[11px] text-red-600 mt-1">{{ $message }}</p> @enderror
                                </div>
                            </div>
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <label class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg bg-white hover:bg-stone-100 border border-stone-200 text-[11px] font-semibold text-stone-700 transition cursor-pointer">
                                    <svg class="w-3.5 h-3.5 text-stone-500" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m18.375 12.739-7.693 7.693a4.5 4.5 0 0 1-6.364-6.364l10.94-10.94A3 3 0 1 1 19.5 7.372L8.552 18.32m.009-.01-.01.01m5.699-9.941-7.81 7.81a1.5 1.5 0 0 0 2.112 2.13" /></svg>
                                    <span>{{ $newItemReceipt ? 'Nota siap diunggah' : 'Lampirkan Nota (Opsional)' }}</span>
                                    <input type="file" wire:model="newItemReceipt" accept="image/jpeg,image/png,image/webp,application/pdf" class="hidden">
                                </label>
                                <span wire:loading wire:target="newItemReceipt" class="text-[11px] text-amber-700 font-medium">Mengunggah...</span>
                                <button type="button" wire:click="addExpenseItem" wire:loading.attr="disabled" wire:target="addExpenseItem, newItemReceipt" class="h-9 px-4 rounded-xl bg-[#172620] hover:bg-[#21362D] active:scale-95 text-white text-xs font-bold transition disabled:opacity-60 cursor-pointer">
                                    <span wire:loading.remove wire:target="addExpenseItem">+ Tambah Item</span>
                                    <span wire:loading wire:target="addExpenseItem">Menyimpan...</span>
                                </button>
                            </div>
                            @error('newItemReceipt') <p class="text-[11px] text-red-600 mt-1">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <!-- Footer Detail -->
                    <div class="px-5 sm:px-6 py-3.5 border-t border-stone-100 bg-stone-50/80 flex flex-wrap items-center justify-between gap-2.5 shrink-0">
                        <div class="flex items-center gap-2">
                            @if ($this->canManageBudget($selectedBudget))
                                <button type="button" wire:click="confirmDelete({{ $selectedBudget->id }})" class="h-9 px-3.5 rounded-xl border border-red-200 bg-red-50 hover:bg-red-100 text-red-700 text-xs font-bold inline-flex items-center gap-1.5 transition active:scale-95 cursor-pointer">
                                    Hapus Catatan
                                </button>
                            @endif
                            <button type="button" wire:click="openEditModal({{ $selectedBudget->id }})" class="h-9 px-3.5 rounded-xl border border-stone-300 bg-white hover:bg-stone-100 text-stone-800 text-xs font-bold transition active:scale-95 cursor-pointer">
                                Edit Info Utama
                            </button>
                        </div>
                        <button type="button" wire:click="$set('showDetailModal', false)" class="h-9 px-4 rounded-xl bg-[#172620] hover:bg-[#21362D] text-white text-xs font-bold transition cursor-pointer">
                            Tutup
                        </button>
                    </div>
                </div>
            @endif
        </div>
    @endteleport

    <!-- MODAL KONFIRMASI HAPUS CATATAN -->
    @teleport('body')
        <div
            x-data="{ deleteOpen: @entangle('showDeleteModal').live }"
            x-show="deleteOpen"
            x-transition.opacity.duration.150ms
            @click.self="$wire.set('showDeleteModal', false)"
            style="display: none; z-index: 9999;"
            class="fixed inset-0 flex items-center justify-center bg-stone-950/60 p-4"
        >
            <div x-show="deleteOpen" x-transition class="w-full max-w-sm rounded-2xl bg-white border border-stone-200 shadow-2xl overflow-hidden">
                <div class="p-5 space-y-3">
                    <div class="w-10 h-10 rounded-xl bg-red-50 border border-red-100 text-red-600 flex items-center justify-center">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" /></svg>
                    </div>
                    <div>
                        <h3 class="text-base font-bold text-stone-900">Hapus Catatan?</h3>
                        <p class="text-xs text-stone-500 mt-1 leading-relaxed">
                            Catatan <strong class="text-stone-800">{{ $deletingCode }}</strong> — {{ $deletingTitle }} beserta seluruh item &amp; nota di dalamnya akan dihapus permanen.
                        </p>
                    </div>
                </div>
                <div class="px-5 py-3.5 bg-stone-50 border-t border-stone-200/80 flex items-center justify-end gap-2.5">
                    <button type="button" wire:click="$set('showDeleteModal', false)" class="h-9 px-4 rounded-xl border border-stone-300 bg-white hover:bg-stone-100 text-stone-700 text-xs font-semibold transition cursor-pointer">Batal</button>
                    <button type="button" wire:click="executeDelete" class="h-9 px-4 rounded-xl bg-red-600 hover:bg-red-700 active:scale-95 text-white text-xs font-bold transition cursor-pointer shadow-2xs">Ya, Hapus</button>
                </div>
            </div>
        </div>
    @endteleport

    <!-- MODAL KONFIRMASI HAPUS ITEM -->
    @teleport('body')
        <div
            x-data="{ itemDeleteOpen: @entangle('showDeleteItemModal').live }"
            x-show="itemDeleteOpen"
            x-transition.opacity.duration.150ms
            @click.self="$wire.set('showDeleteItemModal', false)"
            style="display: none; z-index: 9999;"
            class="fixed inset-0 flex items-center justify-center bg-stone-950/60 p-4"
        >
            <div x-show="itemDeleteOpen" x-transition class="w-full max-w-sm rounded-2xl bg-white border border-stone-200 shadow-2xl overflow-hidden">
                <div class="p-5 space-y-3">
                    <div class="w-10 h-10 rounded-xl bg-red-50 border border-red-100 text-red-600 flex items-center justify-center">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m14.74 9-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 0 1-2.244 2.077H8.084a2.25 2.25 0 0 1-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 0 0-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 0 1 3.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 0 0-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 0 0-7.5 0" /></svg>
                    </div>
                    <div>
                        <h3 class="text-base font-bold text-stone-900">Hapus Item?</h3>
                        <p class="text-xs text-stone-500 mt-1 leading-relaxed">
                            Item <strong class="text-stone-800">{{ $deletingItemName }}</strong> akan dihapus dari rincian catatan ini.
                        </p>
                    </div>
                </div>
                <div class="px-5 py-3.5 bg-stone-50 border-t border-stone-200/80 flex items-center justify-end gap-2.5">
                    <button type="button" wire:click="$set('showDeleteItemModal', false)" class="h-9 px-4 rounded-xl border border-stone-300 bg-white hover:bg-stone-100 text-stone-700 text-xs font-semibold transition cursor-pointer">Batal</button>
                    <button type="button" wire:click="executeDeleteItem" class="h-9 px-4 rounded-xl bg-red-600 hover:bg-red-700 active:scale-95 text-white text-xs font-bold transition cursor-pointer shadow-2xs">Ya, Hapus</button>
                </div>
            </div>
        </div>
    @endteleport

    <!-- LIGHTBOX NOTA -->
    <template x-teleport="body">
        <div
            x-show="lightboxOpen"
            x-cloak
            x-transition.opacity.duration.200ms
            @click="closeLightbox()"
            @keydown.escape.window="closeLightbox()"
            class="fixed inset-0 z-[9999] bg-stone-950/95 backdrop-blur-md flex flex-col items-center justify-center p-4 sm:p-6 text-white"
        >
            <div class="w-full max-w-5xl flex items-center justify-between gap-3 mb-3" @click.stop>
                <h3 class="text-sm font-bold truncate" x-text="lightboxTitle"></h3>
                <div class="flex items-center gap-2">
                    <a :href="lightboxUrl" target="_blank" rel="noopener noreferrer" class="px-3 py-1.5 rounded-lg bg-white/10 hover:bg-white/20 text-xs font-semibold transition">Buka Asli ↗</a>
                    <button type="button" @click="closeLightbox()" class="px-3 py-1.5 rounded-lg bg-red-500/25 hover:bg-red-500/40 text-red-200 text-xs font-bold transition cursor-pointer">Tutup (Esc)</button>
                </div>
            </div>
            <div class="relative flex-1 w-full flex items-center justify-center overflow-hidden" @click.stop>
                <template x-if="lightboxUrl">
                    <img :src="lightboxUrl" :alt="lightboxTitle" class="max-h-[80vh] max-w-full rounded-xl object-contain shadow-2xl">
                </template>
            </div>
        </div>
    </template>
</div>