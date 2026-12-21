<?php

namespace App\Http\Controllers;

use App\Http\Services\WastageService;
use App\Http\Services\WastageApprovalSettingsService;
use App\Models\Wastage;
use App\Models\StoreBranch;
use App\Models\SAPMasterfile;
use App\Models\POSMasterfile;
use App\Models\POSMasterfileBOM;
use App\Enums\WastageStatus;
use App\Http\Requests\WastageRequest;
use App\Services\GoogleDriveService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\WastageExport;

class WastageController extends Controller
{
    protected $wastageService;
    protected $googleDriveService;

    public function __construct(WastageService $wastageService, GoogleDriveService $googleDriveService)
    {
        $this->wastageService = $wastageService;
        $this->googleDriveService = $googleDriveService;
    }

    /** The filters of the Wastage Record list, read the same way by the page and by its export. */
    private function listFilters(Request $request, array $approvalConfig): array
    {
        return [
            // With approval switched off nothing waits as Pending, so the list opens on every record.
            'status' => $request->get('status') ?? ($approvalConfig['no_approval'] ? 'all' : 'pending'),
            'store_branch_id' => $request->get('store_branch_id'),
            'date_range' => $request->get('date_range'),
            'search' => $request->get('search'),
        ];
    }

    /**
     * Display a listing of wastage records
     */
    public function index(Request $request)
    {
        $user = Auth::user();
        $approvalConfig = app(WastageApprovalSettingsService::class)->sharedConfig();
        $filters = $this->listFilters($request, $approvalConfig);

        // Get grouped wastage records for display
        $wastages = $this->wastageService->getGroupedWastageRecordsForUser($user, $filters);
        $wastages->appends($request->query());

        // Get statistics for user's assigned stores
        $assignedStoreIds = \App\Models\UserAssignedStoreBranch::where('user_id', $user->id)
            ->pluck('store_branch_id')
            ->toArray();

        $statistics = $this->wastageService->getWastageStatistics(
            !empty($assignedStoreIds) ? $assignedStoreIds : null
        );

        // The No Wastage Days view: what stores stated with "No Wastage for the Day", for accounting.
        $filters['tab'] = $request->get('tab') === 'no_wastage' ? 'no_wastage' : 'records';
        $filters['no_wastage_store'] = $request->get('no_wastage_store');
        $filters['no_wastage_date'] = $request->get('no_wastage_date');
        $noWastageDays = \App\Models\NoWastageDay::standing()->whereIn('store_branch_id', $assignedStoreIds);
        $noWastageCount = (clone $noWastageDays)->count();

        if ($filters['tab'] === 'no_wastage') {
            $noWastageDays = $noWastageDays
                ->with(['storeBranch:id,name,branch_code', 'declarer:id,first_name,last_name'])
                ->when($filters['no_wastage_store'], fn ($q, $storeId) => $q->where('store_branch_id', (int) $storeId))
                ->when($filters['no_wastage_date'], fn ($q, $date) => $q->whereDate('wastage_date', $date))
                ->orderByDesc('wastage_date')
                ->orderBy('store_branch_id')
                ->paginate(15, ['*'], 'no_wastage_page')
                ->withQueryString()
                ->through(fn ($day) => [
                    'id' => $day->id,
                    'store' => $day->storeBranch ? "{$day->storeBranch->name} ({$day->storeBranch->branch_code})" : 'Unknown Store',
                    'wastage_date' => $day->wastage_date?->toDateString(),
                    'declared_by' => trim(($day->declarer?->first_name ?? '') . ' ' . ($day->declarer?->last_name ?? '')) ?: 'Unknown user',
                    'declared_at' => $day->declared_at?->format('m/d/Y h:i A'),
                ]);
        } else {
            $noWastageDays = null;
        }

        return Inertia::render('Wastage/Index', [
            'wastages' => $wastages,
            'statistics' => $statistics,
            'filters' => $filters,
            'noWastageDays' => $noWastageDays,
            'noWastageCount' => $noWastageCount,
            'statusOptions' => collect([['value' => 'all', 'label' => 'All Statuses', 'color' => 'text-gray-600', 'bg_color' => 'bg-gray-100']])
                ->concat(collect(WastageStatus::cases())->filter(
                    fn($status) => $approvalConfig['show_level2'] || $status !== WastageStatus::APPROVED_LVL1
                )->map(fn($status) => [
                    'value' => $status->value,
                    'label' => $approvalConfig['level1_is_final'] && $status === WastageStatus::APPROVED_LVL2
                        ? 'Approved'
                        : $status->getLabel(),
                    'color' => $status->getColor(),
                    'bg_color' => $status->getBackgroundColor(),
                ])),
            'storeOptions' => StoreBranch::whereIn('id', $assignedStoreIds)->get()
                ->map(fn($store) => [
                    'value' => $store->id,
                    'label' => $store->name . ' (' . $store->branch_code . ')',
                ]),
            'permissions' => [
                'can_create' => $user->hasPermissionTo('create wastage record'),
                'can_edit' => $user->hasPermissionTo('edit wastage record'),
                'can_delete' => $user->hasPermissionTo('delete wastage record'),
                'can_export' => $user->hasPermissionTo('export wastage record'),
                'can_view_cost' => $user->hasPermissionTo('view cost wastage record'),
            ],
            'approvalConfig' => $approvalConfig,
        ]);
    }

    /**
     * Show the form for creating a new wastage record
     */
    public function create()
    {
        $user = auth()->user();

        // Get user's assigned stores
        $assignedStoreIds = \App\Models\UserAssignedStoreBranch::where('user_id', $user->id)
            ->pluck('store_branch_id')
            ->toArray();

        $branches = StoreBranch::whereIn('id', $assignedStoreIds)->get();

        // Opened from an unmarked No Wastage day ("Record wastage for this day"): its store and
        // date are filled in, if the store is the user's and the date is not in the future.
        $prefillStore = (int) request('store_branch_id');
        $prefillDate = (string) request('wastage_date');
        $validDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $prefillDate) && strtotime($prefillDate) !== false
            && $prefillDate <= \Carbon\Carbon::now('Asia/Manila')->toDateString();

        return Inertia::render('Wastage/Create', [
            'prefill' => [
                'store_branch_id' => in_array($prefillStore, array_map('intval', $assignedStoreIds), true) ? $prefillStore : null,
                'wastage_date' => $validDate ? $prefillDate : null,
            ],
            'branches' => $branches->map(fn($branch) => [
                'value' => $branch->id,
                'label' => $branch->name . ' (' . $branch->branch_code . ')',
            ]),
            // Last date each store closed with a final approved month end count; cast so none is {}.
            'closedThrough' => (object) app(\App\Http\Services\MonthEndClosedPeriodService::class)->closedThrough($assignedStoreIds),
            'canViewCost' => $user->hasPermissionTo('view cost wastage record'),
            // A record sends every line's photos in one save; the page checks it against these.
            'uploadLimits' => \App\Support\UploadLimits::forPage(WastageRequest::IMAGE_MAX_KB * 1024),
        ]);
    }

    /**
     * Store a newly created wastage record
     */
    public function store(WastageRequest $request)
    {
        $user = auth()->user();
        $data = $request->validated();

        // Wastage Settings of the entity: with no approval, this save posts the record itself.
        $postsOnSave = isset($data['cartItems']) && app(WastageApprovalSettingsService::class)->postsOnSave();
        $negativeStockConfirmed = $request->boolean('confirm_negative_stock');

        if ($postsOnSave) {
            $this->abortUnlessOwnStore($user, (int) $data['store_branch_id']);

            // Checked before the photos are uploaded: a refused save stores nothing.
            $problem = $this->wastageService->saveStockProblem(
                $this->wastageService->saveStockCheck($this->wastageService->draftLines($data), (int) $data['store_branch_id']),
                $negativeStockConfirmed
            );

            if ($problem) {
                throw \Illuminate\Validation\ValidationException::withMessages(['cartItems' => $problem]);
            }
        }

        try {
            if (isset($data['cartItems'])) {
                // Process per-item images
                foreach ($data['cartItems'] as $index => &$item) {
                    $itemImageUrls = [];
                    $images = $request->file("cartItems.{$index}.images");
                    if ($images) {
                        foreach ($images as $file) {
                            $imageUrl = $this->googleDriveService->uploadImage($file);
                            if (!$imageUrl) {
                                throw new \RuntimeException('Failed to save one of the wastage images. Please try again.');
                            }
                            $itemImageUrls[] = $imageUrl;
                        }
                    }
                    $item['image_url'] = !empty($itemImageUrls) ? json_encode($itemImageUrls) : null;
                }
                
                // Created and, with no approval, posted in one transaction: a posting that fails
                // must not leave a pending record nobody is there to approve.
                $wastageRecords = DB::transaction(function () use ($data, $user, $postsOnSave, $negativeStockConfirmed) {
                    $records = $this->wastageService->createMultipleWastageRecords($data, $user->id);

                    if ($postsOnSave) {
                        $this->wastageService->postWithoutApproval($records, (int) $data['store_branch_id'], $user->id, $negativeStockConfirmed);
                    }

                    return $records;
                });
                $firstRecord = $wastageRecords->first();
                return redirect()->route('wastage.show', $firstRecord->id)
                    ->with('success', $postsOnSave
                        ? 'Wastage record saved and posted. Inventory stock updated.'
                        : 'Wastage records created successfully.');
            } else {
                // Single item approach (fallback)
                $wastage = $this->wastageService->createWastage($data, $user->id);
                return redirect()->route('wastage.show', $wastage->id)
                    ->with('success', 'Wastage record created successfully.');
            }

        } catch (\DomainException $e) {
            // Stock moved between the check above and the posting: the store reviews it again.
            throw \Illuminate\Validation\ValidationException::withMessages(['cartItems' => $e->getMessage()]);
        } catch (\Exception $e) {
            \Log::error('Wastage record creation failed: ' . $e->getMessage(), [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'user_id' => $user->id,
                'data' => $data
            ]);

            return back()->withInput()->withErrors(['error' => 'Failed to create wastage record: ' . $e->getMessage()]);
        }
    }

    /**
     * What saving this cart would do to stock. The Create page asks it before it sends the photos,
     * while the entity's Wastage Settings post a record as it is saved (no approval): items that
     * stop the save, and items the save takes below zero, which the store confirms first.
     */
    public function stockCheck(Request $request): JsonResponse
    {
        $data = $request->validate([
            'store_branch_id' => ['required', 'integer'],
            'cartItems' => ['required', 'array', 'min:1'],
            'cartItems.*.sap_masterfile_id' => ['nullable', 'integer'],
            'cartItems.*.pos_masterfile_id' => ['nullable', 'integer'],
            'cartItems.*.quantity' => ['required', 'numeric', 'min:0.01'],
            'cartItems.*.cost' => ['nullable', 'numeric'],
            'cartItems.*.reason' => ['nullable', 'string', 'max:255'],
        ]);

        $this->abortUnlessOwnStore(auth()->user(), (int) $data['store_branch_id']);

        return response()->json(
            $this->wastageService->saveStockCheck($this->wastageService->draftLines($data), (int) $data['store_branch_id'])
            + ['posts_on_save' => app(WastageApprovalSettingsService::class)->postsOnSave()]
        );
    }

    /** A record posted with no approval deducts stock at once, so the store has to be the user's own. */
    private function abortUnlessOwnStore($user, int $storeBranchId): void
    {
        $assigned = \App\Models\UserAssignedStoreBranch::where('user_id', $user->id)
            ->where('store_branch_id', $storeBranchId)
            ->exists();

        abort_unless($assigned, 403, 'You are not assigned to this store.');
    }

    /**
     * Display the specified wastage record
     */
    public function show(Wastage $wastage)
    {
        $user = auth()->user();

        // Check if user has access to this wastage record
        $assignedStoreIds = \App\Models\UserAssignedStoreBranch::where('user_id', $user->id)
            ->pluck('store_branch_id')
            ->toArray();

        if (!in_array($wastage->store_branch_id, $assignedStoreIds)) {
            abort(403, 'You do not have permission to view this wastage record');
        }

        // Load the primary wastage record with relationships
        $wastage->load([
            'storeBranch',
            'encoder',
            'approver1',
            'approver2',
            'canceller'
        ]);

        // Fetch all wastage records with the same wastage_no (grouped transaction)
        $relatedWastageRecords = Wastage::where('wastage_no', $wastage->wastage_no)
            ->with(['sapMasterfile', 'posMasterfile'])
            ->get();

        // Structure the data to match what Vue component expects
        $wastageData = [
            'id' => $wastage->id,
            'wastage_no' => $wastage->wastage_no,
            'store_branch_id' => $wastage->store_branch_id,
            'remarks' => $wastage->remarks,
            'wastage_status' => $wastage->wastage_status,
            'status_label' => $wastage->status_label,
            // Posted when the store saved it: approval was switched off for the entity.
            'posted_without_approval' => (bool) $wastage->posted_without_approval,
            'created_by' => $wastage->created_by,
            'wastage_date' => $wastage->wastageDay(),
            'created_at' => $wastage->created_at,
            'updated_at' => $wastage->updated_at,
            'storeBranch' => $wastage->storeBranch,
            'encoder' => $wastage->encoder,
            'approver1' => $wastage->approver1,
            'approver2' => $wastage->approver2,
            'canceller' => $wastage->canceller,
            'approved_level1_date' => $wastage->approved_level1_date,
            'approved_level2_date' => $wastage->approved_level2_date,
            'cancelled_date' => $wastage->cancelled_date,
            'image_urls' => json_decode($wastage->image_url, true) ?? [],
            'items' => $relatedWastageRecords->map(function ($record) {
                return [
                    'id' => $record->id,
                    'sap_masterfile_id' => $record->sap_masterfile_id,
                    'pos_masterfile_id' => $record->pos_masterfile_id,
                    'wastage_qty' => $record->wastage_qty,
                    'approverlvl1_qty' => $record->approverlvl1_qty,
                    'approverlvl2_qty' => $record->approverlvl2_qty,
                    'cost' => $record->cost,
                    'reason' => $record->reason,
                    'image_url' => $record->image_url, // Added this line to pass per-item images
                    // The line's item: its SAP row, or - a Sub-Prep line - the POS item under the same keys.
                    'sap_masterfile' => $record->lineItem(),
                ];
            })->toArray(),
        ];

        return Inertia::render('Wastage/Show', [
            'wastage' => $wastageData,
            'permissions' => [
                'can_view' => true, // Always true for show page
                'can_view_cost' => $user->hasPermissionTo('view cost wastage record'),
            ],
            'statusTransitions' => [], // Empty since we're removing action buttons
        ]);
    }

    /**
     * Display wastage record by wastage number and redirect to show page with ID
     */
    public function showByNumber(string $wastage_no)
    {
        try {
            // Find the first wastage record with the given wastage_no
            $wastage = Wastage::where('wastage_no', $wastage_no)->firstOrFail();

            // Redirect to the show page with the actual wastage ID
            return redirect()->route('wastage.show', $wastage->id);

        } catch (\Exception $e) {
            \Log::error('Wastage record not found by number: ' . $e->getMessage(), [
                'wastage_no' => $wastage_no,
                'error' => $e->getMessage()
            ]);

            abort(404, 'Wastage record not found: ' . $wastage_no);
        }
    }

    /**
     * Show the form for editing the specified wastage record
     */
    public function edit(Wastage $wastage)
    {
        $user = auth()->user();

        // Check if user can edit this wastage record
        if (!$this->wastageService->canUserPerformAction($wastage, 'edit', $user)) {
            // Provide more specific error messages based on why the edit failed
            if (!$user->hasPermissionTo('edit wastage record')) {
                abort(403, 'You do not have permission to edit wastage records.');
            } elseif (!$wastage->wastage_status->canBeEdited()) {
                abort(403, 'This record cannot be edited because it has status: ' . $wastage->wastage_status->getLabel() . '. Only PENDING records can be edited.');
            } elseif ($wastage->created_by != $user->id) {
                abort(403, 'You can only edit records you created.');
            } else {
                abort(403, 'You do not have permission to edit this wastage record.');
            }
        }

        // Get user's assigned stores
        $assignedStoreIds = \App\Models\UserAssignedStoreBranch::where('user_id', $user->id)
            ->pluck('store_branch_id')
            ->toArray();

        $branches = StoreBranch::whereIn('id', $assignedStoreIds)->get();
        // Fetch all wastage records with the same wastage_no
        $relatedWastageRecords = Wastage::where('wastage_no', $wastage->wastage_no)
            ->with([
                'storeBranch',
                'sapMasterfile',
                'posMasterfile',
                'encoder',
                'approver1',
                'approver2',
                'canceller'
            ])
            ->get();

        // Structure the data to match what Vue component expects
        $wastageData = [
            'id' => $wastage->id,
            'wastage_no' => $wastage->wastage_no,
            'store_branch_id' => $wastage->store_branch_id,
            'remarks' => $wastage->remarks,
            'wastage_status' => $wastage->wastage_status,
            'created_by' => $wastage->created_by,
            'created_at' => $wastage->created_at,
            'updated_at' => $wastage->updated_at,
            'image_urls' => json_decode($wastage->image_url, true) ?? [],
            'items' => $relatedWastageRecords->map(function ($record) {
                return [
                    'id' => $record->id,
                    'sap_masterfile_id' => $record->sap_masterfile_id,
                    'pos_masterfile_id' => $record->pos_masterfile_id,
                    'wastage_qty' => $record->wastage_qty,
                    'cost' => $record->cost,
                    'reason' => $record->reason,
                    'image_url' => $record->image_url, // Added this line
                    // The line's item: its SAP row, or - a Sub-Prep line - the POS item under the same keys.
                    'sap_masterfile' => $record->lineItem(),
                ];
            })->toArray(),
        ];

        return Inertia::render('Wastage/Edit', [
            'wastage' => $wastageData,
            'branches' => $branches->map(fn($branch) => [
                'value' => $branch->id,
                'label' => $branch->name . ' (' . $branch->branch_code . ')',
            ]),
            'canViewCost' => $user->hasPermissionTo('view cost wastage record'),
            // A record sends every line's photos in one save; the page checks it against these.
            'uploadLimits' => \App\Support\UploadLimits::forPage(WastageRequest::IMAGE_MAX_KB * 1024),
        ]);
    }

    /**
     * Update the specified wastage record
     */
    public function update(WastageRequest $request, Wastage $wastage)
    {
        $user = auth()->user();
        $data = $request->validated();

        // Check if user can edit this wastage record
        if (!$this->wastageService->canUserPerformAction($wastage, 'edit', $user)) {
            abort(403, 'You cannot edit this wastage record');
        }

        try {
            // Check if this is a multi-item update or single item update
            if (isset($data['items']) && is_array($data['items'])) {
                // Multi-item update with deletion support
                
                // Process images per item
                foreach ($data['items'] as $index => &$item) {
                    $itemImageUrls = [];
                    
                    // 1. Check for existing image URLs sent for this item
                    $existingUrls = $request->input("items.{$index}.existing_image_urls");
                    if (!empty($existingUrls)) {
                        if (is_string($existingUrls)) {
                            $parsed = json_decode($existingUrls, true);
                            if (json_last_error() === JSON_ERROR_NONE && is_array($parsed)) {
                                $itemImageUrls = array_merge($itemImageUrls, $parsed);
                            } else {
                                $itemImageUrls[] = $existingUrls;
                            }
                        } elseif (is_array($existingUrls)) {
                            // Strip /storage/ prefix if present
                            $strippedUrls = array_map(fn($url) => preg_replace('/^\/storage\//', '', $url), $existingUrls);
                            $itemImageUrls = array_merge($itemImageUrls, $strippedUrls);
                        }
                    }

                    // 2. Check for new files uploaded for this item
                    $newFiles = $request->file("items.{$index}.images");
                    if ($newFiles) {
                        foreach ($newFiles as $file) {
                            $imageUrl = $this->googleDriveService->uploadImage($file);
                            if (!$imageUrl) {
                                throw new \RuntimeException('Failed to save one of the wastage images. Please try again.');
                            }
                            $itemImageUrls[] = $imageUrl;
                        }
                    }

                    // Assign the JSON array string to the item, or null if empty
                    $item['image_url'] = !empty($itemImageUrls) ? json_encode($itemImageUrls) : null;
                }

                $result = $this->wastageService->updateMultipleWastageRecords($wastage, $data, $user->id);

                // Build detailed success message
                $existingUpdatedCount = $result['summary']['existing_updated_count'] ?? 0;
                $newCreatedCount = $result['summary']['new_created_count'] ?? 0;
                $deletedCount = $result['summary']['deleted_count'] ?? 0;
                $totalProcessed = $result['summary']['total_processed'] ?? 0;

                // Check if any items remain in the wastage group after deletion
                $remainingItemsCount = \App\Models\Wastage::where('wastage_no', $wastage->wastage_no)->count();
                $isWastageCompletelyDeleted = $remainingItemsCount === 0;

                $successMessage = '';
                if ($existingUpdatedCount > 0 && $newCreatedCount > 0 && $deletedCount > 0) {
                    $successMessage = "{$existingUpdatedCount} records updated, {$newCreatedCount} new records added, and {$deletedCount} records deleted successfully.";
                } elseif ($existingUpdatedCount > 0 && $newCreatedCount > 0 && $deletedCount === 0) {
                    $successMessage = "{$existingUpdatedCount} records updated and {$newCreatedCount} new records added successfully.";
                } elseif ($existingUpdatedCount > 0 && $newCreatedCount === 0 && $deletedCount > 0) {
                    $successMessage = "{$existingUpdatedCount} records updated and {$deletedCount} records deleted successfully.";
                } elseif ($existingUpdatedCount === 0 && $newCreatedCount > 0 && $deletedCount > 0) {
                    $successMessage = "{$newCreatedCount} new records added and {$deletedCount} records deleted successfully.";
                } elseif ($existingUpdatedCount > 0 && $newCreatedCount === 0 && $deletedCount === 0) {
                    $successMessage = "{$existingUpdatedCount} wastage records updated successfully.";
                } elseif ($existingUpdatedCount === 0 && $newCreatedCount > 0 && $deletedCount === 0) {
                    $successMessage = "{$newCreatedCount} new wastage records added successfully.";
                } elseif ($existingUpdatedCount === 0 && $newCreatedCount === 0 && $deletedCount > 0) {
                    $successMessage = "{$deletedCount} wastage records deleted successfully.";
                } else {
                    $successMessage = "Wastage records processed successfully.";
                }

                // Handle redirect logic
                if ($isWastageCompletelyDeleted) {
                    // If all items were deleted, redirect to index page
                    return redirect()->route('wastage.index')
                        ->with('success', "Wastage record #{$wastage->wastage_no} has been completely deleted. {$successMessage}");
                } else {
                    // If items remain, use the remaining record provided by the service for redirect
                    $remainingRecord = $result['remaining_record_for_redirect'] ?? null;

                    if ($remainingRecord) {
                        // Use the remaining record's ID for redirect (most efficient)
                        return redirect()->route('wastage.show', $remainingRecord->id)
                            ->with('success', $successMessage);
                    } else {
                        // Fallback: find any remaining record (defensive programming)
                        $fallbackRecord = \App\Models\Wastage::where('wastage_no', $wastage->wastage_no)
                            ->first();

                        if ($fallbackRecord) {
                            return redirect()->route('wastage.show', $fallbackRecord->id)
                                ->with('success', $successMessage);
                        } else {
                            // Last resort: redirect to index (shouldn't happen)
                            return redirect()->route('wastage.index')
                                ->with('success', "Wastage record #{$wastage->wastage_no} updated. {$successMessage}");
                        }
                    }
                }
            } else {
                // Single item update (fallback for backward compatibility)
                $updatedWastage = $this->wastageService->updateWastage($wastage, $data, $user->id);

                return redirect()->route('wastage.show', $updatedWastage->id)
                    ->with('success', 'Wastage record updated successfully.');
            }

        } catch (\Exception $e) {
            \Log::error('Wastage record update failed: ' . $e->getMessage(), [
                'error' => $e->getMessage(),
                'wastage_id' => $wastage->id,
                'user_id' => $user->id
            ]);

            return back()->withInput()->withErrors(['error' => 'Failed to update wastage record: ' . $e->getMessage()]);
        }
    }

    /**
     * Remove the specified wastage record
     */
    public function destroy(Wastage $wastage)
    {
        $user = auth()->user();

        // Check if user can delete this wastage record
        if (!$this->wastageService->canUserPerformAction($wastage, 'delete', $user)) {
            abort(403, 'You cannot delete this wastage record');
        }

        try {
            DB::beginTransaction();

            // Only allow deletion of pending records
            if ($wastage->wastage_status !== WastageStatus::PENDING) {
                throw new \Exception('Only pending wastage records can be deleted');
            }

            $wastageNo = $wastage->wastage_no;
            $remainingItemsCount = \App\Models\Wastage::where('wastage_no', $wastageNo)->count();

            $wastage->delete();

            // Check if this was the last item in the wastage group
            $isWastageCompletelyDeleted = $remainingItemsCount <= 1;

            DB::commit();

            $successMessage = $isWastageCompletelyDeleted
                ? "Wastage record #{$wastageNo} has been completely deleted."
                : "Wastage record deleted successfully.";

            return redirect()->route('wastage.index')
                ->with('success', $successMessage);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Wastage record deletion failed: ' . $e->getMessage(), [
                'error' => $e->getMessage(),
                'wastage_id' => $wastage->id,
                'user_id' => $user->id
            ]);

            return back()->withErrors(['error' => 'Failed to delete wastage record: ' . $e->getMessage()]);
        }
    }

    /**
     * Export the records the Wastage Record list shows to Excel. The costs go only to a user who
     * sees them on the page.
     */
    public function export(Request $request)
    {
        $user = auth()->user();

        if (!$user->hasPermissionTo('export wastage record')) {
            abort(403, 'You do not have permission to export wastage records');
        }

        // Every record of every store (13,400 lines in December 2026) takes about 310 MB and 20 seconds.
        ini_set('memory_limit', '1024M');
        set_time_limit(300);

        try {
            $filters = $this->listFilters($request, app(WastageApprovalSettingsService::class)->sharedConfig());

            $export = new WastageExport(
                $this->wastageService->prepareExportData($user, $filters),
                $user->hasPermissionTo('view cost wastage record')
            );

            return Excel::download($export, 'wastage_records_' . now()->format('Y_m_d_His') . '.xlsx');

        } catch (\Exception $e) {
            \Log::error('Wastage export failed: ' . $e->getMessage(), [
                'error' => $e->getMessage(),
                'user_id' => $user->id,
                'filters' => $filters ?? []
            ]);

            return back()->withErrors(['error' => 'Failed to export wastage records: ' . $e->getMessage()]);
        }
    }

    /**
     * Approve wastage record (Level 1)
     */
    public function approveLevel1(Request $request, Wastage $wastage): RedirectResponse
    {
        $user = auth()->user();

        try {
            $this->wastageService->updateWastageStatus($wastage, WastageStatus::APPROVED_LVL1, $user->id);

            return redirect()
                ->route('wastage.show', $wastage)
                ->with('success', 'Wastage record approved at level 1 successfully.');

        } catch (\Exception $e) {
            \Log::error('Failed to approve wastage record at level 1: ' . $e->getMessage(), [
                'wastage_id' => $wastage->id,
                'user_id' => $user->id,
                'error' => $e->getMessage()
            ]);

            return back()
                ->with('error', 'Failed to approve wastage record: ' . $e->getMessage())
                ->withInput();
        }
    }

    /**
     * Approve wastage record (Level 2)
     */
    public function approveLevel2(Request $request, Wastage $wastage): RedirectResponse
    {
        $user = auth()->user();

        try {
            $this->wastageService->updateWastageStatus($wastage, WastageStatus::APPROVED_LVL2, $user->id);

            return redirect()
                ->route('wastage.show', $wastage)
                ->with('success', 'Wastage record approved at level 2 successfully.');

        } catch (\Exception $e) {
            \Log::error('Failed to approve wastage record at level 2: ' . $e->getMessage(), [
                'wastage_id' => $wastage->id,
                'user_id' => $user->id,
                'error' => $e->getMessage()
            ]);

            return back()
                ->with('error', 'Failed to approve wastage record: ' . $e->getMessage())
                ->withInput();
        }
    }

    /**
     * Cancel wastage record
     */
    public function cancel(Request $request, Wastage $wastage): RedirectResponse
    {
        $user = auth()->user();

        $validated = $request->validate([
            'cancellation_remarks' => 'nullable|string|max:1000',
        ]);

        try {
            $this->wastageService->updateWastageStatus($wastage, WastageStatus::CANCELLED, $user->id);

            // Update reason if provided
            if (!empty($validated['cancellation_remarks'])) {
                $wastage->update([
                    'reason' => $validated['cancellation_remarks']
                ]);
            }

            return redirect()
                ->route('wastage.show', $wastage)
                ->with('success', 'Wastage record cancelled successfully.');

        } catch (\Exception $e) {
            \Log::error('Failed to cancel wastage record: ' . $e->getMessage(), [
                'wastage_id' => $wastage->id,
                'user_id' => $user->id,
                'error' => $e->getMessage()
            ]);

            return back()
                ->with('error', 'Failed to cancel wastage record: ' . $e->getMessage())
                ->withInput();
        }
    }

    /**
     * Get available items for wastage from a specific store
     */
    public function getAvailableItems(Request $request): JsonResponse
    {
        $request->validate([
            'store_id' => 'required|integer|exists:store_branches,id'
        ]);

        $storeId = $request->input('store_id');
        $search = $request->input('search');

        try {
            $query = SAPMasterfile::where('is_active', true)
                ->whereNotNull('ItemCode')
                ->where('ItemCode', '!=', '')
                ->whereNotNull('ItemDescription')
                ->orderBy('ItemDescription')
                ->orderBy('ItemCode')
                ->orderBy('id');

            if ($search) {
                $query->where(function($q) use ($search) {
                    $q->where('ItemCode', 'like', "%{$search}%")
                      ->orWhere('ItemDescription', 'like', "%{$search}%");
                });
            }

            // A Sub-Prep's own SAP rows (TC lists its mixes there to count them) are not wasted as
            // an item: the mix holds no stock. It is wasted as the Sub-Prep below, by its raw materials.
            $storeEntityId = \App\Http\Services\InventoryMovementService::entitiesOf([(int) $storeId])[(int) $storeId] ?? null;
            $subPrepCodes = \App\Support\SubPrepBreakdown::forEntities([$storeEntityId])->codesOf($storeEntityId);
            if ($subPrepCodes !== []) {
                $query->whereNotIn('ItemCode', $subPrepCodes);
            }

            // Every unit SAP defines is wastable (Gm too, with no Gm/Gm row), once per unit.
            $limit = $search ? 50 : 100;
            $candidates = $query->limit($limit * 4)->get();

            // A search also finds a POS product by its POS code or description: a Sub-Prep, or a
            // finished good. It is wasted as itself, the one row of its group; its raw materials
            // are not listed (they are deducted through its BOM when the wastage is approved).
            [$products, $moreProducts] = $search ? $this->productsMatching($search) : [collect(), false];
            $recipes = \App\Support\SubPrepRecipe::forItems($products);

            // Each item's SOH sits on its SAP base-unit row; every unit shows it converted.
            $sapRows = SAPMasterfile::whereIn('ItemCode', $candidates->pluck('ItemCode')->unique()->values()->all())
                ->orderBy('id')->get();
            $stockUnits = $sapRows->groupBy('ItemCode')
                ->map(fn ($rows) => \App\Support\ItemStockUnit::fromRows($rows));
            $wastable = fn ($item) => $stockUnits->get($item->ItemCode)?->stockRowFor($item->AltUOM)
                && $stockUnits->get($item->ItemCode)?->factor($item->AltUOM);

            // A plain collection: an empty Eloquent one would merge stock row ids as models.
            $items = \App\Support\ItemStockUnit::onePerUnit($candidates)
                ->filter($wastable)
                ->sortBy(fn ($item) => [$item->ItemDescription, $item->ItemCode, $item->id])
                ->take($limit)
                ->values()
                ->toBase();

            $itemIds = $items
                ->map(fn ($item) => $stockUnits->get($item->ItemCode)?->stockRowFor($item->AltUOM)?->id)
                ->merge($recipes->flatten(1)->map(fn ($ingredient) => $ingredient['stock_row']?->id))
                ->filter()->unique()->values()->all();

            $stockByProductId = DB::table('product_inventory_stock_managers')
                ->select(
                    'product_inventory_id',
                    DB::raw('SUM(CASE
                        WHEN action IN (\'add\', \'add_quantity\') THEN quantity
                        WHEN action = \'out\' THEN -quantity
                        ELSE 0
                    END) as stock_on_hand')
                )
                ->where('store_branch_id', $storeId)
                ->whereIn('product_inventory_id', $itemIds)
                ->groupBy('product_inventory_id')
                ->get()
                ->keyBy('product_inventory_id');

            $supplierCosts = \App\Support\SupplierUnitCost::forItems($items->pluck('ItemCode'));

            $present = function ($item) use ($stockByProductId, $stockUnits, $supplierCosts) {
                $stockUnit = $stockUnits->get($item->ItemCode);
                $factor = $stockUnit?->factor($item->AltUOM);
                $stockRow = $stockUnit?->stockRowFor($item->AltUOM);
                $baseSoh = $stockRow ? ($stockByProductId->get($stockRow->id)->stock_on_hand ?? 0) : 0;
                $soh = $factor ? $baseSoh / $factor : 0;

                return [
                    'id' => $item->id,
                    'item_code' => $item->ItemCode,
                    'description' => $item->ItemDescription ?: "Product Item {$item->ItemCode}",
                    'uom' => $item->BaseUOM,
                    'alt_uom' => $item->AltUOM,
                    'cost_per_quantity' => $supplierCosts->for($item->ItemCode, $stockUnit, $item->AltUOM),
                    'stock' => round($soh ?: 0, 4),
                ];
            };

            // Wastage Settings, per entity: whether an item with no stock on hand may be added.
            $allowOutOfStock = app(WastageApprovalSettingsService::class)->allowsOutOfStockItems();

            $productRows = $products->map(fn ($product, $posCode) => $this->productRow($product, $recipes->get($posCode), $stockByProductId, $allowOutOfStock) + [
                'product' => [
                    'code' => $product->POSCode, 'description' => $product->POSDescription, 'sub_prep' => $product->isSubPrep(),
                    'uom' => $product->wastageUnit(), 'type' => $product->wastageType(),
                ],
            ]);

            $processedItems = $items->map($present)->concat($productRows->values())->values();

            return response()->json([
                'items' => $processedItems,
                'total_items' => $processedItems->count(),
                'more_products' => $moreProducts,
                'allow_out_of_stock' => $allowOutOfStock,
            ]);

        } catch (\Exception $e) {
            \Log::error('getAvailableItems error for store ' . $storeId . ': ' . $e->getMessage());

            return response()->json([
                'error' => 'Failed to fetch items',
                'message' => 'Database query timeout or error. Please try again.',
                'items' => []
            ], 500);
        }
    }

    /**
     * The POS products whose POS code or description matches the search - Sub-Preps and
     * finished goods alike - keyed by upper-case POS code, and whether more matched than the
     * ones returned. A Sub-Prep is listed even when inactive, so its row can say why it cannot
     * be added; a finished good no longer sold is left out, or a discontinued menu would fill
     * the ten places.
     *
     * @return array{0: \Illuminate\Support\Collection<string, POSMasterfile>, 1: bool}
     */
    private function productsMatching(string $search, int $maxProducts = 10): array
    {
        $isSubPrep = 'UPPER(LTRIM(RTRIM([Category]))) = ?';
        $wastable = fn ($query) => $query->where(function ($either) use ($isSubPrep) {
            $either->where('is_active', true)->orWhereRaw($isSubPrep, [POSMasterfile::SUB_PREP_CATEGORY]);
        });

        // Matched on the BOM, so a product with no recipe is not offered.
        $posCodes = POSMasterfileBOM::query()
            ->where(function ($q) use ($search) {
                $q->where('POSCode', 'like', "%{$search}%")
                  ->orWhere('POSDescription', 'like', "%{$search}%");
            })
            ->whereIn('POSCode', POSMasterfile::query()->select('POSCode')->tap($wastable))
            ->groupBy('POSCode')
            ->orderByRaw('MIN(POSDescription)')
            ->orderBy('POSCode')
            ->limit($maxProducts + 1)
            ->pluck('POSCode');

        $key = fn ($posCode) => strtoupper(trim((string) $posCode));
        $byCode = POSMasterfile::whereIn('POSCode', $posCodes->take($maxProducts)->all())
            ->tap($wastable)
            ->orderBy('id')
            ->get()
            ->keyBy(fn ($posItem) => $key($posItem->POSCode));

        $products = $posCodes->take($maxProducts)
            ->mapWithKeys(fn ($posCode) => [$key($posCode) => $byCode->get($key($posCode))])
            ->filter();

        return [$products, $posCodes->count() > $maxProducts];
    }

    /**
     * The row that adds a POS product - a Sub-Prep or a finished good - to a wastage record as
     * itself. It holds no stock of its own, so `stock` is how many of its units the raw
     * materials on hand cover, and it cannot be added (`blocked_reason`) while one of them is
     * out or cannot be deducted. With out-of-stock items allowed (Wastage Settings), an
     * out-of-stock raw material is only noted (`stock_note`).
     *
     * @param  \Illuminate\Support\Collection  $ingredients  as SubPrepRecipe::ingredients() returns them
     * @param  \Illuminate\Support\Collection  $stockByProductId  stock on hand per SAP stock row id
     */
    private function productRow(POSMasterfile $product, $ingredients, $stockByProductId, bool $allowOutOfStock = false): array
    {
        $outOfStock = [];
        $unconverted = [];
        $covers = null;
        // What one unit of the product takes from each stock row, in that row's unit: a raw
        // material may be on the BOM twice (in two units, or once more inside a prep mix).
        $needs = [];

        foreach ($ingredients as $ingredient) {
            $name = $ingredient['item_description'] ?: $ingredient['item_code'];

            if (! $ingredient['stock_row'] || ! $ingredient['factor']) {
                $unconverted[$name] = $name;
                continue;
            }

            $needs[$ingredient['stock_row']->id] ??= ['name' => $name, 'qty' => 0.0];
            $needs[$ingredient['stock_row']->id]['qty'] += $ingredient['bom_qty'] * $ingredient['factor'];
        }

        foreach ($needs as $stockRowId => $need) {
            // A negative BOM Qty gives the item back, so its stock never limits the wastage.
            if ($need['qty'] <= 0) {
                continue;
            }

            // On hand, then how many units of the product that makes.
            $onHand = (float) ($stockByProductId->get($stockRowId)->stock_on_hand ?? 0);
            if ($onHand <= 0) {
                $outOfStock[] = $need['name'];
            }
            $covers = min($covers ?? INF, $onHand / $need['qty']);
        }

        $unconverted = array_values($unconverted);

        $blockedReason = match (true) {
            ! $product->is_active => 'Inactive in the POS Masterlist',
            // A finished good with no UOM is wasted by the Order; a Sub-Prep needs its unit.
            $product->wastageUnit() === '' => 'No UOM in the POS Masterlist',
            $ingredients->isEmpty() => 'Its BOM has no quantities',
            $unconverted !== [] => 'No unit conversion in the SAP Masterlist for ' . implode(', ', $unconverted),
            $outOfStock !== [] && ! $allowOutOfStock => 'Out of stock: ' . implode(', ', $outOfStock),
            default => null,
        };

        return [
            'id' => null,
            'pos_masterfile_id' => $product->id,
            'sub_prep' => $product->isSubPrep(),
            'pos_item_type' => $product->wastageType(),
            'item_code' => $product->POSCode,
            'description' => $product->POSDescription,
            'uom' => $product->wastageUnit(),
            'alt_uom' => $product->wastageUnit(),
            // A Sub-Prep: its Cost on the Supplier Items list for this unit. A finished good:
            // the total cost of its BOM. Never the SRP.
            'cost_per_quantity' => \App\Support\SubPrepRecipe::unitCost($product, $ingredients),
            'stock' => $blockedReason === null ? round(max(0.0, (float) $covers), 4) : 0,
            'blocked_reason' => $blockedReason,
            'stock_note' => $blockedReason === null && $outOfStock !== [] ? 'Out of stock: ' . implode(', ', $outOfStock) : null,
        ];
    }

    /**
     * Get item details including stock information
     */
    public function getItemDetails(Request $request): JsonResponse
    {
        $request->validate([
            'item_code' => 'required|string',
            'store_id' => 'required|integer|exists:store_branches,id'
        ]);

        try {
            $item = SAPMasterfile::where('ItemCode', $request->input('item_code'))
                ->where('is_active', true)
                ->first();

            if (!$item) {
                return response()->json(['error' => 'Item not found'], 404);
            }

            return response()->json([
                'item' => [
                    'id' => $item->id,
                    'item_code' => $item->ItemCode,
                    'description' => $item->ItemDescription,
                    'uom' => $item->BaseUOM,
                    'alt_uom' => $item->AltUOM,
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Failed to fetch item details: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get available status transitions for the current user
     */
    private function getAvailableStatusTransitions(?WastageStatus $currentStatus, $user): array
    {
        if (!$currentStatus) {
            return [];
        }

        $transitions = [];

        switch ($currentStatus) {
            case WastageStatus::PENDING:
                $transitions[] = [
                    'action' => 'approve_level1',
                    'label' => 'Approve Level 1',
                    'nextStatus' => WastageStatus::APPROVED_LVL1->value,
                    'color' => 'blue',
                ];
                $transitions[] = [
                    'action' => 'cancel',
                    'label' => 'Cancel',
                    'nextStatus' => WastageStatus::CANCELLED->value,
                    'color' => 'red',
                ];
                break;

            case WastageStatus::APPROVED_LVL1:
                $transitions[] = [
                    'action' => 'approve_level2',
                    'label' => 'Approve Level 2',
                    'nextStatus' => WastageStatus::APPROVED_LVL2->value,
                    'color' => 'green',
                ];
                $transitions[] = [
                    'action' => 'cancel',
                    'label' => 'Cancel',
                    'nextStatus' => WastageStatus::CANCELLED->value,
                    'color' => 'red',
                ];
                break;
        }

        return $transitions;
    }
}
