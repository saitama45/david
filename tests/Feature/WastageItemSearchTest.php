<?php

use App\Http\Controllers\WastageController;
use App\Http\Services\WastageApprovalSettingsService;
use App\Models\Entity;
use App\Models\POSMasterfile;
use App\Models\POSMasterfileBOM;
use App\Models\SAPMasterfile;
use App\Models\StoreBranch;
use App\Support\EntityContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The wastage item search finds SAP items, and a POS product - a Sub-Prep or a finished
 * good - by its POS code or description. A product is listed as itself, never as its
 * ingredients, and only while it has a BOM.
 *
 * The controller is called directly: every test HTTP request disconnects the database
 * on terminate(), which rolls back RefreshDatabase's transaction.
 */
function wastageSearchFixture(): array
{
    // Fresh migrations keep a UNIQUE index on ItemCode the live schema does not have.
    if (DB::selectOne("SELECT 1 AS present FROM sys.indexes WHERE object_id = OBJECT_ID('sap_masterfiles') AND name = 'sap_masterfiles_itemcode_unique'")) {
        DB::statement('DROP INDEX sap_masterfiles_itemcode_unique ON sap_masterfiles');
    }

    $entity = Entity::create(['name' => 'Test Entity', 'code' => 'TE'.uniqid(), 'is_active' => true]);
    app(EntityContext::class)->set($entity->id);

    $store = StoreBranch::create([
        'branch_code' => 'TWS', 'brand_code' => 'TWS', 'name' => 'Wastage Store', 'store_status' => 'Active', 'is_active' => 1,
    ]);

    $sap = [];
    foreach ([
        ['RM-COCOA', 'Powder - Cocoa', 'Gm', 'Bag', 1000, 1],
        ['RM-COCOA', 'Powder - Cocoa', 'Bag', 'Bag', 1, 1],
        ['RM-SUGAR', 'Sugar - Brown', 'Kg', 'Kg', 1, 1],
        ['RM-SYRUP', 'Chocolate Syrup', 'Btl', 'Btl', 1, 1],
    ] as [$code, $description, $alt, $base, $altQty, $baseQty]) {
        $sap[$code.'|'.$alt] = SAPMasterfile::create([
            'ItemCode' => $code, 'ItemDescription' => $description,
            'AltUOM' => $alt, 'BaseUOM' => $base, 'AltQty' => $altQty, 'BaseQty' => $baseQty, 'is_active' => true,
        ])->id;
    }

    wastageSearchRecipe('SP-0001', 'Chocolate Mix', [['RM-COCOA', 100, 'Gm'], ['RM-COCOA', 50, 'Gm'], ['RM-SUGAR', 100, 'Gm']]);
    wastageSearchRecipe('SP-0002', 'Vanilla Mix', [['RM-SUGAR', 20, 'Gm']]);

    // 2 Bag of cocoa on hand.
    DB::table('product_inventory_stock_managers')->insert([
        'product_inventory_id' => $sap['RM-COCOA|Bag'], 'store_branch_id' => $store->id, 'quantity' => 2, 'action' => 'add',
        'unit_cost' => 0, 'total_cost' => 0, 'transaction_date' => '2026-10-01', 'is_stock_adjustment_approved' => false,
    ]);

    return ['entity' => $entity, 'store' => $store, 'sap' => $sap];
}

function wastageSearchRecipe(string $posCode, string $posDescription, array $lines): void
{
    foreach ($lines as $line) {
        [$itemCode, $bomQty, $bomUom] = $line;

        POSMasterfileBOM::create([
            'POSCode' => $posCode, 'POSDescription' => $posDescription, 'Assembly' => 'RM',
            'ItemCode' => $itemCode, 'ItemDescription' => $itemCode, 'BOMQty' => $bomQty, 'BOMUOM' => $bomUom,
            'UnitCost' => $line[3] ?? 0, 'TotalCost' => $line[4] ?? null,
        ]);
    }
}

/** A product the store sells: any POS item that is not a Sub-Prep. It has no UOM, as on the live list. */
function wastageSearchFinishedGood(string $posCode, string $posDescription, array $lines, bool $active = true): POSMasterfile
{
    $product = POSMasterfile::create([
        'POSCode' => $posCode, 'POSDescription' => $posDescription, 'Category' => 'Signature Beverages', 'SRP' => 180, 'is_active' => $active,
    ]);
    wastageSearchRecipe($posCode, $posDescription, $lines);

    return $product;
}

function wastageSearch(StoreBranch $store, string $search): array
{
    return app(WastageController::class)
        ->getAvailableItems(Request::create('/wastage/items/search', 'GET', ['store_id' => $store->id, 'search' => $search]))
        ->getData(true);
}


function wastageSearchSubPrep(string $posCode, string $posDescription, array $lines): void
{
    POSMasterfile::create([
        'POSCode' => $posCode, 'POSDescription' => $posDescription, 'Category' => 'Sub-Prep', 'UOM' => 'Gm', 'SRP' => 0, 'is_active' => true,
    ]);
    wastageSearchRecipe($posCode, $posDescription, $lines);
}

it('lists nothing for a recipe whose product is not in the POS Masterlist', function () {
    $f = wastageSearchFixture();

    // SP-0001 has BOM lines only.
    $result = wastageSearch($f['store'], 'SP-0001');

    expect($result['items'])->toBe([])
        ->and($result['more_products'])->toBeFalse();
});

it('finds a finished good by its POS code as itself, by the Order, at the total cost of its BOM, without listing its ingredients', function () {
    $f = wastageSearchFixture();
    // One order uses 150 Gm of cocoa at 0.50 and 0.02 Btl of syrup. The syrup's Unit Cost is per
    // ml, its recipe unit, so its line costs its Total Cost of 2, not 0.02 x 0.10.
    $drink = wastageSearchFinishedGood('FG-0500', 'Dark Mocha', [['RM-COCOA', 100, 'Gm', 0.5], ['RM-COCOA', 50, 'Gm', 0.5], ['RM-SYRUP', 0.02, 'Btl', 0.1, 2]]);
    DB::table('product_inventory_stock_managers')->insert([
        'product_inventory_id' => $f['sap']['RM-SYRUP|Btl'], 'store_branch_id' => $f['store']->id, 'quantity' => 1, 'action' => 'add',
        'unit_cost' => 0, 'total_cost' => 0, 'transaction_date' => '2026-10-01', 'is_stock_adjustment_approved' => false,
    ]);

    $result = wastageSearch($f['store'], 'FG-0500');

    expect($result['items'])->toHaveCount(1)
        ->and($result['items'][0])->toMatchArray([
            'id' => null, 'pos_masterfile_id' => $drink->id, 'sub_prep' => false, 'pos_item_type' => 'Finished Good',
            'item_code' => 'FG-0500', 'description' => 'Dark Mocha', 'uom' => 'Order', 'alt_uom' => 'Order',
            // 2,000 Gm of cocoa covers 13.33 orders and 1 Btl of syrup 50: the least of the two.
            'stock' => 13.3333, 'blocked_reason' => null,
        ])
        // 150 x 0.50 + the syrup line's Total Cost of 2.
        ->and((float) $result['items'][0]['cost_per_quantity'])->toBe(77.0)
        ->and($result['items'][0]['product'])->toBe(['code' => 'FG-0500', 'description' => 'Dark Mocha', 'sub_prep' => false, 'uom' => 'Order', 'type' => 'Finished Good']);
});

it('lists a finished good found by its name after the items of that name', function () {
    $f = wastageSearchFixture();
    wastageSearchFinishedGood('FG-0501', 'Chocolate Frappe', [['RM-COCOA', 30, 'Gm', 0.5]]);

    $result = wastageSearch($f['store'], 'Chocolate');

    expect(array_map(fn ($item) => [$item['item_code'], $item['product']['code'] ?? null], $result['items']))->toBe([
        ['RM-SYRUP', null],
        ['FG-0501', 'FG-0501'],
    ]);
});

it('leaves out a finished good that is inactive or has no BOM', function () {
    $f = wastageSearchFixture();
    wastageSearchFinishedGood('FG-0600', 'Retired Latte', [['RM-COCOA', 30, 'Gm', 0.5]], false);
    wastageSearchFinishedGood('FG-0601', 'Recipeless Latte', []);

    expect(wastageSearch($f['store'], 'Latte')['items'])->toBe([]);
});

it('keeps an item search as it was', function () {
    $f = wastageSearchFixture();

    $result = wastageSearch($f['store'], 'Cocoa');

    // Every unit of the item, and nothing about a recipe.
    expect(array_column($result['items'], 'alt_uom'))->toBe(['Gm', 'Bag'])
        ->and($result['items'][0])->not->toHaveKey('product')
        ->and($result['more_products'])->toBeFalse();
});

it('still finds a Sub-Prep by its POS code, as itself', function () {
    $f = wastageSearchFixture();
    wastageSearchSubPrep('SP-0100', 'Hazelnut Base', [['RM-SUGAR', 5, 'Gm']]);

    $result = wastageSearch($f['store'], 'SP-0100');

    expect($result['items'])->toHaveCount(1)
        ->and($result['items'][0])->toMatchArray(['sub_prep' => true, 'item_code' => 'SP-0100'])
        ->and($result['items'][0]['product'])->toMatchArray(['code' => 'SP-0100', 'sub_prep' => true, 'type' => 'Sub-Prep']);
});

it('does not list the Sub-Preps of another entity', function () {
    $f = wastageSearchFixture();

    $other = Entity::create(['name' => 'Other Entity', 'code' => 'OE'.uniqid(), 'is_active' => true]);
    app(EntityContext::class)->set($other->id);
    wastageSearchSubPrep('SP-9999', 'Hazelnut Mix', [['RM-SUGAR', 5, 'Gm']]);
    app(EntityContext::class)->set($f['entity']->id);

    expect(wastageSearch($f['store'], 'Hazelnut')['items'])->toBe([]);
});

it('lists ten Sub-Preps at most and says more matched', function () {
    $f = wastageSearchFixture();

    foreach (range(1, 11) as $n) {
        wastageSearchSubPrep(sprintf('BD-%02d', $n), sprintf('Bulk Base %02d', $n), [['RM-SUGAR', $n, 'Gm']]);
    }

    $result = wastageSearch($f['store'], 'Bulk Base');

    expect($result['more_products'])->toBeTrue()
        ->and(array_map(fn ($item) => $item['product']['code'], $result['items']))
        ->toBe(array_map(fn ($n) => sprintf('BD-%02d', $n), range(1, 10)));
});

it('says whether out-of-stock items may be added, as the active entity set it in Wastage Settings', function () {
    $f = wastageSearchFixture();
    $settings = app(WastageApprovalSettingsService::class);

    expect(wastageSearch($f['store'], 'Sugar')['allow_out_of_stock'])->toBeFalse();

    $settings->setAllowOutOfStockItems(true);

    $other = Entity::create(['name' => 'Other Entity', 'code' => 'OE'.uniqid(), 'is_active' => true]);

    expect(wastageSearch($f['store'], 'Sugar')['allow_out_of_stock'])->toBeTrue()
        ->and($settings->allowsOutOfStockItems($other->id))->toBeFalse();
});
