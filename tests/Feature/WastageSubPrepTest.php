<?php

use App\Enums\WastageStatus;
use App\Http\Controllers\WastageController;
use App\Http\Requests\WastageRequest;
use App\Http\Services\InventoryMovementService;
use App\Http\Services\WastageService;
use App\Models\Entity;
use App\Models\POSMasterfile;
use App\Models\POSMasterfileBOM;
use App\Models\ProductInventoryStock;
use App\Models\SAPMasterfile;
use App\Models\StoreBranch;
use App\Models\User;
use App\Models\Wastage;
use App\Support\EntityContext;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * A Sub-Prep (a POS item of the Sub-Prep category) is wasted as itself, valued at its Cost
 * on the Supplier Items list for its unit - never at its SRP, which is a selling price.
 * It holds no stock: approval deducts, and the Inventory Movement Report charges, the raw
 * materials on its BOM - the BOM Qty of each for every unit wasted, as a sale would.
 *
 * A finished good (any other POS item with a BOM) is wasted as itself the same way, valued
 * at the total cost of its BOM and filed by the Order when it has no UOM.
 *
 * Controllers and services are called directly: every test HTTP request disconnects the
 * database on terminate(), which rolls back RefreshDatabase's transaction.
 */
function subPrepFixture(array $stock = ['RM-COCOA' => 2, 'RM-SUGAR' => 1]): array
{
    // Fresh migrations keep a UNIQUE index on ItemCode the live schema does not have.
    if (DB::selectOne("SELECT 1 AS present FROM sys.indexes WHERE object_id = OBJECT_ID('sap_masterfiles') AND name = 'sap_masterfiles_itemcode_unique'")) {
        DB::statement('DROP INDEX sap_masterfiles_itemcode_unique ON sap_masterfiles');
    }

    $entity = Entity::create(['name' => 'Test Entity', 'code' => 'TE'.uniqid(), 'is_active' => true]);
    app(EntityContext::class)->set($entity->id);

    $user = User::factory()->create();
    $store = StoreBranch::create([
        'branch_code' => 'TSP', 'brand_code' => 'TSP', 'name' => 'Sub-Prep Store', 'store_status' => 'Active', 'is_active' => 1,
    ]);

    // Cocoa is kept by the Bag (1000 Gm), sugar by the Kg (1000 Gm); recipes use grams.
    $sap = [];
    foreach ([
        ['RM-COCOA', 'Powder - Cocoa', 'Gm', 'Bag', 1000, 1],
        ['RM-COCOA', 'Powder - Cocoa', 'Bag', 'Bag', 1, 1],
        ['RM-SUGAR', 'Sugar - Brown', 'Gm', 'Kg', 1000, 1],
        ['RM-SUGAR', 'Sugar - Brown', 'Kg', 'Kg', 1, 1],
    ] as [$code, $description, $alt, $base, $altQty, $baseQty]) {
        $sap[$code.'|'.$alt] = SAPMasterfile::create([
            'ItemCode' => $code, 'ItemDescription' => $description,
            'AltUOM' => $alt, 'BaseUOM' => $base, 'AltQty' => $altQty, 'BaseQty' => $baseQty, 'is_active' => true,
        ])->id;
    }

    $subPrep = POSMasterfile::create([
        'POSCode' => 'SP-0001', 'POSDescription' => 'Chocolate Mix', 'Category' => 'Sub-Prep', 'UOM' => 'ml', 'SRP' => 12.5, 'is_active' => true,
    ]);
    $drink = POSMasterfile::create([
        'POSCode' => 'FG-0001', 'POSDescription' => 'Mocha Latte', 'Category' => 'Signature Beverages', 'UOM' => 'Cup', 'SRP' => 180, 'is_active' => true,
    ]);

    // 1 ml of Chocolate Mix uses 2 Gm of cocoa and 3 Gm of sugar.
    foreach ([
        ['SP-0001', 'Chocolate Mix', 'RM-COCOA', 'Powder - Cocoa', 2, 0.5],
        ['SP-0001', 'Chocolate Mix', 'RM-SUGAR', 'Sugar - Brown', 3, 0.1],
        ['FG-0001', 'Mocha Latte', 'RM-COCOA', 'Powder - Cocoa', 10, 0.5],
    ] as [$posCode, $posDescription, $itemCode, $itemDescription, $bomQty, $unitCost]) {
        POSMasterfileBOM::create([
            'POSCode' => $posCode, 'POSDescription' => $posDescription, 'Assembly' => 'RM', 'ItemCode' => $itemCode,
            'ItemDescription' => $itemDescription, 'BOMQty' => $bomQty, 'BOMUOM' => 'Gm', 'UnitCost' => $unitCost,
        ]);
    }

    // Supplier Items prices the Sub-Prep per Batch and per Ml; its POS UOM is ml.
    foreach ([['Batch', 106.74], ['Ml', 0.53]] as [$unit, $cost]) {
        DB::table('supplier_items')->insert([
            'entity_id' => $entity->id, 'ItemCode' => 'SP-0001', 'SupplierCode' => 'TGI', 'category' => 'Sub-Prep',
            'uom' => $unit, 'cost' => $cost, 'is_active' => true,
        ]);
    }

    // On hand, in the unit each item is kept in: the search reads the stock history, the approval the balance.
    foreach (['RM-COCOA' => 'Bag', 'RM-SUGAR' => 'Kg'] as $code => $unit) {
        if (($stock[$code] ?? 0) == 0) {
            continue;
        }

        DB::table('product_inventory_stock_managers')->insert([
            'product_inventory_id' => $sap[$code.'|'.$unit], 'store_branch_id' => $store->id, 'quantity' => $stock[$code], 'action' => 'add',
            'unit_cost' => 0, 'total_cost' => 0, 'transaction_date' => '2026-10-01', 'is_stock_adjustment_approved' => false,
        ]);
        ProductInventoryStock::create([
            'product_inventory_id' => $sap[$code.'|'.$unit], 'store_branch_id' => $store->id,
            'quantity' => $stock[$code], 'recently_added' => 0, 'used' => 0,
        ]);
    }

    return compact('entity', 'user', 'store', 'sap', 'subPrep', 'drink');
}

function subPrepSearch(array $f, string $search): array
{
    return app(WastageController::class)
        ->getAvailableItems(Request::create('/wastage/items/search', 'GET', ['store_id' => $f['store']->id, 'search' => $search]))
        ->getData(true)['items'];
}

function subPrepWastage(array $f, float $qty, WastageStatus $status, string $reason = 'Spoilage', ?POSMasterfile $posItem = null): \Illuminate\Support\Collection
{
    Wastage::create([
        'store_branch_id' => $f['store']->id, 'wastage_no' => 'WS-SP-1', 'pos_masterfile_id' => ($posItem ?? $f['subPrep'])->id,
        'wastage_qty' => $qty, 'approverlvl1_qty' => $qty, 'approverlvl2_qty' => $status === WastageStatus::APPROVED_LVL2 ? $qty : null,
        'cost' => 12.5, 'reason' => $reason, 'wastage_status' => $status->value, 'created_by' => $f['user']->id,
    ]);

    return Wastage::where('wastage_no', 'WS-SP-1')->with(['sapMasterfile', 'posMasterfile'])->get();
}

function subPrepBalance(array $f, string $key): float
{
    return (float) ProductInventoryStock::where('product_inventory_id', $f['sap'][$key])->where('store_branch_id', $f['store']->id)->value('quantity');
}

it('offers a Sub-Prep as the only row of its group, at its Supplier Items cost, without listing its raw materials', function () {
    $f = subPrepFixture();

    $rows = subPrepSearch($f, 'Chocolate Mix');

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray([
            'sub_prep' => true, 'pos_masterfile_id' => $f['subPrep']->id, 'id' => null,
            // 0.53 is the Supplier Items cost per Ml; the SRP of 12.50 is not a cost.
            'item_code' => 'SP-0001', 'description' => 'Chocolate Mix', 'alt_uom' => 'ml', 'cost_per_quantity' => 0.53,
            // 2,000 Gm of cocoa covers 1,000 ml and 1,000 Gm of sugar 333.33 ml: the least of the two.
            'stock' => 333.3333, 'blocked_reason' => null,
        ])
        ->and($rows[0]['product'])->toBe(['code' => 'SP-0001', 'description' => 'Chocolate Mix', 'sub_prep' => true, 'uom' => 'ml', 'type' => 'Sub-Prep']);
});

it('offers a finished good as itself at the total cost of its BOM, in its UOM or by the Order', function () {
    $f = subPrepFixture();

    $rows = subPrepSearch($f, 'Mocha Latte');

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray([
            'sub_prep' => false, 'pos_item_type' => 'Finished Good', 'pos_masterfile_id' => $f['drink']->id, 'id' => null,
            'item_code' => 'FG-0001', 'description' => 'Mocha Latte', 'alt_uom' => 'Cup',
            // 2,000 Gm of cocoa covers 200 cups of 10 Gm.
            'stock' => 200, 'blocked_reason' => null,
        ])
        // 10 Gm of cocoa at 0.50; the SRP of 180 is not a cost.
        ->and((float) $rows[0]['cost_per_quantity'])->toBe(5.0);

    // With no UOM, as finished goods are on the live list, it is wasted by the Order and never blocked for it.
    $f['drink']->update(['UOM' => null]);

    expect(subPrepSearch($f, 'Mocha Latte')[0])->toMatchArray(['alt_uom' => 'Order', 'blocked_reason' => null]);
});

it('blocks a Sub-Prep while a raw material is out of stock, and one with no UOM', function () {
    $f = subPrepFixture(['RM-COCOA' => 2, 'RM-SUGAR' => 0]);

    expect(subPrepSearch($f, 'SP-0001')[0])->toMatchArray(['stock' => 0, 'blocked_reason' => 'Out of stock: Sugar - Brown']);

    $f['subPrep']->update(['UOM' => null]);

    expect(subPrepSearch($f, 'SP-0001')[0]['blocked_reason'])->toBe('No UOM in the POS Masterlist');
});

it('lets an out-of-stock Sub-Prep be added while Wastage Settings allows out-of-stock items, noting what is out', function () {
    $f = subPrepFixture(['RM-COCOA' => 2, 'RM-SUGAR' => 0]);
    app(\App\Http\Services\WastageApprovalSettingsService::class)->setAllowOutOfStockItems(true);

    expect(subPrepSearch($f, 'SP-0001')[0])->toMatchArray([
        'stock' => 0, 'blocked_reason' => null, 'stock_note' => 'Out of stock: Sugar - Brown',
    ]);

    // What is not about stock still blocks it.
    $f['subPrep']->update(['UOM' => null]);

    expect(subPrepSearch($f, 'SP-0001')[0]['blocked_reason'])->toBe('No UOM in the POS Masterlist');
});

it('accepts a Sub-Prep or a finished good with a BOM as a POS line, and never a line that is both', function () {
    $f = subPrepFixture();
    $errors = function (array $line) use ($f) {
        $request = WastageRequest::create('/wastage', 'POST', [
            'store_branch_id' => $f['store']->id, 'wastage_date' => now('Asia/Manila')->toDateString(), 'remarks' => 'Test',
            'cartItems' => [array_merge(['quantity' => 5, 'cost' => 1, 'reason' => 'Spoilage', 'images' => [UploadedFile::fake()->image('proof.jpg')]], $line)],
        ]);

        return Validator::make($request->all(), $request->rules())->errors()->keys();
    };

    expect($errors(['pos_masterfile_id' => $f['subPrep']->id]))->toBe([])
        ->and($errors(['sap_masterfile_id' => $f['sap']['RM-COCOA|Gm']]))->toBe([])
        ->and($errors(['pos_masterfile_id' => $f['drink']->id]))->toBe([])
        ->and($errors([]))->toContain('cartItems.0.sap_masterfile_id')
        ->and($errors(['pos_masterfile_id' => $f['subPrep']->id, 'sap_masterfile_id' => $f['sap']['RM-COCOA|Gm']]))->toContain('cartItems.0.sap_masterfile_id');

    // A product with no BOM has nothing to deduct, and an inactive one is no longer sold.
    $plain = POSMasterfile::create(['POSCode' => 'FG-0002', 'POSDescription' => 'Bottled Water', 'Category' => 'Retail', 'SRP' => 40, 'is_active' => true]);
    $f['drink']->update(['is_active' => false]);

    expect($errors(['pos_masterfile_id' => $plain->id]))->toBe(['cartItems.0.pos_masterfile_id'])
        ->and($errors(['pos_masterfile_id' => $f['drink']->id]))->toBe(['cartItems.0.pos_masterfile_id']);
});

it('files a Sub-Prep line at its Supplier Items cost, whatever cost the form sent', function () {
    $f = subPrepFixture();

    $created = app(WastageService::class)->createMultipleWastageRecords([
        'store_branch_id' => $f['store']->id, 'wastage_date' => '2026-10-05', 'remarks' => 'Spilled',
        'cartItems' => [['pos_masterfile_id' => $f['subPrep']->id, 'quantity' => 5, 'cost' => 999, 'reason' => 'Spoilage']],
    ], $f['user']->id);

    $line = Wastage::with(['sapMasterfile', 'posMasterfile'])->findOrFail($created->first()->id);

    expect($line->sap_masterfile_id)->toBeNull()
        ->and((int) $line->pos_masterfile_id)->toBe($f['subPrep']->id)
        ->and((float) $line->cost)->toBe(0.53)
        ->and($line->lineItem())->toBe([
            'id' => null, 'ItemCode' => 'SP-0001', 'ItemDescription' => 'Chocolate Mix', 'BaseUOM' => 'ml', 'AltUOM' => 'ml', 'sub_prep' => true,
            'pos_item_type' => 'Sub-Prep',
        ]);
});

it('files a finished good line at the total cost of its BOM, whatever cost the form sent, by the Order when it has no UOM', function () {
    $f = subPrepFixture();
    $f['drink']->update(['UOM' => null]);

    $created = app(WastageService::class)->createMultipleWastageRecords([
        'store_branch_id' => $f['store']->id, 'wastage_date' => '2026-10-05', 'remarks' => 'Wrong order',
        'cartItems' => [['pos_masterfile_id' => $f['drink']->id, 'quantity' => 2, 'cost' => 999, 'reason' => 'Spoilage']],
    ], $f['user']->id);

    $line = Wastage::with(['sapMasterfile', 'posMasterfile'])->findOrFail($created->first()->id);

    expect($line->sap_masterfile_id)->toBeNull()
        ->and((int) $line->pos_masterfile_id)->toBe($f['drink']->id)
        // 10 Gm of cocoa at 0.50 per order, never the SRP of 180.
        ->and((float) $line->cost)->toBe(5.0)
        ->and($line->lineItem())->toBe([
            'id' => null, 'ItemCode' => 'FG-0001', 'ItemDescription' => 'Mocha Latte', 'BaseUOM' => 'Order', 'AltUOM' => 'Order', 'sub_prep' => false,
            'pos_item_type' => 'Finished Good',
        ]);
});

it('deducts the raw materials of an approved finished good through its BOM, a prep mix on it broken down into its own', function () {
    $f = subPrepFixture();
    // One Mocha Latte also takes 20 ml of Chocolate Mix: 40 Gm of cocoa and 60 Gm of sugar.
    POSMasterfileBOM::create([
        'POSCode' => 'FG-0001', 'POSDescription' => 'Mocha Latte', 'Assembly' => 'SP', 'ItemCode' => 'SP-0001',
        'ItemDescription' => 'Chocolate Mix', 'BOMQty' => 20, 'BOMUOM' => 'ml', 'UnitCost' => 0.53,
    ]);

    // 10 x 0.50 of its own cocoa, and the mix at the cost of what it is made of: 40 x 0.50 + 60 x 0.10.
    expect((float) subPrepSearch($f, 'Mocha Latte')[0]['cost_per_quantity'])->toBe(31.0);

    $wastages = subPrepWastage($f, 2, WastageStatus::APPROVED_LVL1, 'Spoilage', $f['drink']);
    app(WastageService::class)->finalizeWastageApproval($wastages, $f['store']->id, $f['user']->id, 'level2');

    // 2 orders used (10 + 40) x 2 = 100 Gm of cocoa (0.1 Bag) and 60 x 2 = 120 Gm of sugar (0.12 Kg).
    expect(round(subPrepBalance($f, 'RM-COCOA|Bag'), 4))->toBe(1.9)
        ->and(round(subPrepBalance($f, 'RM-SUGAR|Kg'), 4))->toBe(0.88);

    // Only the raw materials moved: the mix holds no stock.
    $movements = DB::table('product_inventory_stock_managers')->where('action', 'out')->where('remarks', 'like', '%WS-SP-1')
        ->get()->keyBy('product_inventory_id');
    expect($movements->keys()->map(fn ($id) => (int) $id)->sort()->values()->all())
        ->toBe(collect([$f['sap']['RM-COCOA|Bag'], $f['sap']['RM-SUGAR|Kg']])->sort()->values()->all())
        ->and(round((float) $movements[$f['sap']['RM-COCOA|Bag']]->quantity, 4))->toBe(0.1)
        // 2 x (10 + 40) Gm x 0.50.
        ->and(round((float) $movements[$f['sap']['RM-COCOA|Bag']]->total_cost, 2))->toBe(50.0);

    // Frozen at approval, the part that came through the mix marked with it.
    $lines = DB::table('bom_consumptions')->where('wastage_id', $wastages->first()->id)->orderBy('id')->get()
        ->map(fn ($line) => [$line->item_code, $line->sub_prep_code, (float) $line->qty])->all();
    expect($lines)->toBe([['RM-COCOA', null, 20.0], ['RM-COCOA', 'SP-0001', 80.0], ['RM-SUGAR', 'SP-0001', 120.0]]);

    $today = now('Asia/Manila')->toDateString();
    $filters = ['date_from' => $today, 'date_to' => $today];
    $cocoa = SAPMasterfile::where('ItemCode', 'RM-COCOA')->get();
    $row = collect(app(InventoryMovementService::class)->movementData($cocoa, $filters + ['branch_id' => $f['store']->id]))->first();
    $popup = app(\App\Http\Services\InventoryMovementDetailService::class)->details($cocoa, $f['store']->id, $filters, 'wastage', 1, null);

    // The report charges the cocoa and says which finished good it was; the popup adds up to it.
    expect($row['wastage_qty'])->toBe(0.1)
        ->and($row['wastage_sub_preps'])->toBe([
            ['code' => 'FG-0001', 'description' => 'Mocha Latte', 'uom' => 'Cup', 'wasted_qty' => 2.0, 'quantity' => 0.1, 'type' => 'Finished Good'],
        ])
        ->and($popup['total'])->toBe(0.1)
        ->and(collect($popup['rows'])->pluck('details')->unique()->values()->all())->toBe(['Finished Good FG-0001 Mocha Latte · Spoilage']);
});

it('values a Sub-Prep that Supplier Items does not price in its unit at 0, never at its SRP', function () {
    $f = subPrepFixture();
    $f['subPrep']->update(['UOM' => 'Cup']);

    expect(subPrepSearch($f, 'SP-0001')[0]['cost_per_quantity'])->toBe(0);

    // An inactive price does not count either.
    $f['subPrep']->update(['UOM' => 'ml']);
    DB::table('supplier_items')->where('ItemCode', 'SP-0001')->update(['is_active' => false]);

    expect(subPrepSearch($f, 'SP-0001')[0]['cost_per_quantity'])->toBe(0);
});

it('deducts the raw materials of an approved Sub-Prep through its BOM', function () {
    $f = subPrepFixture();
    $wastages = subPrepWastage($f, 5, WastageStatus::APPROVED_LVL1);

    app(WastageService::class)->finalizeWastageApproval($wastages, $f['store']->id, $f['user']->id, 'level2');

    // 5 ml used 10 Gm of cocoa (0.01 Bag) and 15 Gm of sugar (0.015 Kg).
    expect(round(subPrepBalance($f, 'RM-COCOA|Bag'), 4))->toBe(1.99)
        ->and(round(subPrepBalance($f, 'RM-SUGAR|Kg'), 4))->toBe(0.985)
        ->and($wastages->first()->fresh()->wastage_status)->toBe(WastageStatus::APPROVED_LVL2);

    $movements = DB::table('product_inventory_stock_managers')->where('action', 'out')->where('remarks', 'like', '%WS-SP-1')
        ->get()->keyBy('product_inventory_id');

    expect($movements)->toHaveCount(2)
        ->and(round((float) $movements[$f['sap']['RM-COCOA|Bag']]->quantity, 4))->toBe(0.01)
        // At the BOM's cost of the raw material: 10 Gm x 0.50 and 15 Gm x 0.10.
        ->and(round((float) $movements[$f['sap']['RM-COCOA|Bag']]->total_cost, 2))->toBe(5.0)
        ->and(round((float) $movements[$f['sap']['RM-SUGAR|Kg']]->quantity, 4))->toBe(0.015)
        ->and(round((float) $movements[$f['sap']['RM-SUGAR|Kg']]->total_cost, 2))->toBe(1.5);
});

it('adds back what a Sub-Prep BOM line with a negative BOM Qty gives, in approval, search and report alike', function () {
    $f = subPrepFixture();
    // 1 ml of Chocolate Mix also gives back 4 Gm of sugar, so it nets 1 Gm of sugar back per ml.
    POSMasterfileBOM::create([
        'POSCode' => 'SP-0001', 'POSDescription' => 'Chocolate Mix', 'Assembly' => 'RM', 'ItemCode' => 'RM-SUGAR',
        'ItemDescription' => 'Sugar - Brown', 'BOMQty' => -4, 'BOMUOM' => 'Gm', 'UnitCost' => 0.1,
    ]);

    // Sugar no longer limits how much can be wasted: 2,000 Gm of cocoa covers 1,000 ml.
    expect((float) subPrepSearch($f, 'Chocolate Mix')[0]['stock'])->toBe(1000.0);

    $wastages = subPrepWastage($f, 5, WastageStatus::APPROVED_LVL1);
    expect(app(WastageService::class)->getApprovalStockCheck($wastages, $f['store']->id, 'level2'))->toBe(['errors' => [], 'negative' => []]);

    app(WastageService::class)->finalizeWastageApproval($wastages, $f['store']->id, $f['user']->id, 'level2');

    // 5 ml used 10 Gm of cocoa (0.01 Bag) and gave back 5 Gm of sugar (0.005 Kg).
    expect(round(subPrepBalance($f, 'RM-COCOA|Bag'), 4))->toBe(1.99)
        ->and(round(subPrepBalance($f, 'RM-SUGAR|Kg'), 4))->toBe(1.005);

    $sugar = DB::table('product_inventory_stock_managers')->where('product_inventory_id', $f['sap']['RM-SUGAR|Kg'])
        ->where('remarks', 'like', '%WS-SP-1')->first();
    expect($sugar->action)->toBe('add')
        ->and(round((float) $sugar->quantity, 4))->toBe(0.005)
        // 5 ml x (3 Gm x 0.10 - 4 Gm x 0.10).
        ->and(round((float) $sugar->total_cost, 2))->toBe(0.5);

    // The Inventory Movement Report charges the same: a negative wastage of sugar.
    $today = now('Asia/Manila')->toDateString();
    $rows = collect(app(InventoryMovementService::class)->movementData(
        SAPMasterfile::whereIn('ItemCode', ['RM-COCOA', 'RM-SUGAR'])->get(),
        ['branch_id' => $f['store']->id, 'date_from' => $today, 'date_to' => $today]
    ))->keyBy('sap_code');
    expect($rows['RM-SUGAR']['wastage_qty'])->toBe(-0.005);
});

it('keeps an approved Sub-Prep wastage at the recipe of its approval when the BOM changes afterwards', function () {
    $f = subPrepFixture();
    $wastages = subPrepWastage($f, 5, WastageStatus::APPROVED_LVL1);
    app(WastageService::class)->finalizeWastageApproval($wastages, $f['store']->id, $f['user']->id, 'level2');

    // Frozen at approval: 5 ml used 10 Gm of cocoa and 15 Gm of sugar, each beside its stock movement.
    $lines = DB::table('bom_consumptions')->where('wastage_id', $wastages->first()->id)->get()->keyBy('item_code');
    expect($lines)->toHaveCount(2)
        ->and((float) $lines['RM-COCOA']->qty)->toBe(10.0)
        ->and((float) $lines['RM-SUGAR']->qty)->toBe(15.0)
        ->and($lines['RM-COCOA']->movement_id)->not->toBeNull()
        ->and($wastages->first()->fresh()->bom_frozen_at)->not->toBeNull();

    // The Chocolate Mix recipe doubles its cocoa afterwards.
    POSMasterfileBOM::where('POSCode', 'SP-0001')->where('ItemCode', 'RM-COCOA')->update(['BOMQty' => 4]);

    $today = now('Asia/Manila')->toDateString();
    $filters = ['date_from' => $today, 'date_to' => $today];
    $cocoa = SAPMasterfile::where('ItemCode', 'RM-COCOA')->get();
    $row = collect(app(InventoryMovementService::class)->movementData($cocoa, $filters + ['branch_id' => $f['store']->id]))->first();
    $popup = app(\App\Http\Services\InventoryMovementDetailService::class)->details($cocoa, $f['store']->id, $filters, 'wastage', 1, null);

    // Still 10 Gm = 0.01 Bag, in the figure, its Sub-Prep breakdown and its popup alike.
    expect($row['wastage_qty'])->toBe(0.01)
        ->and($row['wastage_sub_preps'])->toBe([
            ['code' => 'SP-0001', 'description' => 'Chocolate Mix', 'uom' => 'ml', 'wasted_qty' => 5.0, 'quantity' => 0.01, 'type' => 'Sub-Prep'],
        ])
        ->and($popup['total'])->toBe(0.01);
});

it('lists the raw material a Sub-Prep approval would take below zero', function () {
    $f = subPrepFixture();
    // 1,000 ml needs 2 Bag of cocoa, which is on hand, and 3 Kg of sugar, of which there is 1.
    $wastages = subPrepWastage($f, 1000, WastageStatus::APPROVED_LVL1);

    $check = app(WastageService::class)->getApprovalStockCheck($wastages, $f['store']->id, 'level2');

    expect($check['errors'])->toBe([])
        ->and($check['negative'])->toHaveCount(1)
        ->and($check['negative'][0])->toMatchArray(['item_code' => 'RM-SUGAR', 'uom' => 'Kg', 'available' => 1.0, 'required' => 3.0, 'resulting' => -2.0]);
});

it('deducts nothing for a Sub-Prep filed as Scrap, as for any other item', function () {
    $f = subPrepFixture();
    $wastages = subPrepWastage($f, 5, WastageStatus::APPROVED_LVL1, 'Scrap');

    app(WastageService::class)->finalizeWastageApproval($wastages, $f['store']->id, $f['user']->id, 'level2');

    expect(subPrepBalance($f, 'RM-COCOA|Bag'))->toBe(2.0)
        ->and(subPrepBalance($f, 'RM-SUGAR|Kg'))->toBe(1.0);
});

it('charges an approved Sub-Prep wastage to its raw materials in the Inventory Movement Report', function () {
    $f = subPrepFixture();
    subPrepWastage($f, 5, WastageStatus::APPROVED_LVL2);
    // A pending one is not counted.
    Wastage::create([
        'store_branch_id' => $f['store']->id, 'wastage_no' => 'WS-SP-2', 'pos_masterfile_id' => $f['subPrep']->id,
        'wastage_qty' => 100, 'cost' => 12.5, 'reason' => 'Spoilage', 'wastage_status' => WastageStatus::PENDING->value, 'created_by' => $f['user']->id,
    ]);
    // Cocoa wasted directly, by the gram, on top of what the Sub-Prep used.
    Wastage::create([
        'store_branch_id' => $f['store']->id, 'wastage_no' => 'WS-SP-3', 'sap_masterfile_id' => $f['sap']['RM-COCOA|Gm'],
        'wastage_qty' => 40, 'approverlvl2_qty' => 40, 'cost' => 1, 'reason' => 'Spoilage',
        'wastage_status' => WastageStatus::APPROVED_LVL2->value, 'created_by' => $f['user']->id,
    ]);

    $today = now('Asia/Manila')->toDateString();
    $rows = collect(app(InventoryMovementService::class)->movementData(
        SAPMasterfile::whereIn('ItemCode', ['RM-COCOA', 'RM-SUGAR'])->get(),
        ['branch_id' => $f['store']->id, 'date_from' => $today, 'date_to' => $today]
    ))->keyBy('sap_code');

    // In each item's base unit: (10 + 40) Gm of cocoa = 0.05 Bag, 15 Gm of sugar = 0.015 Kg.
    expect($rows['RM-COCOA'])->toMatchArray(['uom' => 'Bag', 'wastage_qty' => 0.05, 'theoretical_qty' => -0.05, 'unconverted_units' => []])
        ->and($rows['RM-SUGAR'])->toMatchArray(['uom' => 'Kg', 'wastage_qty' => 0.015, 'theoretical_qty' => -0.015, 'unconverted_units' => []])
        // The report says how much of each figure is the Sub-Prep: 0.01 of cocoa's 0.05 Bag, all of the sugar.
        ->and($rows['RM-COCOA']['wastage_sub_preps'])->toBe([
            ['code' => 'SP-0001', 'description' => 'Chocolate Mix', 'uom' => 'ml', 'wasted_qty' => 5.0, 'quantity' => 0.01, 'type' => 'Sub-Prep'],
        ])
        ->and($rows['RM-SUGAR']['wastage_sub_preps'])->toBe([
            ['code' => 'SP-0001', 'description' => 'Chocolate Mix', 'uom' => 'ml', 'wasted_qty' => 5.0, 'quantity' => 0.015, 'type' => 'Sub-Prep'],
        ]);
});

it('notes the Sub-Prep on the wastage cell of the Excel export', function () {
    $f = subPrepFixture();
    subPrepWastage($f, 5, WastageStatus::APPROVED_LVL2);

    $today = now('Asia/Manila')->toDateString();
    $filters = ['branch_id' => $f['store']->id, 'date_from' => $today, 'date_to' => $today];
    $rows = collect(app(InventoryMovementService::class)->movementData(SAPMasterfile::whereIn('ItemCode', ['RM-COCOA'])->get(), $filters))->values()->all();

    $path = tempnam(sys_get_temp_dir(), 'imr');
    file_put_contents($path, \Maatwebsite\Excel\Facades\Excel::raw(
        new \App\Exports\InventoryMovementReportExport($rows, $filters, $f['store'], null, 'QA Tester', '2026-10-05 10:00:00'),
        \Maatwebsite\Excel\Excel::XLSX
    ));
    $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xlsx')->load($path)->getActiveSheet();
    @unlink($path);

    // Row 6 is the first item; column K is Wastage Qty (Item Type sits in D), still a number.
    expect($sheet->getCell('B6')->getValue())->toBe('RM-COCOA')
        ->and((float) $sheet->getCell('K6')->getValue())->toBe(0.01)
        ->and($sheet->getComment('K6')->getText()->getPlainText())->toBe('Sub-Prep SP-0001 Chocolate Mix: 5.0000 ml wasted = 0.0100 Bag of this item');

    // The PDF prints the total alone, as the page does: what was wasted is in the figure's popup.
    $pdf = view('pdf.inventory-movement-report', [
        // The report's controller adds the Item Type to each row.
        'movementData' => array_map(fn ($row) => $row + ['item_type' => ''], $rows),
        'filters' => $filters + ['inventory_class' => 'INVENTORIABLE'], 'branch' => $f['store'],
        'supplier' => null, 'date_generated' => '2026-10-05 10:00:00', 'generated_by' => 'QA Tester',
    ])->render();
    expect($pdf)->toContain('RM-COCOA')->toContain('0.0100')->not->toContain('SP-0001');
});

it('marks no Sub-Prep on wastage filed for the item itself', function () {
    $f = subPrepFixture();
    Wastage::create([
        'store_branch_id' => $f['store']->id, 'wastage_no' => 'WS-SP-4', 'sap_masterfile_id' => $f['sap']['RM-COCOA|Gm'],
        'wastage_qty' => 40, 'approverlvl2_qty' => 40, 'cost' => 1, 'reason' => 'Spoilage',
        'wastage_status' => WastageStatus::APPROVED_LVL2->value, 'created_by' => $f['user']->id,
    ]);

    $today = now('Asia/Manila')->toDateString();
    $row = collect(app(InventoryMovementService::class)->movementData(
        SAPMasterfile::whereIn('ItemCode', ['RM-COCOA'])->get(),
        ['branch_id' => $f['store']->id, 'date_from' => $today, 'date_to' => $today]
    ))->firstWhere('sap_code', 'RM-COCOA');

    expect($row['wastage_qty'])->toBe(0.04)
        ->and($row['wastage_sub_preps'])->toBe([]);
});

it('counts a wastage under its Wastage Date, not the day it was encoded', function () {
    $f = subPrepFixture();
    $happened = now('Asia/Manila')->startOfMonth()->subMonthNoOverflow()->addDays(9);
    $lastMonth = ['date_from' => $happened->copy()->startOfMonth()->toDateString(), 'date_to' => $happened->copy()->endOfMonth()->toDateString()];
    $thisMonth = ['date_from' => now('Asia/Manila')->startOfMonth()->toDateString(), 'date_to' => now('Asia/Manila')->endOfMonth()->toDateString()];

    // Encoded and approved today for a day of last month: 40 Gm of cocoa itself, 2 Mocha Lattes (20 Gm) whose
    // lines are frozen at approval, and 5 ml of a mix (10 Gm) approved before lines were frozen.
    $file = fn (string $no, array $item, float $qty, WastageStatus $status) => Wastage::create($item + [
        'store_branch_id' => $f['store']->id, 'wastage_no' => $no, 'wastage_date' => $happened->toDateString(), 'wastage_qty' => $qty,
        'approverlvl1_qty' => $qty, 'approverlvl2_qty' => $qty, 'cost' => 1, 'reason' => 'Spoilage', 'wastage_status' => $status->value, 'created_by' => $f['user']->id,
    ]);
    $file('WS-LATE-1', ['sap_masterfile_id' => $f['sap']['RM-COCOA|Gm']], 40, WastageStatus::APPROVED_LVL2);
    $file('WS-LATE-2', ['pos_masterfile_id' => $f['drink']->id], 2, WastageStatus::APPROVED_LVL1);
    app(WastageService::class)->finalizeWastageApproval(
        Wastage::where('wastage_no', 'WS-LATE-2')->with(['sapMasterfile', 'posMasterfile'])->get(), $f['store']->id, $f['user']->id, 'level2');
    $file('WS-LATE-3', ['pos_masterfile_id' => $f['subPrep']->id], 5, WastageStatus::APPROVED_LVL2);
    $file('WS-LATE-4', ['sap_masterfile_id' => $f['sap']['RM-COCOA|Gm']], 7, WastageStatus::PENDING);
    // Lines frozen before 2026-12-21 carry the encoding date; the report must not go by it.
    DB::table('bom_consumptions')->update(['business_date' => now('Asia/Manila')->toDateString()]);

    $cocoa = SAPMasterfile::where('ItemCode', 'RM-COCOA')->get();
    $figure = fn (array $period) => collect(app(InventoryMovementService::class)->movementData($cocoa, $period + ['branch_id' => $f['store']->id]))->first()['wastage_qty'] ?? 0.0;
    $popup = fn (array $period) => app(\App\Http\Services\InventoryMovementDetailService::class)->details($cocoa, $f['store']->id, $period, 'wastage', 1, null);
    $listed = function (array $period) use ($f) {
        $query = SAPMasterfile::query();
        (new ReflectionMethod(\App\Http\Controllers\InventoryMovementReportController::class, 'applyMovementFilter'))
            ->invoke(app(\App\Http\Controllers\InventoryMovementReportController::class), $query, $period + ['branch_id' => $f['store']->id]);

        return $query->distinct()->orderBy('ItemCode')->pluck('ItemCode')->all();
    };

    // 40 + 20 + 10 = 70 Gm = 0.07 Bag, all of it last month's.
    expect($figure($lastMonth))->toBe(0.07)
        ->and($figure($thisMonth))->toBe(0.0)
        ->and($popup($lastMonth)['total'])->toBe(0.07)
        ->and(collect($popup($lastMonth)['rows'])->pluck('date')->unique()->all())->toBe([$happened->format('M j, Y')])
        ->and($popup($thisMonth)['rows'])->toBe([])
        ->and($listed($lastMonth))->toBe(['RM-COCOA', 'RM-SUGAR'])
        ->and($listed($thisMonth))->toBe([]);

    // The record still waiting for approval holds last month's count, whose report it belongs to.
    $held = fn (array $period) => collect(app(\App\Http\Services\MonthEndCountReadinessService::class)
        ->blockers([$f['store']->id], $period['date_from'], $period['date_to'])[$f['store']->id] ?? [])->pluck('count', 'key')->get('wastage_level1');
    expect($held($lastMonth))->toBe(1)->and($held($thisMonth))->toBeNull();

    // With no Wastage Date (records from before it was asked for), the encoding day still counts.
    Wastage::query()->update(['wastage_date' => null]);
    expect($figure($thisMonth))->toBe(0.07)->and($figure($lastMonth))->toBe(0.0);
});
