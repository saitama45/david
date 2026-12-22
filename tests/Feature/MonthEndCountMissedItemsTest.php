<?php

use App\Http\Controllers\MonthEndCountController;
use App\Http\Controllers\MonthEndCountMissedItemsController;
use App\Http\Controllers\MonthEndScheduleController;
use App\Models\Entity;
use App\Models\MonthEndCountItem;
use App\Models\MonthEndCountTemplate;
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
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

// Controllers are called directly: every test HTTP request disconnects the
// database on terminate(), which rolls back RefreshDatabase's transaction.

afterEach(fn () => Carbon::setTestNow());

/**
 * August's count (Aug 31) of one store, posted on Sep 1. The template lists three items: MIS-A was
 * counted (5), MIS-B was left blank (10 on the books, 2 sold on Sep 5 after the posting) and MIS-C
 * was left blank too. Accounting holds Add Missed Items; it is Sep 10.
 */
function missedFixture(string $status = 'level2_approved'): array
{
    Carbon::setTestNow(Carbon::parse('2026-09-01 10:00', 'Asia/Manila'));

    $entity = Entity::create(['name' => 'Missed Entity', 'code' => 'MS'.uniqid(), 'is_active' => true]);
    app(EntityContext::class)->set($entity->id);

    Permission::findOrCreate('add missed month end count items');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $store = StoreBranch::create(['branch_code' => 'TMS', 'brand_code' => 'TMS', 'name' => 'Missed Store', 'store_status' => 'Active', 'is_active' => 1]);
    $storeUser = User::factory()->create();
    UserAssignedStoreBranch::create(['user_id' => $storeUser->id, 'store_branch_id' => $store->id]);
    $accounting = User::factory()->create(['first_name' => 'Acct', 'last_name' => 'User']);
    $accounting->givePermissionTo('add missed month end count items');
    $other = User::factory()->create();

    $schedule = MonthEndSchedule::create(['year' => 2026, 'month' => 8, 'calculated_date' => '2026-08-31', 'created_by' => $accounting->id]);

    $sap = [];
    foreach (['MIS-A' => 'Counted Item', 'MIS-B' => 'Forgotten Item', 'MIS-C' => 'Other Blank Item'] as $code => $name) {
        $sap[$code] = SAPMasterfile::create(['ItemCode' => $code, 'ItemDescription' => $name, 'AltQty' => 1, 'BaseQty' => 1, 'AltUOM' => 'PC', 'BaseUOM' => 'PC', 'is_active' => true]);
        MonthEndCountTemplate::create(['item_code' => $code, 'item_name' => $name, 'uom' => 'PC', 'loose_uom' => 'PC', 'config' => '0', 'is_active' => true, 'created_by' => $accounting->id]);
    }

    $move = fn ($code, $qty, $action, $date) => ProductInventoryStockManager::create([
        'product_inventory_id' => $sap[$code]->id, 'store_branch_id' => $store->id, 'quantity' => $qty, 'action' => $action,
        'transaction_date' => $date, 'unit_cost' => 0, 'total_cost' => 0, 'remarks' => 'Fixture',
    ]);
    $move('MIS-A', 8, 'add', '2026-08-01');
    $move('MIS-B', 10, 'add', '2026-08-01');
    $move('MIS-B', 2, 'out', '2026-09-05');

    MonthEndCountItem::create([
        'month_end_schedule_id' => $schedule->id, 'branch_id' => $store->id, 'sap_masterfile_id' => $sap['MIS-A']->id,
        'item_code' => 'MIS-A', 'item_name' => 'Counted Item', 'uom' => 'PC', 'bulk_qty' => 5, 'loose_qty' => 0, 'total_qty' => 5,
        'status' => $status, 'created_by' => $storeUser->id,
        'level2_approved_by' => $status === 'level2_approved' ? $storeUser->id : null,
        'level2_approved_at' => $status === 'level2_approved' ? Carbon::now() : null,
    ]);

    Carbon::setTestNow(Carbon::parse('2026-09-10 14:00', 'Asia/Manila'));

    return compact('entity', 'store', 'storeUser', 'accounting', 'other', 'schedule', 'sap');
}

function missedTemplateId(string $code): int
{
    return (int) MonthEndCountTemplate::where('item_code', $code)->value('id');
}

function missedAdd(array $f, array $lines, string $reason = 'Forgot the chiller shelf')
{
    test()->actingAs($f['accounting']);

    return app(MonthEndCountMissedItemsController::class)->store(
        Request::create('/month-end-count/missed-items', 'POST', ['lines' => $lines, 'reason' => $reason]),
        $f['schedule'], $f['store']
    );
}

function missedProps($response): array
{
    return (fn () => $this->props)->call($response);
}

function missedSoh(array $f, string $code): float
{
    return (float) app(MonthEndStockAdjustment::class)->balance((int) $f['sap'][$code]->id, (int) $f['store']->id);
}

it('adds a forgotten item to the posted count and posts it as of the day the count was posted', function () {
    $f = missedFixture();

    $response = missedAdd($f, [['template_id' => missedTemplateId('MIS-B'), 'bulk_qty' => 7, 'loose_qty' => null]]);

    $line = MonthEndCountItem::where('branch_id', $f['store']->id)->where('item_code', 'MIS-B')->sole();
    expect(session('success'))->toBe('1 missed item was added to the count and posted to stock.')
        ->and($response->getTargetUrl())->toBe(route('month-end-count.missed-items.show', ['schedule' => $f['schedule']->id, 'branch' => $f['store']->id]))
        ->and($line->status)->toBe('level2_approved')
        ->and((float) $line->total_qty)->toBe(7.0)
        ->and((int) $line->level2_approved_by)->toBe($f['accounting']->id)
        ->and((int) $line->added_after_posting_by)->toBe($f['accounting']->id)
        ->and($line->added_after_posting_reason)->toBe('Forgot the chiller shelf')
        ->and($line->added_after_posting_at)->not->toBeNull();

    // 10 on the books on Sep 1, counted 7: 3 out on Sep 1. The sale of Sep 5 still counts.
    $movement = ProductInventoryStockManager::where('product_inventory_id', $f['sap']['MIS-B']->id)->where('remarks', 'like', '%MEC_REF::%')->sole();
    expect($movement->action)->toBe('out')
        ->and((float) $movement->quantity)->toBe(3.0)
        ->and(Carbon::parse($movement->transaction_date)->toDateString())->toBe('2026-09-01')
        ->and($movement->remarks)->toEndWith("||MEC_REF::{$f['schedule']->id},{$f['store']->id}")
        ->and(missedSoh($f, 'MIS-B'))->toBe(5.0)
        // The item the store counted is left as it was.
        ->and(missedSoh($f, 'MIS-A'))->toBe(8.0);
});

it('lists only the template items the count left out, and refuses an item already counted', function () {
    $f = missedFixture();
    test()->actingAs($f['accounting']);

    $props = missedProps(app(MonthEndCountMissedItemsController::class)->show($f['schedule'], $f['store']));
    expect(collect($props['missingLines'])->pluck('item_code')->all())->toBe(['MIS-B', 'MIS-C'])
        ->and($props['problem'])->toBeNull()
        ->and($props['countedLines'])->toBe(1)
        ->and($props['postedOn'])->toBe('Sep 1, 2026');

    expect(fn () => missedAdd($f, [['template_id' => missedTemplateId('MIS-A'), 'bulk_qty' => 9]]))
        ->toThrow(ValidationException::class, 'already in the count');

    // A line with no quantity, and a count with no reason, are refused too.
    expect(fn () => missedAdd($f, [['template_id' => missedTemplateId('MIS-B'), 'bulk_qty' => null, 'loose_qty' => null]]))
        ->toThrow(ValidationException::class, 'Enter the Bulk Qty or Loose Qty');
    expect(fn () => missedAdd($f, [['template_id' => missedTemplateId('MIS-B'), 'bulk_qty' => 1]], ''))
        ->toThrow(ValidationException::class);

    expect(MonthEndCountItem::where('branch_id', $f['store']->id)->count())->toBe(1)
        ->and(missedSoh($f, 'MIS-A'))->toBe(8.0);

    // Once added, the item is counted and leaves the list.
    missedAdd($f, [['template_id' => missedTemplateId('MIS-B'), 'bulk_qty' => 0]]);
    $props = missedProps(app(MonthEndCountMissedItemsController::class)->show($f['schedule'], $f['store']));
    expect(collect($props['missingLines'])->pluck('item_code')->all())->toBe(['MIS-C'])
        ->and($props['added'])->toHaveCount(1)
        ->and($props['added'][0]['added_by'])->toBe('Acct User')
        ->and(missedSoh($f, 'MIS-B'))->toBe(-2.0);
});

it('refuses a count that is not posted yet', function () {
    $f = missedFixture('uploaded');

    expect(fn () => missedAdd($f, [['template_id' => missedTemplateId('MIS-B'), 'bulk_qty' => 7]]))
        ->toThrow(ValidationException::class, 'is not posted yet');
    expect(MonthEndCountItem::count())->toBe(1);
});

it('refuses a count the store has counted again since', function () {
    $g = missedFixture();
    $september = MonthEndSchedule::create(['year' => 2026, 'month' => 9, 'calculated_date' => '2026-09-30', 'created_by' => $g['accounting']->id]);
    MonthEndCountItem::create([
        'month_end_schedule_id' => $september->id, 'branch_id' => $g['store']->id, 'sap_masterfile_id' => $g['sap']['MIS-A']->id,
        'item_code' => 'MIS-A', 'item_name' => 'Counted Item', 'uom' => 'PC', 'bulk_qty' => 4, 'loose_qty' => 0, 'total_qty' => 4,
        'status' => 'level2_approved', 'created_by' => $g['storeUser']->id, 'level2_approved_at' => Carbon::now(),
    ]);

    expect(fn () => missedAdd($g, [['template_id' => missedTemplateId('MIS-B'), 'bulk_qty' => 7]]))
        ->toThrow(ValidationException::class, 'later count posted (September 2026)');
    expect(missedSoh($g, 'MIS-B'))->toBe(8.0);
});

it('offers Add Missed Items in Store Progress to the permission holder only, and counts what was added', function () {
    $f = missedFixture();
    $details = function (User $user) use ($f) {
        test()->actingAs($user);
        $request = Request::create('/month-end-schedules/details', 'GET');
        $request->setUserResolver(fn () => $user);

        return collect(app(MonthEndScheduleController::class)->getDetails($request, $f['schedule'])->getData(true)['data'])
            ->firstWhere('id', $f['store']->id);
    };

    expect($details($f['other'])['can_add_missed_items'])->toBeFalse()
        ->and($details($f['other'])['missed_items_url'])->toBeNull();

    $row = $details($f['accounting']);
    expect($row['can_add_missed_items'])->toBeTrue()
        ->and($row['missed_items_url'])->toBe(route('month-end-count.missed-items.show', ['schedule' => $f['schedule']->id, 'branch' => $f['store']->id]))
        ->and($row['missed_items_added'])->toBe(0);

    missedAdd($f, [['template_id' => missedTemplateId('MIS-B'), 'bulk_qty' => 7], ['template_id' => missedTemplateId('MIS-C'), 'bulk_qty' => 1]]);
    expect($details($f['accounting'])['missed_items_added'])->toBe(2);

    // The pages are behind the permission.
    foreach (['month-end-count.missed-items.show', 'month-end-count.missed-items.store'] as $name) {
        expect(app('router')->getRoutes()->getByName($name)->gatherMiddleware())->toContain('permission:add missed month end count items');
    }
});

it('shows the store the template items it left blank before it submits', function () {
    $f = missedFixture('uploaded');
    test()->actingAs($f['storeUser']);
    $f['storeUser']->givePermissionTo(Permission::findOrCreate('view month end count transaction'));

    $props = missedProps(app(MonthEndCountController::class)->review($f['schedule'], $f['store']));
    expect(collect($props['uncountedTemplateItems'])->pluck('item_code')->all())->toBe(['MIS-B', 'MIS-C']);

    // Posted: nothing to warn about any more.
    MonthEndCountItem::where('branch_id', $f['store']->id)->update(['status' => 'level2_approved']);
    $props = missedProps(app(MonthEndCountController::class)->review($f['schedule'], $f['store']));
    expect($props['uncountedTemplateItems'])->toBe([]);
});
