<?php

use App\Exports\MonthEndCountDownloadExport;
use App\Http\Controllers\MonthEndCountController;
use App\Models\Entity;
use App\Models\MonthEndCountItem;
use App\Models\MonthEndSchedule;
use App\Models\SAPMasterfile;
use App\Models\StoreBranch;
use App\Models\User;
use App\Models\UserAssignedStoreBranch;
use App\Support\EntityContext;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Maatwebsite\Excel\Facades\Excel;

// The controller is called directly: every test HTTP request disconnects the database on
// terminate(), which rolls back RefreshDatabase's transaction. The file is a real workbook
// written by the template's own export, so the import runs as it does for a store.

afterEach(fn () => Carbon::setTestNow());

/** August's count (Aug 31) on Sep 1, inside the upload window, for a store with nothing unfinished. */
function mecUploadFixture(): array
{
    Carbon::setTestNow(Carbon::parse('2026-09-01 10:00', 'Asia/Manila'));

    $entity = Entity::create(['name' => 'Test Entity', 'code' => 'TE'.uniqid(), 'is_active' => true]);
    app(EntityContext::class)->set($entity->id);

    $user = User::factory()->create();
    $store = StoreBranch::create(['branch_code' => 'TST', 'brand_code' => 'TST', 'name' => 'Test Store', 'store_status' => 'Active', 'is_active' => 1]);
    UserAssignedStoreBranch::create(['user_id' => $user->id, 'store_branch_id' => $store->id]);
    $schedule = MonthEndSchedule::create(['year' => 2026, 'month' => 8, 'calculated_date' => '2026-08-31', 'created_by' => $user->id]);

    return compact('user', 'store', 'schedule');
}

/**
 * Uploads the store's filled-in count sheet: lines of [item code, conversion, bulk qty, loose qty, classification?].
 * $classificationHeading writes that column under another heading, as a template downloaded before the rename.
 */
function uploadMecCount(array $f, array $lines, bool $withCurrentSoh = true, string $classificationHeading = 'Classification', bool $replace = false)
{
    $rows = collect($lines)->map(function (array $line) use ($withCurrentSoh) {
        [$code, $conversion, $bulk, $loose] = $line;
        $classification = $line[4] ?? '';
        SAPMasterfile::firstOrCreate(['ItemCode' => $code, 'AltUOM' => 'Case'], ['ItemDescription' => $code, 'AltQty' => 1, 'BaseQty' => 1, 'BaseUOM' => 'Case', 'is_active' => true]);

        return [
            'Item Code' => $code, 'Item Name' => $code, 'Classification' => $classification, 'Area' => '', 'Category 2' => '',
            'Packaging' => '', 'Conversion' => $conversion, 'Bulk UOM' => 'Case', 'Loose UOM' => 'Gm',
            ...($withCurrentSoh ? ['Current SOH' => 7] : []),
            'Bulk Qty' => $bulk, 'Loose Qty' => $loose, 'Remarks' => '',
        ];
    });

    $path = tempnam(sys_get_temp_dir(), 'mec');
    $export = new class($rows, $withCurrentSoh, $classificationHeading) extends MonthEndCountDownloadExport
    {
        public function __construct(\Illuminate\Support\Collection $items, bool $withCurrentSoh, private string $classificationHeading)
        {
            parent::__construct($items, $withCurrentSoh);
        }

        public function headings(): array
        {
            return array_map(fn ($h) => $h === 'Classification' ? $this->classificationHeading : $h, parent::headings());
        }
    };
    file_put_contents($path, Excel::raw($export, \Maatwebsite\Excel\Excel::XLSX));

    test()->actingAs($f['user']);

    try {
        return app(MonthEndCountController::class)->upload(Request::create(
            '/month-end-count/upload', 'POST', ['schedule_id' => $f['schedule']->id, 'branch_id' => $f['store']->id, ...($replace ? ['replace' => '1'] : [])], [],
            ['file' => new UploadedFile($path, 'count.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true)]
        ));
    } finally {
        @unlink($path);
    }
}

it('saves a count whose loose quantity is a tiny fraction of the bulk unit', function () {
    $f = mecUploadFixture();

    // 1 Gm loose of an 18,720 Gm Case is 0.0000534 Case, which PHP hands the database as
    // "5.3418803418803E-5". SQL Server refuses to read that as a decimal and rolls the whole
    // upload back, so the store only ever saw "Cannot roll back trans3".
    $response = uploadMecCount($f, [
        ['RM-SYRUP', 18720, '', 1],
        ['RM-SUGAR', 1000, 2, 500],
        ['RM-CUPS', 3, 1, 1],
    ]);

    expect(session('errors')?->get('error'))->toBeNull()
        ->and($response->getTargetUrl())->toBe(route('month-end-count.review', ['schedule' => $f['schedule']->id, 'branch' => $f['store']->id]));

    $counted = fn (string $column) => MonthEndCountItem::where('month_end_schedule_id', $f['schedule']->id)
        ->where('branch_id', $f['store']->id)->pluck($column, 'item_code')->all();
    $totals = ['RM-SYRUP' => '0.0001', 'RM-SUGAR' => '2.5000', 'RM-CUPS' => '1.3333'];

    expect($counted('total_qty'))->toEqual($totals);

    // Submitting works the total out again from the saved quantities, and hit the same wall.
    $submitted = app(MonthEndCountController::class)->submitForApproval(Request::create('/month-end-count/submit', 'POST'), $f['schedule'], $f['store']);

    expect(session('errors')?->get('error'))->toBeNull()
        ->and($submitted->getTargetUrl())->toBe(route('month-end-count.index'))
        ->and($counted('total_qty'))->toEqual($totals)
        ->and(array_values(array_unique($counted('status'))))->toBe(['pending_level1_approval']);
});

it('uploads today\'s template, which has no Current SOH column, reading each column by its heading', function () {
    $f = mecUploadFixture();

    uploadMecCount($f, [['RM-SUGAR', 1000, 2, 500]], withCurrentSoh: false);
    $sugar = MonthEndCountItem::where('item_code', 'RM-SUGAR')->sole();

    expect(session('errors')?->get('error'))->toBeNull()
        ->and($sugar->total_qty)->toBe('2.5000')
        ->and($sugar->current_soh)->toEqual(0);
});

it('still uploads a template downloaded while it had the Current SOH column', function () {
    $f = mecUploadFixture();

    uploadMecCount($f, [['RM-CUPS', 3, 1, 1]]);
    $cups = MonthEndCountItem::where('item_code', 'RM-CUPS')->sole();

    expect(session('errors')?->get('error'))->toBeNull()
        ->and($cups->total_qty)->toBe('1.3333')
        ->and($cups->current_soh)->toEqual(7);
});

it('saves each line\'s Classification from the template', function () {
    $f = mecUploadFixture();

    uploadMecCount($f, [['RM-SUGAR', 1000, 2, 500, 'DRY GOODS']]);

    expect(session('errors')?->get('error'))->toBeNull()
        ->and(MonthEndCountItem::where('item_code', 'RM-SUGAR')->sole()->category)->toBe('DRY GOODS');
});

it('still reads the Classification of a template downloaded while the column was headed Category 1', function () {
    $f = mecUploadFixture();

    uploadMecCount($f, [['RM-SUGAR', 1000, 2, 500, 'DRY GOODS']], classificationHeading: 'Category 1');

    expect(session('errors')?->get('error'))->toBeNull()
        ->and(MonthEndCountItem::where('item_code', 'RM-SUGAR')->sole()->category)->toBe('DRY GOODS');
});

/** The branch's saved count lines: item code => [bulk qty, status]. */
function mecCountLines(array $f): array
{
    return MonthEndCountItem::where('month_end_schedule_id', $f['schedule']->id)->where('branch_id', $f['store']->id)
        ->orderBy('item_code')->get()
        ->mapWithKeys(fn ($item) => [$item->item_code => [$item->bulk_qty, $item->status]])->all();
}

function mecUploadError(): string
{
    $error = implode(' ', session('errors')?->get('error') ?? []);
    session()->forget('errors');

    return $error;
}

it('refuses a count sheet with nothing counted, whether its quantities are zeros or left blank', function () {
    $f = mecUploadFixture();

    uploadMecCount($f, [['RM-SUGAR', 1000, 0, 0], ['RM-CUPS', 3, 0, '']]);
    expect(mecUploadError())->toContain('no quantities')->and(mecCountLines($f))->toBe([]);

    uploadMecCount($f, [['RM-SUGAR', 1000, '', ''], ['RM-CUPS', 3, '', '']]);
    expect(mecUploadError())->toContain('no quantities')->and(mecCountLines($f))->toBe([]);

    // One counted line is enough; the other lines' zeros are counts of nothing on hand.
    uploadMecCount($f, [['RM-SUGAR', 1000, 0, 0], ['RM-CUPS', 3, 0, 1]]);
    expect(mecUploadError())->toBe('')
        ->and(mecCountLines($f))->toBe(['RM-CUPS' => ['0.0000', 'uploaded'], 'RM-SUGAR' => ['0.0000', 'uploaded']]);
});

it('replaces a count the store has not submitted when it is re-uploaded, and only then', function () {
    $f = mecUploadFixture();

    uploadMecCount($f, [['RM-SUGAR', 1000, 2, 0], ['RM-CUPS', 3, 1, 0]]);
    expect(mecUploadError())->toBe('');

    // A second plain upload is still refused, and points the store to the re-upload.
    uploadMecCount($f, [['RM-SUGAR', 1000, 9, 0]]);
    expect(mecUploadError())->toContain('Re-upload Count')
        ->and(mecCountLines($f))->toBe(['RM-CUPS' => ['1.0000', 'uploaded'], 'RM-SUGAR' => ['2.0000', 'uploaded']]);

    // A re-upload whose file has nothing counted leaves the uploaded count as it was.
    uploadMecCount($f, [['RM-SUGAR', 1000, 0, 0]], replace: true);
    expect(mecUploadError())->toContain('no quantities')
        ->and(mecCountLines($f))->toBe(['RM-CUPS' => ['1.0000', 'uploaded'], 'RM-SUGAR' => ['2.0000', 'uploaded']]);

    // The re-upload overwrites the count: a line missing from the new file is gone.
    $response = uploadMecCount($f, [['RM-SUGAR', 1000, 5, 0], ['RM-SALT', 1000, 3, 0]], replace: true);
    expect(mecUploadError())->toBe('')
        ->and($response->getTargetUrl())->toBe(route('month-end-count.review', ['schedule' => $f['schedule']->id, 'branch' => $f['store']->id]))
        ->and(mecCountLines($f))->toBe(['RM-SALT' => ['3.0000', 'uploaded'], 'RM-SUGAR' => ['5.0000', 'uploaded']]);

    // Once submitted for Level 1 it can no longer be replaced; only an approver's rejection reopens it.
    app(MonthEndCountController::class)->submitForApproval(Request::create('/month-end-count/submit', 'POST'), $f['schedule'], $f['store']);
    expect(mecUploadError())->toBe('');

    uploadMecCount($f, [['RM-SUGAR', 1000, 7, 0]], replace: true);
    expect(mecUploadError())->toContain('already submitted for approval')
        ->and(mecCountLines($f))->toBe(['RM-SALT' => ['3.0000', 'pending_level1_approval'], 'RM-SUGAR' => ['5.0000', 'pending_level1_approval']]);
});

it('does not submit a count already saved with nothing counted', function () {
    $f = mecUploadFixture();

    uploadMecCount($f, [['RM-SUGAR', 1000, 2, 0]]);
    MonthEndCountItem::where('item_code', 'RM-SUGAR')->update(['bulk_qty' => 0]);
    expect(mecUploadError())->toBe('');

    test()->actingAs($f['user']);
    app(MonthEndCountController::class)->submitForApproval(Request::create('/month-end-count/submit', 'POST'), $f['schedule'], $f['store']);

    expect(mecUploadError())->toContain('no quantities')
        ->and(mecCountLines($f))->toBe(['RM-SUGAR' => ['0.0000', 'uploaded']]);
});
