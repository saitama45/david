<?php

namespace App\Http\Services;

use App\Models\Wastage;
use App\Models\StoreBranch;
use App\Models\ProductInventoryStock;
use App\Models\ProductInventoryStockManager;
use App\Models\SAPMasterfile;
use App\Enums\WastageStatus;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Collection;
use App\Models\UserAssignedStoreBranch;
use Illuminate\Pagination\LengthAwarePaginator;

class WastageService
{
    /**
     * Stock check for approving a wastage. `errors` block the approval; `negative` are the items
     * whose SOH the approval takes below zero (only when Wastage Settings allows it).
     */
    public function getApprovalStockCheck(Collection $relatedWastages, int $storeBranchId, string $quantityLevel = 'level2'): array
    {
        $deductionData = $this->buildFinalApprovalDeductions($relatedWastages, $storeBranchId, $quantityLevel);

        return [
            'errors' => $deductionData['errors'],
            'negative' => $deductionData['negative'],
        ];
    }

    /**
     * What stops this approval, as the session flash the Show page reads; null when it may go ahead.
     * Items going to negative stock pass only once the approver confirmed them in the dialog.
     */
    public function approvalStockProblem(Collection $relatedWastages, int $storeBranchId, string $quantityLevel, bool $negativeStockConfirmed): ?array
    {
        $check = $this->getApprovalStockCheck($relatedWastages, $storeBranchId, $quantityLevel);

        if (!empty($check['errors'])) {
            return [
                'approval_error' => app(WastageApprovalSettingsService::class)->allowsNegativeStock()
                    ? 'Cannot approve wastage: some items have no stock unit to deduct from.'
                    : 'Cannot approve wastage due to insufficient stock for some items.',
                'approval_stock_errors' => $check['errors'],
            ];
        }

        if (!empty($check['negative']) && !$negativeStockConfirmed) {
            return [
                'approval_error' => 'Some items will go to negative stock. Review them and approve again to confirm.',
                'approval_stock_errors' => $check['negative'],
            ];
        }

        return null;
    }

    /**
     * The lines of a cart as unsaved records, so a record that is posted as it is saved (Wastage
     * Settings: no approval) can be checked against stock before anything is stored or uploaded.
     */
    public function draftLines(array $data): Collection
    {
        return collect($data['cartItems'] ?? [])->map(function (array $item) use ($data) {
            $posItem = !empty($item['pos_masterfile_id']) ? \App\Models\POSMasterfile::find($item['pos_masterfile_id']) : null;

            $line = new Wastage([
                'store_branch_id' => $data['store_branch_id'] ?? null,
                'wastage_qty' => $item['quantity'] ?? 0,
                'cost' => $posItem ? \App\Support\SubPrepRecipe::unitCost($posItem) : ($item['cost'] ?? 0),
                'reason' => $item['reason'] ?? null,
            ]);
            $line->setRelation('sapMasterfile', !empty($item['sap_masterfile_id']) ? SAPMasterfile::find($item['sap_masterfile_id']) : null);
            $line->setRelation('posMasterfile', $posItem);

            return $line;
        });
    }

    /**
     * The approval stock check, for a record posted as it is saved: `blocked` lines stop the
     * save, `negative` are the items it takes below zero and the store has to confirm.
     */
    public function saveStockCheck(Collection $lines, int $storeBranchId): array
    {
        $check = $this->getApprovalStockCheck($lines, $storeBranchId, 'level1');

        return [
            'blocked' => array_values($check['errors']),
            'negative' => array_values($check['negative']),
        ];
    }

    /** What stops the save, in the store's words; null when the record may be posted. */
    public function saveStockProblem(array $check, bool $negativeStockConfirmed): ?string
    {
        if (!empty($check['blocked'])) {
            return 'This wastage record cannot be saved. '
                .implode(' ', array_unique(array_filter(array_column($check['blocked'], 'message'))));
        }

        if (!empty($check['negative']) && !$negativeStockConfirmed) {
            return 'Some items will go to negative stock. Review them and save again to confirm.';
        }

        return null;
    }

    /**
     * Posts records just saved, with no approval (Wastage Settings: no approval for the entity):
     * the same final step an approval ends in, at the quantities the store filed. Nobody approved
     * them, so they carry no approver and are marked `posted_without_approval`.
     *
     * Call it in the transaction that created the records, so a refused posting leaves nothing
     * behind: with approval off there is nobody to approve a record left pending.
     *
     * @throws \DomainException when stock stops it (see saveStockProblem())
     */
    public function postWithoutApproval(Collection $records, int $storeBranchId, int $userId, bool $negativeStockConfirmed): void
    {
        $lines = Wastage::whereIn('id', $records->pluck('id'))
            ->with(['sapMasterfile', 'posMasterfile'])
            ->get();

        if ($problem = $this->saveStockProblem($this->saveStockCheck($lines, $storeBranchId), $negativeStockConfirmed)) {
            throw new \DomainException($problem);
        }

        $this->finalizeWastageApproval($lines, $storeBranchId, $userId, 'level1', false, 'Wastage Posted Without Approval');

        Wastage::whereIn('id', $lines->pluck('id'))->update([
            'approved_level2_by' => null,
            'posted_without_approval' => true,
        ]);
    }

    public function finalizeWastageApproval(
        Collection $relatedWastages,
        int $storeBranchId,
        int $userId,
        string $quantityLevel = 'level2',
        bool $markLevel1Approval = false,
        string $remarksPrefix = 'Wastage Approval'
    ): void {
        if ($relatedWastages->isEmpty()) {
            throw new Exception('No wastage items found for final approval.');
        }

        $deductionData = $this->buildFinalApprovalDeductions($relatedWastages, $storeBranchId, $quantityLevel);

        if (!empty($deductionData['errors'])) {
            throw new Exception('Cannot finalize wastage due to insufficient stock.');
        }

        $now = now();

        foreach ($relatedWastages as $item) {
            if (is_null($item->approverlvl1_qty)) {
                $item->approverlvl1_qty = $item->wastage_qty;
            }

            if (is_null($item->approverlvl2_qty)) {
                $item->approverlvl2_qty = $quantityLevel === 'level1'
                    ? ($item->approverlvl1_qty ?? $item->wastage_qty)
                    : ($item->approverlvl2_qty ?? $item->approverlvl1_qty ?? $item->wastage_qty);
            }

            if ($markLevel1Approval) {
                $item->approved_level1_by = $userId;
                $item->approved_level1_date = $now;
            }

            $item->save();
        }

        $movementIds = [];
        foreach ($deductionData['deductions'] as $deduction) {
            // A negative quantity (a BOM line with a negative BOM Qty) is added to stock.
            $adds = $deduction['quantity'] < 0;
            $quantity = abs($deduction['quantity']);
            $totalCost = abs($deduction['total_cost']);

            $productStock = $deduction['product_stock'];
            $productStock->quantity -= $deduction['quantity'];
            if (! $adds) {
                $productStock->used += $quantity;
            }
            $productStock->save();

            $movementIds[$deduction['product_inventory_id']] = ProductInventoryStockManager::create([
                'product_inventory_id' => $deduction['product_inventory_id'],
                'store_branch_id' => $storeBranchId,
                'quantity' => $quantity,
                'action' => $adds ? 'add' : 'out',
                'unit_cost' => $totalCost / ($quantity ?: 1),
                'total_cost' => $totalCost,
                'transaction_date' => $now,
                'remarks' => $remarksPrefix . ': ' . $relatedWastages->first()->wastage_no,
            ])->id;
        }

        // What each wasted Sub-Prep or finished good used of its raw materials, frozen at its
        // recipe of today, so a BOM changed later does not move this wastage in the reports.
        foreach ($relatedWastages as $item) {
            \App\Support\BomConsumptions::recordSubPrepWastage($item, \App\Support\BomConsumptions::POSTED, $movementIds);
        }

        Wastage::whereIn('id', $relatedWastages->pluck('id'))
            ->update([
                'wastage_status' => WastageStatus::APPROVED_LVL2->value,
                'approved_level2_by' => $userId,
                'approved_level2_date' => $now,
            ]);

        // Email the store's Wastage Approval Email (Email Notifications > Wastage approved). After
        // the response, so it reads the approval only once the caller's transaction has committed.
        if (app(\App\Http\Services\NotificationMailService::class)->wastageApprovalEnabled()) {
            \App\Jobs\SendWastageApprovedEmail::dispatchAfterResponse(
                $relatedWastages->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                $storeBranchId,
                $userId
            );
        }
    }

    private function buildFinalApprovalDeductions(Collection $relatedWastages, int $storeBranchId, string $quantityLevel): array
    {
        $stockErrors = [];
        $negativeStock = [];
        $deductions = [];
        $stockUnits = [];
        $groups = [];
        $allowNegative = app(WastageApprovalSettingsService::class)->allowsNegativeStock();

        // Stock lives on the item's SAP base-unit row; each wasted unit converts into it.
        foreach ($relatedWastages as $item) {
            if ($item->reason === 'Scrap') {
                continue;
            }

            $approvedQty = $quantityLevel === 'level1'
                ? ($item->approverlvl1_qty ?? $item->wastage_qty)
                : ($item->approverlvl2_qty ?? $item->approverlvl1_qty ?? $item->wastage_qty);

            // A Sub-Prep or a finished good holds no stock itself: what was wasted is deducted
            // from the raw materials on its BOM, the BOM Qty of each for every unit wasted.
            if ($item->sapMasterfile === null && $item->posMasterfile !== null) {
                $ingredients = \App\Support\SubPrepRecipe::ingredients($item->posMasterfile);

                if ($ingredients->isEmpty()) {
                    $stockErrors[] = [
                        'item_code' => $item->posMasterfile->POSCode,
                        'item_description' => $item->posMasterfile->POSDescription,
                        'available' => 0,
                        'required' => 0,
                        'message' => "{$item->posMasterfile->POSCode} has no BOM to deduct its raw materials from.",
                    ];
                }

                foreach ($ingredients as $ingredient) {
                    if (!$ingredient['stock_row'] || !$ingredient['factor']) {
                        $stockErrors[] = [
                            'item_code' => $ingredient['item_code'],
                            'item_description' => $ingredient['item_description'],
                            'available' => 0,
                            'required' => 0,
                            'message' => "No base-stock SAP masterfile that {$ingredient['bom_uom']} converts into for item {$ingredient['item_code']}, a raw material of {$item->posMasterfile->POSCode}.",
                        ];
                        continue;
                    }

                    $targetId = $ingredient['stock_row']->id;
                    $groups[$targetId] ??= ['target' => $ingredient['stock_row'], 'unit' => $ingredient['stock_unit'], 'quantity' => 0, 'cost' => 0];
                    $groups[$targetId]['quantity'] += $approvedQty * $ingredient['bom_qty'] * $ingredient['factor'];
                    $groups[$targetId]['cost'] += $approvedQty * $ingredient['cost'];
                }

                continue;
            }

            if ($item->sapMasterfile === null) {
                continue;
            }

            $itemCode = $item->sapMasterfile->ItemCode;
            $stockUnit = $stockUnits[$itemCode] ??= \App\Support\ItemStockUnit::forItem($itemCode);
            $unit = $item->sapMasterfile->AltUOM;
            $targetSapMasterfile = $stockUnit->stockRowFor($unit);
            $conversionFactor = $stockUnit->factor($unit);

            if (!$targetSapMasterfile || !$conversionFactor) {
                $stockErrors[] = [
                    'item_code' => $itemCode,
                    'item_description' => $item->sapMasterfile->ItemDescription,
                    'available' => 0,
                    'required' => 0,
                    'message' => "No base-stock SAP masterfile that {$unit} converts into for item {$itemCode}.",
                ];
                continue;
            }

            $groups[$targetSapMasterfile->id] ??= ['target' => $targetSapMasterfile, 'unit' => $stockUnit->unitFor($unit), 'quantity' => 0, 'cost' => 0];
            $groups[$targetSapMasterfile->id]['quantity'] += $approvedQty * $conversionFactor;
            $groups[$targetSapMasterfile->id]['cost'] += $approvedQty * $item->cost;
        }

        foreach ($groups as $group) {
            $targetSapMasterfile = $group['target'];
            $totalQtyToDeductInBaseUom = $group['quantity'];

            if ($totalQtyToDeductInBaseUom == 0) {
                continue;
            }

            // A BOM that gives an item back (negative BOM Qty) adds it to stock: no shortfall to check.
            if ($totalQtyToDeductInBaseUom < 0) {
                $deductions[] = [
                    'product_stock' => ProductInventoryStock::where('product_inventory_id', $targetSapMasterfile->id)
                        ->where('store_branch_id', $storeBranchId)
                        ->first() ?? new ProductInventoryStock([
                            'product_inventory_id' => $targetSapMasterfile->id,
                            'store_branch_id' => $storeBranchId,
                            'quantity' => 0,
                            'recently_added' => 0,
                            'used' => 0,
                        ]),
                    'product_inventory_id' => $targetSapMasterfile->id,
                    'quantity' => $totalQtyToDeductInBaseUom,
                    'total_cost' => $group['cost'],
                ];
                continue;
            }

            $productStock = ProductInventoryStock::where('product_inventory_id', $targetSapMasterfile->id)
                ->where('store_branch_id', $storeBranchId)
                ->first();

            if ((!$productStock || $productStock->quantity < $totalQtyToDeductInBaseUom) && $allowNegative) {
                $available = (float) ($productStock->quantity ?? 0);
                $negativeStock[] = [
                    'item_code' => $targetSapMasterfile->ItemCode,
                    'item_description' => $targetSapMasterfile->ItemDescription,
                    'uom' => $group['unit'],
                    'available' => round($available, 4),
                    'required' => round($totalQtyToDeductInBaseUom, 4),
                    'resulting' => round($available - $totalQtyToDeductInBaseUom, 4),
                ];

                // A store that never held the item has no stock row yet; the approval opens one at 0.
                $productStock ??= new ProductInventoryStock([
                    'product_inventory_id' => $targetSapMasterfile->id,
                    'store_branch_id' => $storeBranchId,
                    'quantity' => 0,
                    'recently_added' => 0,
                    'used' => 0,
                ]);
            } elseif (!$productStock || $productStock->quantity < $totalQtyToDeductInBaseUom) {
                $stockErrors[] = [
                    'item_code' => $targetSapMasterfile->ItemCode,
                    'item_description' => $targetSapMasterfile->ItemDescription,
                    'available' => $productStock->quantity ?? 0,
                    'required' => $totalQtyToDeductInBaseUom,
                    'message' => "Insufficient stock for item {$targetSapMasterfile->ItemDescription}. Available: " . ($productStock->quantity ?? 0) . ", Required: {$totalQtyToDeductInBaseUom}",
                ];
                continue;
            }

            $deductions[] = [
                'product_stock' => $productStock,
                'product_inventory_id' => $targetSapMasterfile->id,
                'quantity' => $totalQtyToDeductInBaseUom,
                'total_cost' => $group['cost'],
            ];
        }

        return [
            'errors' => $stockErrors,
            'negative' => $negativeStock,
            'deductions' => $deductions,
        ];
    }

    public function createWastage(array $data, int $encoderId): Wastage
    {
        DB::beginTransaction();
        try {
            // Get store branch
            $storeBranch = StoreBranch::findOrFail($data['store_branch_id']);

            // A day marked No Wastage takes no record until it is unmarked.
            if ($problem = app(NoWastageDayService::class)->recordProblem((int) $data['store_branch_id'], $data['wastage_date'] ?? now('Asia/Manila')->toDateString())) {
                throw new Exception($problem);
            }

            // Get product
            $product = SAPMasterfile::findOrFail($data['sap_masterfile_id']);

            // Generate wastage number
            $wastageNo = $this->generateWastageNumber($storeBranch);

            $wastage = Wastage::create([
                'wastage_no' => $wastageNo,
                'wastage_date' => $data['wastage_date'] ?? now('Asia/Manila')->toDateString(),
                'store_branch_id' => $data['store_branch_id'],
                'sap_masterfile_id' => $data['sap_masterfile_id'],
                'wastage_qty' => $data['wastage_qty'],
                'cost' => $data['cost'],
                'reason' => $data['reason'],
                'remarks' => $data['remarks'] ?? null,
                'wastage_status' => WastageStatus::PENDING->value,
                'created_by' => $encoderId,
            ]);

            DB::commit();
            return $wastage;
        } catch (Exception $e) {
            DB::rollBack();
            throw new Exception("Failed to create wastage record: " . $e->getMessage());
        }
    }

    /**
     * Create multiple wastage records from cart items
     */
    public function createMultipleWastageRecords(array $data, int $encoderId): \Illuminate\Support\Collection
    {
        DB::beginTransaction();
        try {
            $createdRecords = [];
            $storeBranch = StoreBranch::findOrFail($data['store_branch_id']);

            // A day marked No Wastage takes no record until it is unmarked.
            if ($problem = app(NoWastageDayService::class)->recordProblem((int) $data['store_branch_id'], $data['wastage_date'] ?? now('Asia/Manila')->toDateString())) {
                throw new Exception($problem);
            }

            // Generate ONE wastage number for the entire transaction
            $wastageNo = $this->generateWastageNumber($storeBranch);

            foreach ($data['cartItems'] as $item) {
                $wastage = Wastage::create([
                    'wastage_no' => $wastageNo, // SAME for all items in transaction
                    'wastage_date' => $data['wastage_date'] ?? now('Asia/Manila')->toDateString(),
                    'store_branch_id' => $data['store_branch_id'],
                    'sap_masterfile_id' => $item['sap_masterfile_id'] ?? null,
                    'pos_masterfile_id' => $item['pos_masterfile_id'] ?? null,
                    'wastage_qty' => $item['quantity'],
                    'cost' => !empty($item['pos_masterfile_id']) ? $this->posItemCost($item['pos_masterfile_id']) : $item['cost'],
                    'reason' => $item['reason'],
                    'remarks' => $data['remarks'] ?? null,
                    'image_url' => $item['image_url'] ?? null,
                    'wastage_status' => WastageStatus::PENDING->value,
                    'created_by' => $encoderId,
                ]);

                $createdRecords[] = $wastage;
            }

            DB::commit();
            return collect($createdRecords);
        } catch (Exception $e) {
            DB::rollBack();
            throw new Exception("Failed to create wastage records: " . $e->getMessage());
        }
    }

    /**
     * A POS item line is valued whatever the form sent: a Sub-Prep at its Cost on the Supplier
     * Items list for its unit, a finished good at the total cost of its BOM.
     */
    private function posItemCost(int|string $posMasterfileId): float
    {
        return \App\Support\SubPrepRecipe::unitCost(\App\Models\POSMasterfile::findOrFail($posMasterfileId));
    }

    /**
     * Update an existing wastage record
     */
    public function updateWastage(Wastage $wastage, array $data, ?int $userId = null): Wastage
    {
        DB::beginTransaction();
        try {
            // Check if wastage can be edited
            if (!$wastage->wastage_status->canBeEdited()) {
                throw new Exception("Wastage record cannot be edited in current status: {$wastage->wastage_status->getLabel()}");
            }

            // Update fields with audit trail
            $updateData = [
                'sap_masterfile_id' => $data['sap_masterfile_id'],
                'wastage_qty' => $data['wastage_qty'],
                'cost' => $data['cost'],
                'reason' => $data['reason'],
                'remarks' => $data['remarks'] ?? null,
                'image_url' => $data['image_url'] ?? null,
            ];

            // Add updated_by if user ID is provided
            if ($userId) {
                $updateData['updated_by'] = $userId;
            }

            \Log::info('Updating single wastage record', [
                'wastage_id' => $wastage->id,
                'wastage_no' => $wastage->wastage_no,
                'update_data' => $updateData,
                'user_id' => $userId
            ]);

            $wastage->update($updateData);

            DB::commit();
            return $wastage;
        } catch (Exception $e) {
            DB::rollBack();
            \Log::error('Failed to update single wastage record', [
                'error' => $e->getMessage(),
                'wastage_id' => $wastage->id,
                'wastage_no' => $wastage->wastage_no,
                'data' => $data,
                'user_id' => $userId
            ]);
            throw new Exception("Failed to update wastage record: " . $e->getMessage());
        }
    }

    /**
     * Update multiple wastage records for the same wastage_no
     */
    public function updateMultipleWastageRecords(Wastage $wastage, array $data, ?int $userId = null): array
    {
        DB::beginTransaction();
        try {
            // Check if wastage can be edited
            if (!$wastage->wastage_status->canBeEdited()) {
                throw new Exception("Wastage record cannot be edited in current status: {$wastage->wastage_status->getLabel()}");
            }

            $wastageNo = $wastage->wastage_no;
            $submittedItems = collect($data['items']);
            $allWastageRecords = Wastage::where('wastage_no', $wastageNo)->get();

            $summary = [
                'existing_updated_count' => 0,
                'new_created_count' => 0,
                'deleted_count' => 0,
            ];

            $submittedItemIds = $submittedItems->pluck('id')->filter()->toArray();
            $itemsToDelete = $allWastageRecords->whereNotIn('id', $submittedItemIds);

            // Handle Deletions
            foreach ($itemsToDelete as $recordToDelete) {
                $recordToDelete->delete();
                $summary['deleted_count']++;
            }

            // Handle Updates and Creations
            foreach ($submittedItems as $itemData) {
                $existingRecord = isset($itemData['id']) && is_numeric($itemData['id']) && $itemData['id'] > 0
                    ? $allWastageRecords->find($itemData['id'])
                    : null;
                $posMasterfileId = $itemData['pos_masterfile_id'] ?? null;

                $updateData = [
                    'remarks' => $data['remarks'] ?? null,
                    'updated_by' => $userId,
                    'sap_masterfile_id' => $itemData['sap_masterfile_id'] ?? null,
                    'pos_masterfile_id' => $posMasterfileId,
                    'wastage_qty' => $itemData['wastage_qty'],
                    'cost' => $itemData['cost'],
                    'reason' => $itemData['reason'],
                ];

                // A Sub-Prep or finished good line keeps the cost it was filed at; a new one takes today's.
                if ($posMasterfileId) {
                    $updateData['cost'] = $existingRecord && (int) $existingRecord->pos_masterfile_id === (int) $posMasterfileId
                        ? $existingRecord->cost
                        : $this->posItemCost($posMasterfileId);
                }

                // Use the explicitly passed imageUrl for all items in the transaction
                if (isset($itemData['image_url'])) {
                    $updateData['image_url'] = $itemData['image_url'];
                }

                if (isset($itemData['id']) && is_numeric($itemData['id']) && $itemData['id'] > 0) {
                    // Update existing record
                    $recordToUpdate = $allWastageRecords->find($itemData['id']);
                    if ($recordToUpdate) {
                        $recordToUpdate->update($updateData);
                        $summary['existing_updated_count']++;
                    }
                } else {
                    // Create new record
                    $newWastageData = array_merge($updateData, [
                        'wastage_no' => $wastageNo,
                        'store_branch_id' => $wastage->store_branch_id,
                        'created_by' => $userId,
                        'wastage_status' => $wastage->wastage_status,
                    ]);
                    Wastage::create($newWastageData);
                    $summary['new_created_count']++;
                }
            }

            DB::commit();

            return [
                'summary' => $summary,
                'remaining_record_for_redirect' => Wastage::where('wastage_no', $wastageNo)->first(),
            ];

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Multi-item wastage update failed', [
                'error' => $e->getMessage(),
                'wastage_no' => $wastage->wastage_no,
                'user_id' => $userId,
                'trace' => $e->getTraceAsString()
            ]);
            throw $e;
        }
    }

    /**
     * Update wastage status with validation
     */
    public function updateWastageStatus(Wastage $wastage, WastageStatus $newStatus, ?int $userId = null): Wastage
    {
        $currentStatus = $wastage->wastage_status;

        // Validate status transitions
        if (!$this->isValidStatusTransition($currentStatus, $newStatus)) {
            throw new Exception("Invalid status transition from {$currentStatus->getLabel()} to {$newStatus->getLabel()}");
        }

        DB::beginTransaction();
        try {
            $updateData = [
                'wastage_status' => $newStatus,
            ];

            // Set approver and action dates based on status
            if ($newStatus === WastageStatus::APPROVED_LVL1) {
                $updateData['approved_level1_by'] = $userId;
                $updateData['approved_level1_date'] = Carbon::now();
            } elseif ($newStatus === WastageStatus::APPROVED_LVL2) {
                $updateData['approved_level2_by'] = $userId;
                $updateData['approved_level2_date'] = Carbon::now();
            } elseif ($newStatus === WastageStatus::CANCELLED) {
                $updateData['cancelled_by'] = $userId;
                $updateData['cancelled_date'] = Carbon::now();
            }

            $wastage->update($updateData);

            DB::commit();
            return $wastage;
        } catch (Exception $e) {
            DB::rollBack();
            throw new Exception("Failed to update wastage status: " . $e->getMessage());
        }
    }

    /**
     * Check if status transition is valid
     */
    private function isValidStatusTransition(?WastageStatus $current, WastageStatus $new): bool
    {
        if (!$current) {
            return $new === WastageStatus::PENDING;
        }

        return match([$current, $new]) {
            // PENDING can go to APPROVED_LVL1 or CANCELLED
            [WastageStatus::PENDING, WastageStatus::APPROVED_LVL1] => true,
            [WastageStatus::PENDING, WastageStatus::CANCELLED] => true,

            // APPROVED_LVL1 can go to APPROVED_LVL2 or CANCELLED
            [WastageStatus::APPROVED_LVL1, WastageStatus::APPROVED_LVL2] => true,
            [WastageStatus::APPROVED_LVL1, WastageStatus::CANCELLED] => true,

            // APPROVED_LVL2 is final
            [WastageStatus::APPROVED_LVL2, WastageStatus::APPROVED_LVL2] => true,

            // CANCELLED is final
            [WastageStatus::CANCELLED, WastageStatus::CANCELLED] => true,

            default => false
        };
    }

    /**
     * Get wastage records for a store
     */
    public function getWastageRecordsForStore(int $storeId, ?string $status = null, ?string $dateRange = null)
    {
        $query = Wastage::where('store_branch_id', $storeId)
            ->with(['storeBranch', 'sapMasterfile', 'encoder', 'approver1', 'approver2']);

        if ($status) {
            $query->where('wastage_status', $status);
        }

        if ($dateRange) {
            [$startDate, $endDate] = explode(',', $dateRange);
            $query->whereBetween('created_at', [
                Carbon::parse($startDate)->startOfDay(),
                Carbon::parse($endDate)->endOfDay()
            ]);
        }

        return $query->latest()->paginate(10);
    }

    /**
     * Get wastage records that need level 1 approval
     */
    public function getWastageRecordsForLevel1Approval()
    {
        return Wastage::where('wastage_status', WastageStatus::PENDING->value)
            ->with(['storeBranch', 'sapMasterfile', 'encoder'])
            ->latest()
            ->paginate(10);
    }

    /**
     * Get wastage records that need level 2 approval
     */
    public function getWastageRecordsForLevel2Approval()
    {
        return Wastage::where('wastage_status', WastageStatus::APPROVED_LVL1->value)
            ->with(['storeBranch', 'sapMasterfile', 'encoder', 'approver1'])
            ->latest()
            ->paginate(10);
    }

    /**
     * Check if user can perform action on wastage record
     */
    public function canUserPerformAction(Wastage $wastage, string $action, $user): bool
    {
        switch ($action) {
            case 'edit':
                return $wastage->created_by == $user->id && $wastage->wastage_status->canBeEdited();
            case 'approve_level1':
                return $wastage->wastage_status->canBeApprovedLevel1();
            case 'approve_level2':
                return $wastage->wastage_status->canBeApprovedLevel2();
            case 'cancel':
                return $wastage->wastage_status->canBeCancelled();
            case 'delete':
                return $wastage->wastage_status === WastageStatus::PENDING &&
                       ($wastage->created_by == $user->id || $user->hasPermissionTo('delete wastage record'));
            default:
                return false;
        }
    }

    /**
     * Get wastage records accessible by user (based on assigned stores)
     */
    public function getWastageRecordsForUser($user, ?array $filters = null)
    {
        // Get user's assigned stores
        $assignedStoreIds = \App\Models\UserAssignedStoreBranch::where('user_id', $user->id)
            ->pluck('store_branch_id')
            ->toArray();

        if (empty($assignedStoreIds)) {
            // User has no assigned stores, return empty query
            return Wastage::whereRaw('1 = 0')->latest()->paginate(10);
        }

        $query = Wastage::whereIn('store_branch_id', $assignedStoreIds)
            ->with(['storeBranch', 'sapMasterfile', 'encoder', 'approver1', 'approver2']);

        // Apply filters
        if ($filters) {
            if (!empty($filters['status'])) {
                $query->where('wastage_status', $filters['status']);
            }

            if (!empty($filters['store_branch_id'])) {
                $query->where('store_branch_id', $filters['store_branch_id']);
            }

            if (!empty($filters['date_range'])) {
                [$startDate, $endDate] = explode(',', $filters['date_range']);
                $query->whereBetween('created_at', [
                    Carbon::parse($startDate)->startOfDay(),
                    Carbon::parse($endDate)->endOfDay()
                ]);
            }

            if (!empty($filters['search'])) {
                $search = $filters['search'];
                $query->where(function($q) use ($search) {
                    $q->where('wastage_no', 'like', "%{$search}%")
                      ->orWhere('reason', 'like', "%{$search}%")
                      ->orWhereHas('sapMasterfile', function($sq) use ($search) {
                          $sq->where('ItemCode', 'like', "%{$search}%")
                            ->orWhere('ItemDescription', 'like', "%{$search}%");
                      })
                      ->orWhereHas('posMasterfile', function($pq) use ($search) {
                          $pq->where('POSCode', 'like', "%{$search}%")
                            ->orWhere('POSDescription', 'like', "%{$search}%");
                      });
                });
            }
        }

        return $query->latest()->paginate(10);
    }

    /**
     * Get grouped wastage records for display (aggregated by wastage_no)
     */
    public function getGroupedWastageRecordsForUser($user, ?array $filters = null)
    {
        $assignedStoreIds = \App\Models\UserAssignedStoreBranch::where('user_id', $user->id)
            ->pluck('store_branch_id')
            ->toArray();

        if (empty($assignedStoreIds)) {
            return new \Illuminate\Pagination\LengthAwarePaginator([], 0, 10);
        }

        $baseQuery = Wastage::whereIn('store_branch_id', $assignedStoreIds);

        if ($filters) {
            if (!empty($filters['status']) && $filters['status'] !== 'all') {
                $baseQuery->where('wastage_status', $filters['status']);
            }

            if (!empty($filters['store_branch_id'])) {
                $baseQuery->where('store_branch_id', $filters['store_branch_id']);
            }

            if (!empty($filters['date_range'])) {
                [$startDate, $endDate] = explode(',', $filters['date_range']);
                $baseQuery->whereBetween('created_at', [
                    Carbon::parse($startDate)->startOfDay(),
                    Carbon::parse($endDate)->endOfDay()
                ]);
            }

            if (!empty($filters['search'])) {
                $search = $filters['search'];
                $baseQuery->where(function($q) use ($search) {
                    $q->where('wastage_no', 'like', "%{$search}%")
                      ->orWhere('reason', 'like', "%{$search}%")
                      ->orWhereHas('storeBranch', function($storeQuery) use ($search) {
                          $storeQuery->where('name', 'like', "%{$search}%")
                                     ->orWhere('branch_code', 'like', "%{$search}%");
                      })
                      ->orWhereHas('sapMasterfile', function($itemQuery) use ($search) {
                          $itemQuery->where('ItemCode', 'like', "%{$search}%")
                                   ->orWhere('ItemDescription', 'like', "%{$search}%");
                      })
                      ->orWhereHas('posMasterfile', function($subPrepQuery) use ($search) {
                          $subPrepQuery->where('POSCode', 'like', "%{$search}%")
                                       ->orWhere('POSDescription', 'like', "%{$search}%");
                      });
                });
            }
        }

        $wastageNos = $baseQuery->selectRaw('wastage_no, MAX(id) as max_id')
            ->groupBy('wastage_no')
            ->orderByDesc('max_id')
            ->paginate(10);

        $pageWastageNos = $wastageNos->pluck('wastage_no')->toArray();

        if (empty($pageWastageNos)) {
            return new \Illuminate\Pagination\LengthAwarePaginator([], 0, 10);
        }

        $allRecords = Wastage::whereIn('wastage_no', $pageWastageNos)
            ->with(['storeBranch', 'sapMasterfile', 'encoder', 'approver1', 'approver2'])
            ->get()
            ->groupBy('wastage_no');

        $groupedData = [];
        foreach ($pageWastageNos as $wastageNo) {
            $records = $allRecords->get($wastageNo, collect());
            if ($records->isNotEmpty()) {
                $firstRecord = $records->first();
                $groupedData[] = [
                    'id' => $firstRecord->id,
                    'wastage_no' => $wastageNo,
                    'store_branch_id' => $firstRecord->store_branch_id,
                    'wastage_status' => $firstRecord->wastage_status,
                    'created_by' => $firstRecord->created_by,
                    'created_at' => $firstRecord->created_at,
                    'reason' => $firstRecord->reason,
                    'total_quantity' => $records->sum('wastage_qty'),
                    'total_cost' => $records->sum(function($record) { return $record->wastage_qty * $record->cost; }),
                    'items_count' => $records->count(),
                    'storeBranch' => $firstRecord->storeBranch,
                    'encoder' => $firstRecord->encoder,
                    'encoded_date' => $firstRecord->created_at,
                    'status_label' => $firstRecord->status_label,
                ];
            }
        }

        return new \Illuminate\Pagination\LengthAwarePaginator(
            $groupedData,
            $wastageNos->total(),
            $wastageNos->perPage(),
            $wastageNos->currentPage(),
            [
                'path' => $wastageNos->path(),
                'pageName' => 'page',
            ]
        );
    }

    /**
     * Get summary statistics for wastage records
     */
    public function getWastageStatistics(?array $storeIds = null): array
    {
        $query = Wastage::query();

        if ($storeIds) {
            $query->whereIn('store_branch_id', $storeIds);
        }

        return [
            'total' => $query->distinct()->pluck('wastage_no')->count(),
            'pending' => $query->clone()->where('wastage_status', WastageStatus::PENDING->value)->distinct()->pluck('wastage_no')->count(),
            'approved_lvl1' => $query->clone()->where('wastage_status', WastageStatus::APPROVED_LVL1->value)->distinct()->pluck('wastage_no')->count(),
            'approved_lvl2' => $query->clone()->where('wastage_status', WastageStatus::APPROVED_LVL2->value)->distinct()->pluck('wastage_no')->count(),
            'cancelled' => $query->clone()->where('wastage_status', WastageStatus::CANCELLED->value)->distinct()->pluck('wastage_no')->count(),
            'total_cost' => $this->getTotalCost($storeIds),
        ];
    }

    /**
     * Get total cost for wastage records
     */
    private function getTotalCost(?array $storeIds = null): float
    {
        $query = "SELECT SUM(wastage_qty * cost) as total_cost FROM wastages";

        if ($storeIds) {
            $placeholders = str_repeat('?,', count($storeIds) - 1) . '?';
            $query .= " WHERE store_branch_id IN ($placeholders)";
            $result = DB::selectOne($query, $storeIds);
        } else {
            $result = DB::selectOne($query);
        }

        return $result ? (float) $result->total_cost : 0;
    }

    /**
     * Generate a unique wastage number for the given store branch
     * Format: WASTE-{branch_code}-{sequence} (e.g., WASTE-NNSSR-00001)
     */
    public function generateWastageNumber(StoreBranch $storeBranch): string
    {
        $branchCode = $storeBranch->branch_code;
        $maxAttempts = 10;
        $attempt = 0;

        while ($attempt < $maxAttempts) {
            // Get the latest wastage number for this branch pattern
            $latestWastage = Wastage::where('wastage_no', 'like', "WASTE-{$branchCode}-%")
                ->orderBy('wastage_no', 'desc')
                ->first();

            if ($latestWastage) {
                // Extract the last sequence number and increment
                $lastSequence = (int) substr($latestWastage->wastage_no, -5);
                $newSequence = $lastSequence + 1;
            } else {
                $newSequence = 1;
            }

            $wastageNo = sprintf("WASTE-%s-%05d", $branchCode, $newSequence);

            // Collision detection: ensure this number doesn't exist
            $existingWastage = Wastage::where('wastage_no', $wastageNo)->first();
            if (!$existingWastage) {
                return $wastageNo;
            }

            // If collision occurred, increment and try again
            $attempt++;
            \Log::warning("Wastage number collision detected, retrying", [
                'attempt' => $attempt,
                'wastage_no' => $wastageNo,
                'branch_code' => $branchCode
            ]);
        }

        // Fallback: use timestamp if all attempts fail
        $fallbackNumber = sprintf("WASTE-%s-%d", $branchCode, time());
        \Log::error("Wastage number generation failed, using fallback", [
            'fallback_number' => $fallbackNumber,
            'branch_code' => $branchCode,
            'attempts' => $maxAttempts
        ]);

        return $fallbackNumber;
    }

    /**
     * Prepare data for export
     */
    public function prepareExportData($user, ?array $filters = null): array
    {
        $query = Wastage::query()
            ->with(['storeBranch', 'sapMasterfile', 'posMasterfile', 'encoder', 'approver1', 'approver2']);

        // Filter by user's assigned stores
        $assignedStoreIds = \App\Models\UserAssignedStoreBranch::where('user_id', $user->id)
            ->pluck('store_branch_id')
            ->toArray();

        if (!empty($assignedStoreIds)) {
            $query->whereIn('store_branch_id', $assignedStoreIds);
        }

        // Apply filters
        if ($filters) {
            // "All Statuses" is no filter (it exported nothing until 2026-12-21).
            if (!empty($filters['status']) && $filters['status'] !== 'all') {
                $query->where('wastage_status', $filters['status']);
            }

            if (!empty($filters['store_branch_id'])) {
                $query->where('store_branch_id', $filters['store_branch_id']);
            }

            if (!empty($filters['date_range'])) {
                [$startDate, $endDate] = explode(',', $filters['date_range']);
                $query->whereBetween('created_at', [
                    Carbon::parse($startDate)->startOfDay(),
                    Carbon::parse($endDate)->endOfDay()
                ]);
            }
        }

        return $query->latest()->get();
    }
}
