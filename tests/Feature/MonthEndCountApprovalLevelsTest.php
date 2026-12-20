<?php

use App\Http\Controllers\MECApproval2Controller;
use App\Http\Controllers\MonthEndCountApprovalController;
use App\Http\Controllers\MonthEndCountController;
use App\Http\Controllers\MonthEndScheduleController;
use App\Http\Services\MonthEndClosedPeriodService;
use App\Http\Services\MonthEndCountSettingsService;
use App\Models\Entity;
use App\Models\MonthEndCountItem;
use App\Models\MonthEndCountSetting;
use App\Models\MonthEndSchedule;
use App\Models\ProductInventoryStockManager;
use App\Models\SAPMasterfile;
use App\Models\StoreBranch;
use App\Models\User;
use App\Models\UserAssignedStoreBranch;
use App\Services\MonthEndStockAdjustment;
use App\Support\EntityContext;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

// Controllers are called directly: every test HTTP request disconnects the
// database on terminate(), which rolls back RefreshDatabase's transaction.

afterEach(fn () => Carbon::setTestNow());

/**
 * August's count (Aug 31) of one store, on Sep 1: one item with 8 on the books and 5 counted,
 * its row in the given status. `$levels` is the entity's saved approval levels; null saves none.
 */
function mecLevelsFixture(string $status, ?int $levels = null): array
{
    Carbon::setTestNow(Carbon::parse('2026-09-01 10:00', 'Asia/Manila'));

    $entity = Entity::create(['name' => 'Levels Entity', 'code' => 'LV'.uniqid(), 'is_active' => true]);
    app(EntityContext::class)->set($entity->id);

    Permission::findOrCreate('approve month end count level 1');
    Permission::findOrCreate('approve month end count level 2');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $store = StoreBranch::create(['branch_code' => 'TLV', 'brand_code' => 'TLV', 'name' => 'Levels Store', 'store_status' => 'Active', 'is_active' => 1]);

    $storeUser = User::factory()->create();
    UserAssignedStoreBranch::create(['user_id' => $storeUser->id, 'store_branch_id' => $store->id]);
    $level1 = User::factory()->create();
    $level1->givePermissionTo('approve month end count level 1');
    $level2 = User::factory()->create();
    $level2->givePermissionTo('approve month end count level 2');

    $schedule = MonthEndSchedule::create(['year' => 2026, 'month' => 8, 'calculated_date' => '2026-08-31', 'created_by' => $level1->id]);

    $sap = SAPMasterfile::create(['ItemCode' => 'LVL-A', 'ItemDescription' => 'Counted Item', 'AltQty' => 1, 'BaseQty' => 1, 'AltUOM' => 'PC', 'BaseUOM' => 'PC', 'is_active' => true]);
    ProductInventoryStockManager::create([
        'product_inventory_id' => $sap->id, 'store_branch_id' => $store->id, 'quantity' => 8, 'action' => 'add',
        'transaction_date' => '2026-08-01', 'unit_cost' => 0, 'total_cost' => 0, 'remarks' => 'Received',
    ]);
    MonthEndCountItem::create([
        'month_end_schedule_id' => $schedule->id,
        'branch_id' => $store->id,
        'sap_masterfile_id' => $sap->id,
        'item_code' => 'LVL-A',
        'item_name' => 'Counted Item',
        'uom' => 'PC',
        'bulk_qty' => 5,
        'loose_qty' => 0,
        'total_qty' => 5,
        'status' => $status,
        'created_by' => $storeUser->id,
    ]);

    if ($levels !== null) {
        MonthEndCountSetting::updateOrCreate(['entity_id' => $entity->id], ['approval_levels' => $levels]);
    }

    return compact('entity', 'store', 'storeUser', 'level1', 'level2', 'schedule', 'sap');
}

function mecLevelsRow(array $f): MonthEndCountItem
{
    return MonthEndCountItem::where('month_end_schedule_id', $f['schedule']->id)->where('branch_id', $f['store']->id)->sole();
}

function mecLevelsSoh(array $f): float
{
    return (float) app(MonthEndStockAdjustment::class)->balance((int) $f['sap']->id, (int) $f['store']->id);
}

function mecLevelsSubmit(array $f)
{
    test()->actingAs($f['storeUser']);

    return app(MonthEndCountController::class)->submitForApproval(Request::create('/month-end-count/submit', 'POST'), $f['schedule'], $f['store']);
}

it('requires two levels until an entity saves its own, and keeps the choice per entity', function () {
    $f = mecLevelsFixture('uploaded');
    $settings = app(MonthEndCountSettingsService::class);
    $other = Entity::create(['name' => 'Other Entity', 'code' => 'OT'.uniqid(), 'is_active' => true]);

    expect($settings->approvalLevels())->toBe(2)
        ->and($settings->approvalConfig())->toBe(['required_levels' => 2, 'show_level1' => true, 'show_level2' => true]);

    // The office saves the Configuration tab with approval switched off.
    app(MonthEndScheduleController::class)->updateSettings(Request::create('/month-end-schedules/settings', 'PUT', [
        'approval_levels' => 0, 'upload_cutoff_time' => '23:59',
    ] + MonthEndCountSetting::defaults()));

    expect($settings->approvalLevels())->toBe(0)
        ->and($settings->approvalLevels($f['entity']->id))->toBe(0)
        ->and($settings->approvalLevels($other->id))->toBe(2)
        // Nothing waits for an approval: neither approval page has anything to show.
        ->and($settings->approvalConfig())->toBe(['required_levels' => 0, 'show_level1' => false, 'show_level2' => false]);

    // A stored value outside 0-2 reads as the two levels of before.
    MonthEndCountSetting::where('entity_id', $f['entity']->id)->update(['approval_levels' => 7]);
    expect($settings->approvalLevels())->toBe(2);
});

it('posts the count when the store submits it while the entity requires no approval', function () {
    $f = mecLevelsFixture('uploaded', 0);

    $response = mecLevelsSubmit($f);

    $row = mecLevelsRow($f);
    expect(session('errors')?->all() ?? [])->toBe([])
        ->and($response->getTargetUrl())->toBe(route('month-end-count.index'))
        ->and(session('success'))->toBe('Count submitted and posted. Inventory updated. No approval is required.')
        ->and($row->status)->toBe('level2_approved')
        ->and((int) $row->level2_approved_by)->toBe($f['storeUser']->id)
        ->and($row->level2_approved_at)->not->toBeNull()
        // Nobody approved at Level 1.
        ->and($row->level1_approved_by)->toBeNull()
        ->and($f['schedule']->fresh()->status)->toBe('level2_approved')
        // Stock is what was counted, and the period is closed for the store.
        ->and(mecLevelsSoh($f))->toBe(5.0)
        ->and(app(MonthEndClosedPeriodService::class)->closedThroughFor($f['store']->id))->toBe('2026-08-31');
});

it('makes Level 1 the final approval while the entity requires one level', function () {
    $f = mecLevelsFixture('uploaded', 1);

    // The submit only hands the count to Level 1.
    mecLevelsSubmit($f);
    expect(session('success'))->toBe('Count submitted for Level 1 approval.')
        ->and(mecLevelsRow($f)->status)->toBe('pending_level1_approval')
        ->and(mecLevelsSoh($f))->toBe(8.0);

    test()->actingAs($f['level1']);
    $response = app(MonthEndCountApprovalController::class)->approveLevel1($f['schedule']->id, $f['store']->id);

    $row = mecLevelsRow($f);
    expect(session('errors')?->all() ?? [])->toBe([])
        ->and($response->getTargetUrl())->toBe(route('month-end-count-approvals.index'))
        ->and(session('success'))->toContain('Level 1 is the final approval')
        ->and($row->status)->toBe('level2_approved')
        ->and((int) $row->level1_approved_by)->toBe($f['level1']->id)
        ->and((int) $row->level2_approved_by)->toBe($f['level1']->id)
        ->and(mecLevelsSoh($f))->toBe(5.0)
        ->and(app(MonthEndClosedPeriodService::class)->closedThroughFor($f['store']->id))->toBe('2026-08-31');
});

it('keeps the two levels of before for an entity that saved nothing', function () {
    $f = mecLevelsFixture('uploaded');

    mecLevelsSubmit($f);
    test()->actingAs($f['level1']);
    app(MonthEndCountApprovalController::class)->approveLevel1($f['schedule']->id, $f['store']->id);

    // Level 1 only hands the count on: nothing is posted yet.
    expect(mecLevelsRow($f)->status)->toBe('level1_approved')
        ->and(mecLevelsSoh($f))->toBe(8.0)
        ->and(app(MonthEndClosedPeriodService::class)->closedThroughFor($f['store']->id))->toBeNull();

    test()->actingAs($f['level2']);
    app(MECApproval2Controller::class)->approveLevel2($f['schedule']->id, $f['store']->id);

    $row = mecLevelsRow($f);
    expect(session('errors')?->all() ?? [])->toBe([])
        ->and($row->status)->toBe('level2_approved')
        ->and((int) $row->level1_approved_by)->toBe($f['level1']->id)
        ->and((int) $row->level2_approved_by)->toBe($f['level2']->id)
        ->and(mecLevelsSoh($f))->toBe(5.0);
});

it('finishes at the level it waits at a count submitted before approval was switched off', function () {
    // Waiting for Level 1 when approval is switched off: Level 1 is its final approval.
    $f = mecLevelsFixture('pending_level1_approval', 0);
    $settings = app(MonthEndCountSettingsService::class);

    expect($settings->approvalConfig())->toBe(['required_levels' => 0, 'show_level1' => true, 'show_level2' => false]);

    test()->actingAs($f['level1']);
    app(MonthEndCountApprovalController::class)->approveLevel1($f['schedule']->id, $f['store']->id);

    expect(mecLevelsRow($f)->status)->toBe('level2_approved')
        ->and(mecLevelsSoh($f))->toBe(5.0)
        ->and($settings->approvalConfig())->toBe(['required_levels' => 0, 'show_level1' => false, 'show_level2' => false]);
});

it('still finishes at Level 2 a count that reached it before the levels were lowered', function () {
    $f = mecLevelsFixture('level1_approved', 0);

    expect(app(MonthEndCountSettingsService::class)->approvalConfig())->toBe(['required_levels' => 0, 'show_level1' => false, 'show_level2' => true]);

    test()->actingAs($f['level2']);
    app(MECApproval2Controller::class)->approveLevel2($f['schedule']->id, $f['store']->id);

    expect(session('errors')?->all() ?? [])->toBe([])
        ->and(mecLevelsRow($f)->status)->toBe('level2_approved')
        ->and(mecLevelsSoh($f))->toBe(5.0);
});

it('posts nothing and leaves the count with the store when the posting fails', function () {
    $f = mecLevelsFixture('uploaded', 0);
    // A unit the item's stock cannot be converted from.
    MonthEndCountItem::query()->update(['uom' => 'CRATE']);

    mecLevelsSubmit($f);

    expect(session('errors')->first())->toContain('Count units or quantities require reconciliation for LVL-A')
        ->and(mecLevelsRow($f)->status)->toBe('uploaded')
        ->and(mecLevelsSoh($f))->toBe(8.0);
});
