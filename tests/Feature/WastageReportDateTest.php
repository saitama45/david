<?php

use App\Enums\WastageStatus;
use App\Exports\WastageReportExport;
use App\Http\Controllers\WastageReportController;
use App\Http\Services\WastageService;
use App\Models\Entity;
use App\Models\SAPMasterfile;
use App\Models\StoreBranch;
use App\Models\User;
use App\Models\UserAssignedStoreBranch;
use App\Models\Wastage;
use App\Support\EntityContext;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Models\Permission;

// The Wastage Report dates a record by its Wastage Date, as the Inventory Movement Report does:
// a November wastage encoded in December is November's. Controllers are called directly, since a
// test HTTP request disconnects the database on terminate().

beforeEach(function () {
    $entity = Entity::create(['name' => 'Date Entity', 'code' => 'DE'.uniqid(), 'is_active' => true]);
    app(EntityContext::class)->set($entity->id);

    Permission::firstOrCreate(['name' => 'export wastage report', 'guard_name' => 'web']);
    $this->user = User::factory()->create();
    $this->user->givePermissionTo('export wastage report');
    $this->actingAs($this->user);

    $store = StoreBranch::create([
        'branch_code' => 'TDAT', 'brand_code' => 'TDAT', 'name' => 'Date Store', 'store_status' => 'Active', 'is_active' => 1,
    ]);
    UserAssignedStoreBranch::create(['user_id' => $this->user->id, 'store_branch_id' => $store->id]);
    $sap = SAPMasterfile::create([
        'ItemCode' => '553D9A', 'ItemDescription' => 'Pao de Quejo',
        'AltUOM' => 'Pc', 'BaseUOM' => 'Pc', 'AltQty' => 1, 'BaseQty' => 1, 'is_active' => true,
    ]);

    // [wastage no, Wastage Date, encoded, quantity]
    foreach ([
        ['WS-LATE', '2026-11-23', '2026-12-19 09:45:00', 2],
        ['WS-DEC', '2026-12-01', '2026-12-20 10:00:00', 5],
        ['WS-OLD', null, '2026-11-10 08:00:00', 1],
    ] as [$no, $day, $encoded, $quantity]) {
        $wastage = Wastage::create([
            'store_branch_id' => $store->id, 'wastage_no' => $no, 'wastage_date' => $day, 'sap_masterfile_id' => $sap->id,
            'wastage_qty' => $quantity, 'cost' => 10, 'reason' => 'Wastage', 'created_by' => $this->user->id,
            'wastage_status' => WastageStatus::APPROVED_LVL2->value,
        ]);
        $wastage->timestamps = false;
        $wastage->forceFill(['created_at' => $encoded])->save();
    }
});

function wastageReportProps(array $query): array
{
    $request = Request::create('/reports/wastage-report', 'GET', $query);
    $request->headers->set('X-Inertia', 'true');

    return app(WastageReportController::class)->index($request)->toResponse($request)->getData(true)['props'];
}

$november = ['date_from' => '2026-11-01', 'date_to' => '2026-11-30'];
$december = ['date_from' => '2026-12-01', 'date_to' => '2026-12-31'];

it('lists a wastage under its Wastage Date, not the day it was encoded', function () use ($november, $december) {
    $props = wastageReportProps($november);

    // Newest Wastage Date first; a record with no Wastage Date goes by the day it was encoded.
    expect(array_column($props['wastages'], 'wastage_date', 'wastage_no'))->toBe(['WS-LATE' => '2026-11-23', 'WS-OLD' => '2026-11-10'])
        ->and((float) $props['summaryTotals']['total_quantity'])->toBe(3.0)
        ->and(array_column(wastageReportProps($december)['wastages'], 'wastage_no'))->toBe(['WS-DEC'])
        ->and(array_column(wastageReportProps($november + ['sort_field' => 'wastage_date', 'sort_direction' => 'asc'])['wastages'], 'wastage_no'))->toBe(['WS-OLD', 'WS-LATE']);
});

it('groups the top waste items by the month of the Wastage Date', function () {
    $months = wastageReportProps(['tab' => 'top_items', 'date_from' => '2026-11-01', 'date_to' => '2026-12-31'])['topItems'];

    expect(array_map('floatval', array_column($months, 'month_total_qty', 'period_label')))->toBe(['December 2026' => 5.0, 'November 2026' => 3.0]);
});

it('exports the Wastage Date beside the day the record was encoded', function () use ($november) {
    $this->travelTo('2026-12-21 17:00:00');
    Excel::fake();

    app(WastageReportController::class)->export(Request::create('/', 'GET', $november));

    Excel::assertDownloaded('wastage_report_'.now('Asia/Manila')->format('Y_m_d_His').'.xlsx', function (WastageReportExport $export) {
        $line = $export->collection()->first();

        expect(array_keys($line))->toBe($export->headings())
            ->and([$line['Wastage #'], $line['Wastage Date'], $line['Date Encoded']])->toBe(['WS-LATE', '11/23/2026', '12/19/2026 09:45 AM']);

        return $export->collection()->count() === 2;
    });
});

it('names the unit that was wasted on the list, the top items and the export', function () {
    $pack = SAPMasterfile::create([
        'ItemCode' => '250D9A', 'ItemDescription' => 'Cookie',
        'AltUOM' => 'PACK(100)', 'BaseUOM' => 'PC', 'AltQty' => 1, 'BaseQty' => 100, 'is_active' => true,
    ]);
    Wastage::where('wastage_no', 'WS-DEC')->first()->update(['sap_masterfile_id' => $pack->id]);
    $december = ['date_from' => '2026-12-01', 'date_to' => '2026-12-31'];

    expect(wastageReportProps($december)['wastages'][0]['sap_masterfile']['AltUOM'])->toBe('PACK(100)')
        ->and(wastageReportProps($december + ['tab' => 'top_items'])['topItems'][0]['items'][0])->toMatchArray(['uom' => 'PACK(100)', 'total_qty' => 5]);

    $this->travelTo('2026-12-21 17:30:00');
    Excel::fake();
    app(WastageReportController::class)->export(Request::create('/', 'GET', $december));
    Excel::assertDownloaded('wastage_report_'.now('Asia/Manila')->format('Y_m_d_His').'.xlsx', function (WastageReportExport $export) {
        return $export->collection()->first()['UoM'] === 'PACK(100)' && (float) $export->collection()->first()['Quantity'] === 5.0;
    });
});

it('filters the wastage list by the Wastage Date and shows it', function () {
    $filters = ['date_range' => '2026-11-01,2026-11-30'];
    $list = app(WastageService::class)->getGroupedWastageRecordsForUser($this->user, $filters);

    expect(collect($list->items())->pluck('wastage_date', 'wastage_no')->sortKeys()->all())->toBe(['WS-LATE' => '2026-11-23', 'WS-OLD' => '2026-11-10']);
});
