<?php

use App\Enums\WastageStatus;
use App\Exports\WastageExport;
use App\Http\Controllers\WastageController;
use App\Http\Services\WastageService;
use App\Models\Entity;
use App\Models\SAPMasterfile;
use App\Models\StoreBranch;
use App\Models\User;
use App\Models\UserAssignedStoreBranch;
use App\Models\Wastage;
use App\Support\EntityContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;

// Export to Excel on the Wastage Record page: the records the list shows, and the costs only for
// a user who sees them there. Controllers are called directly, since a test HTTP request
// disconnects the database on terminate().

beforeEach(function () {
    $entity = Entity::create(['name' => 'Export Entity', 'code' => 'EX'.uniqid(), 'is_active' => true]);
    app(EntityContext::class)->set($entity->id);

    if (DB::selectOne("SELECT 1 AS present FROM sys.indexes WHERE object_id = OBJECT_ID('sap_masterfiles') AND name = 'sap_masterfiles_itemcode_unique'")) {
        DB::statement('DROP INDEX sap_masterfiles_itemcode_unique ON sap_masterfiles');
    }
    foreach (['export wastage record', 'view cost wastage record'] as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $this->user = User::factory()->create(['first_name' => 'Ana', 'last_name' => 'Store']);
    $this->user->givePermissionTo('export wastage record');
    $this->actingAs($this->user);

    $store = fn (string $code, string $name) => StoreBranch::create([
        'branch_code' => $code, 'brand_code' => $code, 'name' => $name, 'store_status' => 'Active', 'is_active' => 1,
    ]);
    $mine = $store('TEXA', 'My Store');
    $other = $store('TEXB', 'Other Store');
    UserAssignedStoreBranch::create(['user_id' => $this->user->id, 'store_branch_id' => $mine->id]);

    $item = fn (string $code, string $name, string $alt, string $base, int $size) => SAPMasterfile::create([
        'ItemCode' => $code, 'ItemDescription' => $name, 'AltUOM' => $alt, 'BaseUOM' => $base, 'AltQty' => 1, 'BaseQty' => $size, 'is_active' => true,
    ]);
    $cookie = $item('250D9A', 'Cookie', 'PACK(100)', 'PC', 100);
    $milk = $item('402A2A', 'Milk', 'Can', 'Can', 1);

    $line = fn (StoreBranch $store, string $no, SAPMasterfile $sap, float $quantity, float $cost, array $more = []) => Wastage::create($more + [
        'store_branch_id' => $store->id, 'wastage_no' => $no, 'wastage_date' => '2026-11-23', 'sap_masterfile_id' => $sap->id,
        'wastage_qty' => $quantity, 'cost' => $cost, 'reason' => 'Spoilage', 'created_by' => $this->user->id,
        'wastage_status' => WastageStatus::PENDING->value,
    ]);
    $line($mine, 'WS-EX-1', $cookie, 2, 480);
    $line($mine, 'WS-EX-1', $milk, 0.5, 45);
    $line($mine, 'WS-EX-2', $milk, 1, 45, [
        'wastage_status' => WastageStatus::APPROVED_LVL2->value, 'approved_level1_by' => $this->user->id, 'approved_level1_date' => '2026-12-21 10:33:00',
        'approved_level2_by' => $this->user->id, 'approved_level2_date' => '2026-12-21 10:36:00',
    ]);
    $line($other, 'WS-EX-9', $milk, 7, 45);
});

/** The rows of the downloaded file, each keyed by its headings. */
function wastageExportRows(array $query = []): array
{
    test()->travelTo('2026-12-21 18:00:00');
    $response = app(WastageController::class)->export(Request::create('/wastage/export', 'GET', $query));
    $rows = IOFactory::createReader('Xlsx')->load($response->getFile()->getPathname())->getActiveSheet()->toArray(null, true, true, false);
    @unlink($response->getFile()->getPathname());

    return array_map(fn ($row) => array_combine($rows[0], $row), array_slice($rows, 1));
}

it('downloads the records the list shows, with the costs for a user who sees them', function () {
    $this->user->givePermissionTo('view cost wastage record');

    $rows = wastageExportRows(['status' => 'all']);

    // Newest record first, its lines together; another store's record is not in it.
    expect(array_column($rows, 'Wastage No'))->toBe(['WS-EX-2', 'WS-EX-1', 'WS-EX-1'])
        ->and($rows[1])->toMatchArray([
            // In the unit it was wasted in: 2 PACK(100), not 2 PC.
            'Store Branch' => 'My Store', 'Item Code' => '250D9A', 'Wastage Quantity' => '2.000', 'UoM' => 'PACK(100)',
            'Cost per Unit' => '480.00', 'Total Cost' => '960.00', 'Status' => 'Pending', 'Wastage Date' => '11/23/2026', 'Encoded By' => 'Ana Store',
        ])
        ->and($rows[0])->toMatchArray([
            'Approved Level 1 Date' => '12/21/2026 10:33 AM', 'Approved Level 1 By' => 'Ana Store',
            'Approved Level 2 Date' => '12/21/2026 10:36 AM', 'Approved Level 2 By' => 'Ana Store',
        ]);
});

it('leaves the cost columns out for a user who may not see costs', function () {
    $row = wastageExportRows(['status' => 'all'])[1];

    expect($row)->not->toHaveKeys(['Cost per Unit'])->not->toHaveKeys(['Total Cost'])
        ->and($row)->toMatchArray(['Wastage Quantity' => '2.000', 'UoM' => 'PACK(100)', 'Wastage Reason' => 'Spoilage', 'Wastage Date' => '11/23/2026'])
        ->and(json_encode($row))->not->toContain('480')->not->toContain('960');
});

it('follows the status and search of the list', function () {
    expect(array_column(wastageExportRows(['status' => 'approved_lvl2']), 'Wastage No'))->toBe(['WS-EX-2'])
        // The list opens on Pending, and a search that finds one item brings its whole record.
        ->and(array_column(wastageExportRows(), 'Wastage No'))->toBe(['WS-EX-1', 'WS-EX-1'])
        ->and(array_column(wastageExportRows(['status' => 'all', 'search' => 'Cookie']), 'Item Code'))->toBe(['250D9A', '402A2A']);

    $list = app(WastageService::class)->getGroupedWastageRecordsForUser($this->user, ['status' => 'all']);
    expect(collect($list->items())->pluck('wastage_no')->all())->toBe(['WS-EX-2', 'WS-EX-1']);
});

it('gives nothing to a user with no assigned store, and refuses one without the export permission', function () {
    $noStore = User::factory()->create();
    expect(app(WastageService::class)->prepareExportData($noStore, ['status' => 'all']))->toBeEmpty();

    $this->user->revokePermissionTo('export wastage record');
    expect(fn () => app(WastageController::class)->export(Request::create('/')))->toThrow(HttpException::class);
});
