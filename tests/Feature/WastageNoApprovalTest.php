<?php

use App\Enums\WastageStatus;
use App\Http\Controllers\WastageApprovalLevel1Controller;
use App\Http\Controllers\WastageController;
use App\Http\Services\WastageApprovalSettingsService;
use App\Http\Services\WastageService;
use App\Models\Entity;
use App\Models\ProductInventoryStock;
use App\Models\ProductInventoryStockManager;
use App\Models\SAPMasterfile;
use App\Models\Setting;
use App\Models\StoreBranch;
use App\Models\User;
use App\Models\UserAssignedStoreBranch;
use App\Models\Wastage;
use App\Support\EntityContext;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;

// Services and controllers are called directly, and a test sends one HTTP request at most, as
// its last step: every test HTTP request disconnects the database on terminate(), which rolls
// back RefreshDatabase's transaction.

/** A store of a new entity, a user assigned to it, and an item the store holds `$soh` of. */
function noApprovalFixture(?float $soh = 5): array
{
    $entity = Entity::create(['name' => 'No Approval Entity', 'code' => 'NA'.uniqid(), 'is_active' => true]);
    app(EntityContext::class)->set($entity->id);

    $user = User::factory()->create();
    $store = StoreBranch::create([
        'branch_code' => 'TNOA', 'brand_code' => 'TNOA', 'name' => 'No Approval Store', 'store_status' => 'Active', 'is_active' => 1,
    ]);
    UserAssignedStoreBranch::create(['user_id' => $user->id, 'store_branch_id' => $store->id]);

    $sap = SAPMasterfile::create([
        'ItemCode' => 'NOA-1', 'ItemDescription' => 'Whole Milk',
        'AltUOM' => 'PCK', 'BaseUOM' => 'PCK', 'AltQty' => 1, 'BaseQty' => 1, 'is_active' => true,
    ]);

    if ($soh !== null) {
        ProductInventoryStock::create([
            'product_inventory_id' => $sap->id, 'store_branch_id' => $store->id,
            'quantity' => $soh, 'recently_added' => 0, 'used' => 0,
        ]);
    }

    return compact('entity', 'user', 'store', 'sap');
}

/** What the Create page sends for one line of the item, once its photo is stored. */
function noApprovalCart(array $f, float $quantity = 2): array
{
    return [
        'store_branch_id' => $f['store']->id,
        'wastage_date' => now('Asia/Manila')->toDateString(),
        'remarks' => 'Spoiled overnight',
        'cartItems' => [[
            'sap_masterfile_id' => $f['sap']->id, 'quantity' => $quantity, 'cost' => 10, 'reason' => 'Spoilage',
            'image_url' => json_encode(['https://drive.test/evidence.jpg']),
        ]],
    ];
}

function noApprovalSoh(array $f): float
{
    return (float) ProductInventoryStock::where('product_inventory_id', $f['sap']->id)
        ->where('store_branch_id', $f['store']->id)->sole()->quantity;
}

it('keeps the approval levels and negative stock per entity, an entity without its own reading the value all shared', function () {
    $settings = app(WastageApprovalSettingsService::class);

    // What every entity shared before the settings were per entity.
    Setting::set(WastageApprovalSettingsService::REQUIRED_LEVELS_KEY, 1, 'integer');

    $tc = Entity::create(['name' => 'TC', 'code' => 'TC'.uniqid(), 'is_active' => true]);
    $nonos = Entity::create(['name' => 'Nonos', 'code' => 'NN'.uniqid(), 'is_active' => true]);

    app(EntityContext::class)->set($tc->id);
    expect($settings->requiredLevels())->toBe(1)
        ->and($settings->allowsNegativeStock())->toBeTrue();

    $settings->setRequiredLevels(0);
    $settings->setAllowNegativeStock(false);

    expect($settings->requiredLevels())->toBe(0)
        ->and($settings->postsOnSave())->toBeTrue()
        ->and($settings->level1IsFinal())->toBeTrue()
        ->and($settings->allowsNegativeStock())->toBeFalse();

    // The other entity is untouched, and so is the value they shared.
    app(EntityContext::class)->set($nonos->id);
    expect($settings->requiredLevels())->toBe(1)
        ->and($settings->postsOnSave())->toBeFalse()
        ->and($settings->allowsNegativeStock())->toBeTrue()
        ->and($settings->requiredLevels($tc->id))->toBe(0)
        ->and(Setting::get(WastageApprovalSettingsService::REQUIRED_LEVELS_KEY))->toBe(1);

    expect(fn () => $settings->setRequiredLevels(3))->toThrow(InvalidArgumentException::class);
});

it('hides both approval pages with approval off, and keeps Level 1 while a record still waits there', function () {
    $f = noApprovalFixture();
    $settings = app(WastageApprovalSettingsService::class);

    // Saved while two levels were required: it waits for Level 1.
    app(WastageService::class)->createMultipleWastageRecords(noApprovalCart($f), $f['user']->id);
    $settings->setRequiredLevels(0);

    expect($settings->sharedConfig())->toMatchArray([
        'required_levels' => 0, 'no_approval' => true, 'level1_is_final' => true,
        'has_in_flight_level1_records' => true, 'show_level1' => true, 'show_level2' => false,
    ]);

    Wastage::query()->update(['wastage_status' => WastageStatus::CANCELLED->value]);

    expect($settings->sharedConfig())->toMatchArray([
        'has_in_flight_level1_records' => false, 'show_level1' => false, 'show_level2' => false,
    ]);

    $settings->setRequiredLevels(2);
    expect($settings->sharedConfig())->toMatchArray(['no_approval' => false, 'level1_is_final' => false, 'show_level1' => true, 'show_level2' => true]);
});

it('posts a record as it is saved: stock deducted, final status, no approver', function () {
    $f = noApprovalFixture(5);
    $service = app(WastageService::class);
    app(WastageApprovalSettingsService::class)->setRequiredLevels(0);

    $records = $service->createMultipleWastageRecords(noApprovalCart($f, 2), $f['user']->id);
    $service->postWithoutApproval($records, $f['store']->id, $f['user']->id, false);

    $line = Wastage::sole();
    expect(noApprovalSoh($f))->toBe(3.0)
        ->and($line->wastage_status)->toBe(WastageStatus::APPROVED_LVL2)
        ->and($line->posted_without_approval)->toBeTrue()
        ->and($line->approved_level1_by)->toBeNull()
        ->and($line->approved_level2_by)->toBeNull()
        ->and($line->approved_level2_date)->not->toBeNull()
        ->and((float) $line->approverlvl2_qty)->toBe(2.0);

    $movement = ProductInventoryStockManager::where('store_branch_id', $f['store']->id)->sole();
    expect($movement->action)->toBe('out')
        ->and((float) $movement->quantity)->toBe(2.0)
        ->and($movement->remarks)->toBe('Wastage Posted Without Approval: '.$line->wastage_no);
});

it('checks a cart against stock before anything is stored, and needs the store to confirm a negative', function () {
    $f = noApprovalFixture(1);
    $service = app(WastageService::class);
    app(WastageApprovalSettingsService::class)->setRequiredLevels(0);

    $check = $service->saveStockCheck($service->draftLines(noApprovalCart($f, 2)), $f['store']->id);

    expect($check['blocked'])->toBe([])
        ->and($check['negative'])->toHaveCount(1)
        ->and($check['negative'][0])->toMatchArray(['item_code' => 'NOA-1', 'available' => 1.0, 'required' => 2.0, 'resulting' => -1.0])
        ->and($service->saveStockProblem($check, false))->toBe('Some items will go to negative stock. Review them and save again to confirm.')
        ->and($service->saveStockProblem($check, true))->toBeNull()
        // The check stored nothing.
        ->and(Wastage::count())->toBe(0);

    // Unconfirmed, the posting is refused and the record created with it does not stay behind.
    expect(fn () => DB::transaction(function () use ($service, $f) {
        $records = $service->createMultipleWastageRecords(noApprovalCart($f, 2), $f['user']->id);
        $service->postWithoutApproval($records, $f['store']->id, $f['user']->id, false);
    }))->toThrow(DomainException::class, 'negative stock');

    expect(Wastage::count())->toBe(0)
        ->and(noApprovalSoh($f))->toBe(1.0);

    // Confirmed, the stock on hand goes below zero.
    $records = $service->createMultipleWastageRecords(noApprovalCart($f, 2), $f['user']->id);
    $service->postWithoutApproval($records, $f['store']->id, $f['user']->id, true);

    expect(noApprovalSoh($f))->toBe(-1.0)
        ->and(Wastage::sole()->posted_without_approval)->toBeTrue();
});

it('refuses the save of an item the store is short of while negative stock is off', function () {
    $f = noApprovalFixture(1);
    $service = app(WastageService::class);
    $settings = app(WastageApprovalSettingsService::class);
    $settings->setRequiredLevels(0);
    $settings->setAllowNegativeStock(false);

    $check = $service->saveStockCheck($service->draftLines(noApprovalCart($f, 2)), $f['store']->id);

    expect($check['negative'])->toBe([])
        ->and($check['blocked'])->toHaveCount(1)
        // Even a "confirmed" save cannot get past it.
        ->and($service->saveStockProblem($check, true))->toStartWith('This wastage record cannot be saved. Insufficient stock for item Whole Milk.');
});

it('answers the Create page what a save would do to stock, for the stores of the user only', function () {
    $f = noApprovalFixture(1);
    app(WastageApprovalSettingsService::class)->setRequiredLevels(0);
    $cart = noApprovalCart($f, 2);

    test()->actingAs($f['user']);
    $answer = app(WastageController::class)->stockCheck(Request::create('/wastage/stock-check', 'POST', $cart))->getData(true);

    expect($answer['posts_on_save'])->toBeTrue()
        ->and($answer['blocked'])->toBe([])
        ->and($answer['negative'][0]['item_code'])->toBe('NOA-1');

    test()->actingAs(User::factory()->create());
    expect(fn () => app(WastageController::class)->stockCheck(Request::create('/wastage/stock-check', 'POST', $cart)))
        ->toThrow(HttpException::class, 'You are not assigned to this store.');
});

it('finishes at Level 1 a record that was saved before approval was switched off', function () {
    $f = noApprovalFixture(5);
    $settings = app(WastageApprovalSettingsService::class);

    // Saved while two levels were required, then approval is switched off.
    $record = app(WastageService::class)->createMultipleWastageRecords(noApprovalCart($f, 2), $f['user']->id)->first();
    $settings->setRequiredLevels(0);

    expect($record->fresh()->wastage_status)->toBe(WastageStatus::PENDING)
        ->and(noApprovalSoh($f))->toBe(5.0);

    $approver = User::factory()->create();
    UserAssignedStoreBranch::create(['user_id' => $approver->id, 'store_branch_id' => $f['store']->id]);
    test()->actingAs($approver);

    app(WastageApprovalLevel1Controller::class)->approve(Request::create('/wastage-approval-level1/approve', 'POST', ['order_id' => $record->id]));

    $line = $record->fresh();
    expect($line->wastage_status)->toBe(WastageStatus::APPROVED_LVL2)
        ->and((int) $line->approved_level1_by)->toBe($approver->id)
        ->and((int) $line->approved_level2_by)->toBe($approver->id)
        ->and($line->posted_without_approval)->toBeFalse()
        ->and(noApprovalSoh($f))->toBe(3.0);
});

it('still sends a record to Level 2 while two levels are required', function () {
    $f = noApprovalFixture(5);
    $record = app(WastageService::class)->createMultipleWastageRecords(noApprovalCart($f, 2), $f['user']->id)->first();

    test()->actingAs($f['user']);
    app(WastageApprovalLevel1Controller::class)->approve(Request::create('/wastage-approval-level1/approve', 'POST', ['order_id' => $record->id]));

    expect($record->fresh()->wastage_status)->toBe(WastageStatus::APPROVED_LVL1)
        ->and(noApprovalSoh($f))->toBe(5.0);
});

/** A user who may create wastage for a store holding `$soh` of an item, with approval off and no entity. */
function noApprovalHttpFixture(float $soh): array
{
    Permission::firstOrCreate(['name' => 'create wastage record']);

    $user = User::factory()->create();
    $user->givePermissionTo('create wastage record');
    $store = StoreBranch::create(['branch_code' => 'THTP', 'brand_code' => 'THTP', 'name' => 'Http Store', 'store_status' => 'Active', 'is_active' => 1]);
    $user->store_branches()->attach($store->id);
    $sap = SAPMasterfile::create([
        'ItemCode' => 'NOA-2', 'ItemDescription' => 'Oat Milk', 'AltUOM' => 'PCK', 'BaseUOM' => 'PCK', 'AltQty' => 1, 'BaseQty' => 1, 'is_active' => true,
    ]);
    ProductInventoryStock::create(['product_inventory_id' => $sap->id, 'store_branch_id' => $store->id, 'quantity' => $soh, 'recently_added' => 0, 'used' => 0]);

    app(WastageApprovalSettingsService::class)->setRequiredLevels(0);

    test()->mock(\App\Services\GoogleDriveService::class, fn ($mock) => $mock->shouldReceive('uploadImage')->andReturn('https://drive.test/evidence.jpg'));

    return [$user, [
        'store_branch_id' => $store->id,
        'wastage_date' => now('Asia/Manila')->toDateString(),
        'cartItems' => [[
            'sap_masterfile_id' => $sap->id, 'quantity' => 2, 'cost' => 10, 'reason' => 'Spoilage',
            'images' => [UploadedFile::fake()->create('evidence.jpg', 20, 'image/jpeg')],
        ]],
    ]];
}

it('saves and posts a wastage record in one request while approval is off', function () {
    [$user, $form] = noApprovalHttpFixture(5);

    $this->actingAs($user)
        ->post(route('wastage.store'), $form)
        ->assertSessionHasNoErrors()
        ->assertRedirect()
        ->assertSessionHas('success', 'Wastage record saved and posted. Inventory stock updated.');
});

it('sends an unconfirmed save that takes stock below zero back to the store, storing nothing', function () {
    [$user, $form] = noApprovalHttpFixture(1);

    $this->actingAs($user)
        ->post(route('wastage.store'), $form)
        ->assertSessionHasErrors(['cartItems' => 'Some items will go to negative stock. Review them and save again to confirm.']);
});
