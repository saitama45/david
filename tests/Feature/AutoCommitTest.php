<?php

use App\Http\Controllers\CommitPerformanceController;
use App\Http\Controllers\CSMassCommitsController;
use App\Http\Controllers\EmailNotificationsController;
use App\Http\Controllers\OrderingTemplateApprovalController;
use App\Http\Services\AutoCommitService;
use App\Http\Services\CommitPerformanceService;
use App\Http\Services\NotificationMailService;
use App\Http\Services\OrderApprovalReminderService;
use App\Http\Services\RoleService;
use App\Exports\CommitPerformanceExport;
use App\Models\Entity;
use App\Models\OrderedItemReceiveDate;
use App\Models\Setting;
use App\Models\StoreBranch;
use App\Models\StoreOrder;
use App\Models\Supplier;
use App\Models\SupplierItems;
use App\Models\User;
use App\Support\EntityContext;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

// Orders CS has not committed by the commit cutoff are committed by the system (1 day before the
// delivery at 11:59 PM unless the template says otherwise), and Commit Performance counts them.

beforeEach(function () {
    // A Monday morning in Manila. Deliveries below are on Wednesday, so their cutoff is Tuesday 11:59 PM.
    $this->travelTo(Carbon::parse('2026-12-07 10:00', 'Asia/Manila'));
    Setting::set('commit_performance.tracked_from', '2026-12-01 00:00:00');

    $this->entity = Entity::create(['name' => 'Auto Commit Entity', 'code' => 'AC'.uniqid(), 'is_active' => true]);
    app(EntityContext::class)->set($this->entity->id);

    $this->store = StoreBranch::create(['branch_code' => 'AC-1', 'brand_code' => 'AC1', 'name' => 'Auto Commit Store', 'store_status' => 'active', 'is_active' => true]);
    $this->supplier = Supplier::create(['supplier_code' => 'GSI-A', 'name' => 'GSI Auto', 'is_active' => true]);

    foreach ([['CAKE', 'FINISHED GOODS', ''], ['CUP', 'PACKAGING', ''], ['BEANS', 'FINISHED GOODS', 'CONTROL']] as [$code, $category, $classification]) {
        SupplierItems::create([
            'ItemCode' => $code, 'item_name' => $code, 'SupplierCode' => 'GSI-A', 'uom' => 'PCK', 'category' => $category,
            'brand' => '', 'classification' => $classification, 'packaging_config' => '', 'config' => 0, 'cost' => 10, 'is_active' => true,
        ]);
    }

    // CS: may commit everything but finished goods.
    $this->cs = User::factory()->create();
    Permission::firstOrCreate(['name' => 'edit other commits', 'guard_name' => 'web']);
    $this->cs->givePermissionTo('edit other commits');
    $this->cs->store_branches()->attach($this->store->id);
    $this->cs->suppliers()->attach('GSI-A');
    $this->actingAs($this->cs);
});

/** An order of a CAKE and a CUP, 5 ordered and 4 approved each, delivered on Wednesday Dec 9. */
function autoOrder(string $status = 'approved', string $delivery = '2026-12-09', array $values = [], array $items = ['CAKE', 'CUP']): StoreOrder
{
    $order = StoreOrder::create($values + [
        'encoder_id' => test()->cs->id, 'supplier_id' => test()->supplier->id, 'store_branch_id' => test()->store->id,
        'order_number' => 'AC1-'.uniqid(), 'order_date' => $delivery, 'order_status' => $status, 'variant' => 'mass regular',
    ]);

    foreach ($items as $code) {
        $order->store_order_items()->create([
            'item_code' => $code, 'uom' => 'PCK', 'quantity_ordered' => 5, 'quantity_approved' => 4, 'quantity_commited' => 4,
            'cost_per_quantity' => 10, 'total_cost' => 40,
        ]);
    }

    return $order->fresh();
}

function manila(string $moment): Carbon
{
    return Carbon::parse($moment, 'Asia/Manila');
}

function autoLine(StoreOrder $order, string $code)
{
    return $order->store_order_items()->where('item_code', $code)->first();
}

/** Confirm All Commits in CS Mass Commits for the deliveries of a date. */
function csConfirmAll(string $date = '2026-12-09')
{
    return app(CSMassCommitsController::class)->confirmAll(
        Request::create('/cs-mass-commits/confirm-all', 'POST', ['order_date' => $date, 'supplier_id' => 'GSI-A'])
    );
}

function autoReport(array $filters = []): array
{
    return app(CommitPerformanceService::class)->report($filters + [
        'date_from' => '2026-12-01', 'date_to' => '2026-12-31', 'store_ids' => [test()->store->id],
    ]);
}

function inertiaProps($response): array
{
    return (fn () => $this->props)->call($response);
}

// --- The cutoff --------------------------------------------------------------------

it('cuts CS off at 11:59 PM the day before the delivery, unless the template says otherwise', function () {
    expect(AutoCommitService::deadlineFor($this->supplier->fresh(), '2026-12-09')->timezone('Asia/Manila')->format('Y-m-d H:i'))->toBe('2026-12-08 23:59');

    $this->supplier->update(['auto_commit_days_before' => 2, 'auto_commit_time' => '17:30']);
    expect(AutoCommitService::deadlineFor($this->supplier->fresh(), '2026-12-09')->timezone('Asia/Manila')->format('Y-m-d H:i'))->toBe('2026-12-07 17:30');
});

it('starts a new template with auto-commit on, except those with no CS commit', function () {
    expect($this->supplier->fresh()->auto_commit_from)->not->toBeNull();

    foreach (['CPO', 'AO', 'EO', 'ALOC', 'DROPS'] as $code) {
        expect(Supplier::create(['supplier_code' => $code, 'name' => $code, 'is_active' => true])->fresh()->auto_commit_from)->toBeNull();
    }
});

// --- Auto-commit -------------------------------------------------------------------

it('commits what CS left, at the quantity on each line, only once the cutoff has passed', function () {
    $order = autoOrder();
    autoLine($order, 'CUP')->update(['quantity_commited' => 3]);

    $this->travelTo(manila('2026-12-08 23:59:30'));
    expect(app(AutoCommitService::class)->runDue()['orders'])->toBe(0)
        ->and($order->fresh()->order_status)->toBe('approved');

    $this->travelTo(manila('2026-12-09 00:01'));
    $this->artisan('orders:auto-commit')->assertSuccessful();

    $order = $order->fresh();
    $cup = autoLine($order, 'CUP');
    expect($order->order_status)->toBe('committed')
        ->and($cup->auto_committed_at)->not->toBeNull()
        ->and($cup->committed_by)->toBeNull()          // no person is named as its committer
        ->and($cup->cs_committed_at)->toBeNull()
        ->and((float) $cup->quantity_commited)->toBe(3.0)
        ->and((float) autoLine($order, 'CAKE')->quantity_commited)->toBe(4.0)
        // The store can receive it: each line has its receiving row, at the committed quantity.
        ->and(OrderedItemReceiveDate::whereIn('store_order_item_id', $order->store_order_items->pluck('id'))->count())->toBe(2)
        ->and(app(AutoCommitService::class)->runDue()['orders'])->toBe(0);
});

it('emails the store the auto-committed items that differ from its order, without saying CS committed them', function () {
    $this->store->update(['head_chef' => 'chef@example.com']);
    $transport = reminderMailer(['commit_variance_enabled' => true]);
    autoOrder(items: ['CUP']); // 5 ordered, 4 approved

    $this->travelTo(manila('2026-12-09 00:01'));
    $this->artisan('orders:auto-commit')->assertSuccessful();
    $this->artisan('orders:auto-commit')->assertSuccessful();

    expect($transport->messages())->toHaveCount(1)
        ->and($transport->messages()->first()->getOriginalMessage()->getHtmlBody())
        ->toContain('committed automatically after the commit cutoff')->not->toContain('CS committed');
});

it('leaves what CS committed before the cutoff as it is', function () {
    $order = autoOrder();
    csConfirmAll(); // this user commits the CUP; the CAKE is Finished Goods
    expect($order->fresh()->order_status)->toBe('partial_committed');

    $this->travelTo(manila('2026-12-09 00:01'));
    expect(app(AutoCommitService::class)->runDue()['lines'])->toBe(1);

    $cup = autoLine($order, 'CUP');
    expect($order->fresh()->order_status)->toBe('committed')
        ->and((int) $cup->committed_by)->toBe($this->cs->id)
        ->and($cup->auto_committed_at)->toBeNull()
        ->and(autoLine($order, 'CAKE')->auto_committed_at)->not->toBeNull();
});

it('never commits an order that is not approved, has no CS commit, or was placed before the switch', function () {
    $ao = Supplier::create(['supplier_code' => 'AO', 'name' => 'AO', 'is_active' => true]);
    $ao->update(['auto_commit_from' => now()->subDay()]);

    $untouched = [
        autoOrder('pending'),
        autoOrder('rejected'),
        autoOrder(values: ['supplier_id' => $ao->id]),
        autoOrder(values: ['variant' => 'mass dts']),
    ];
    $older = autoOrder();
    DB::table('store_orders')->where('id', $older->id)->update(['created_at' => now()->subWeek()->format('Y-m-d H:i:s')]);

    $this->travelTo(manila('2026-12-10 08:00'));
    expect(app(AutoCommitService::class)->runDue()['orders'])->toBe(0);

    foreach ([...$untouched, $older] as $order) {
        expect($order->fresh()->order_status)->toBe($order->order_status);
    }

    // Switched off, even a new order waits for CS.
    $this->travelTo(manila('2026-12-07 11:00'));
    $new = autoOrder();
    $this->supplier->update(['auto_commit_from' => null]);
    $this->travelTo(manila('2026-12-10 08:00'));
    expect(app(AutoCommitService::class)->runDue()['orders'])->toBe(0)
        ->and($new->fresh()->order_status)->toBe('approved');
});

it('gives CS its minimum hours on an order that reached it close to the cutoff', function () {
    // Approved at 10 PM on Tuesday, two hours before the cutoff.
    $order = autoOrder(values: ['approval_action_date' => '2026-12-08 22:00:00']);

    $this->travelTo(manila('2026-12-09 01:59'));
    expect(app(AutoCommitService::class)->runDue()['orders'])->toBe(0);

    $this->travelTo(manila('2026-12-09 02:01'));
    expect(app(AutoCommitService::class)->runDue()['orders'])->toBe(1)
        ->and($order->fresh()->commit_short_notice)->toBeTrue()
        ->and(autoReport()['summary'])->toMatchArray(['late_to_cs' => 1, 'due' => 0, 'rate' => null]);
});

// --- CS Mass Commits ---------------------------------------------------------------

it('locks an auto-committed line for CS, in the grid and in Confirm All', function () {
    $order = autoOrder();
    $this->travelTo(manila('2026-12-09 08:00'));

    // Opening the page past the cutoff commits it first, even if the background check has not run.
    $props = inertiaProps(app(CSMassCommitsController::class)->index(
        Request::create('/cs-mass-commits', 'GET', ['order_date' => '2026-12-09', 'supplier_id' => 'GSI-A'])
    ));
    $cup = collect($props['report'])->firstWhere('item_code', 'CUP');
    expect($order->fresh()->order_status)->toBe('committed')
        ->and((int) data_get($cup, 'auto_AC1'))->toBe(1)
        ->and($props['commitCutoffs'])->toBe([]);

    $edit = app(CSMassCommitsController::class)->updateCommit(Request::create('/', 'POST', [
        'order_date' => '2026-12-09', 'item_code' => 'CUP', 'brand_code' => 'AC1', 'new_quantity' => 1, 'supplier_id' => 'GSI-A',
    ]));
    expect($edit->getStatusCode())->toBe(422)
        ->and($edit->getData()->message)->toBe(AutoCommitService::LOCKED_MESSAGE);

    csConfirmAll();
    expect(autoLine($order, 'CUP')->committed_by)->toBeNull()
        ->and(autoLine($order, 'CUP')->cs_committed_at)->toBeNull()
        ->and((float) autoLine($order, 'CUP')->quantity_commited)->toBe(4.0);
});

it('tells CS when its open orders will be auto-committed', function () {
    autoOrder();
    autoOrder('pending');

    $props = inertiaProps(app(CSMassCommitsController::class)->index(
        Request::create('/cs-mass-commits', 'GET', ['order_date' => '2026-12-09', 'supplier_id' => 'GSI-A'])
    ));

    expect($props['commitCutoffs'])->toBe([['template' => 'GSI-A', 'at' => 'Dec 8, 2026 11:59 PM', 'orders' => 1]]);
});

it('no longer lets Confirm All commit an order still waiting for approval', function () {
    $pending = autoOrder('pending');
    $rejected = autoOrder('rejected');
    csConfirmAll();

    expect($pending->fresh()->order_status)->toBe('pending')
        ->and($rejected->fresh()->order_status)->toBe('rejected')
        ->and(autoLine($pending, 'CUP')->committed_by)->toBeNull();
});

// --- Commit Performance ------------------------------------------------------------

it('rates CS on the orders it committed in full before the cutoff', function () {
    $onTime = autoOrder(items: ['CUP']);
    $partly = autoOrder();
    csConfirmAll();
    $fully = autoOrder('approved', '2026-12-10', items: ['BEANS']);
    $waiting = autoOrder('approved', '2026-12-18');
    $pending = autoOrder('pending');

    $this->travelTo(manila('2026-12-10 08:00'));
    app(AutoCommitService::class)->runDue();
    $report = autoReport();

    expect($report['orders']->pluck('result', 'id')->all())->toEqual([
        $onTime->id => 'on_time', $partly->id => 'partly_auto', $fully->id => 'fully_auto',
        $waiting->id => 'waiting', $pending->id => 'waiting_approval',
    ])
        ->and($report['summary'])->toMatchArray([
            'total' => 5, 'due' => 3, 'on_time' => 1, 'partly_auto' => 1, 'fully_auto' => 1, 'rate' => 33.3333, 'overdue_approval' => 1,
        ])
        // Named by team, never by person: CS did its CUPs, Finished Goods missed the CAKE.
        ->and($report['orders']->firstWhere('id', $partly->id)['missed_by'])->toBe(['Finished Goods'])
        ->and(collect($report['teams'])->pluck('rate', 'name')->all())->toBe(['Finished Goods' => 0.0, 'Control' => 0.0, 'Others' => 100.0])
        ->and(collect($report['weeks'])->pluck('due', 'name')->all())->toBe(['Dec 7 - Dec 13, 2026' => 3, 'Dec 14 - Dec 20, 2026' => 0]);

    // Confirming again later, or moving the cutoff, does not rewrite the result.
    csConfirmAll();
    $this->supplier->update(['auto_commit_days_before' => 5]);
    expect(autoReport()['summary']['on_time'])->toBe(1);
});

it('counts an order CS committed late as not committed on time while auto-commit is off', function () {
    $this->supplier->update(['auto_commit_from' => null]);
    $late = autoOrder(items: ['CUP']);
    $never = autoOrder(items: ['CUP'], delivery: '2026-12-10');

    $this->travelTo(manila('2026-12-10 08:00'));
    csConfirmAll();

    expect(autoReport()['orders']->pluck('result', 'id')->all())->toEqual([$late->id => 'missed', $never->id => 'missed']);
});

it('leaves out orders placed before tracking, other stores and templates with no CS commit', function () {
    $other = StoreBranch::create(['branch_code' => 'AC-2', 'brand_code' => 'AC2', 'name' => 'Not Assigned', 'store_status' => 'active', 'is_active' => true]);
    $cpo = Supplier::create(['supplier_code' => 'CPO', 'name' => 'CPO', 'is_active' => true]);
    autoOrder(values: ['store_branch_id' => $other->id]);
    autoOrder(values: ['supplier_id' => $cpo->id]);
    $older = autoOrder();
    DB::table('store_orders')->where('id', $older->id)->update(['created_at' => '2026-11-20 08:00:00']);
    $counted = autoOrder();

    $props = inertiaProps(app(CommitPerformanceController::class)->index(Request::create('/reports/commit-performance', 'GET')));

    expect(collect($props['orders']->items())->pluck('id')->all())->toBe([$counted->id])
        ->and($props['templateOptions']->pluck('label')->all())->toBe(['GSI-A - GSI Auto'])
        // A store the user is not assigned to cannot be asked for either.
        ->and(inertiaProps(app(CommitPerformanceController::class)->index(
            Request::create('/reports/commit-performance', 'GET', ['store_ids' => [$other->id]])
        ))['summary']['total'])->toBe(0);
});

it('exports the summary and the orders, zeroes included', function () {
    autoOrder(items: ['CUP']);
    csConfirmAll();
    $this->travelTo(manila('2026-12-09 08:00'));

    $path = 'commit-performance-test.xlsx';
    Excel::store(new CommitPerformanceExport(autoReport(), ['date_from' => '2026-12-01', 'date_to' => '2026-12-31'], 95.0), $path, 'local');
    $file = Illuminate\Support\Facades\Storage::disk('local')->path($path);
    $book = PhpOffice\PhpSpreadsheet\IOFactory::load($file);
    unlink($file);

    $summary = $book->getSheetByName('Summary');
    expect($summary->getCell('A3')->getValue())->toBe('Target: 95.0000%')
        ->and($summary->getCell('B6')->getFormattedValue())->toBe('100.0000%')
        ->and($summary->getCell('E6')->getValue())->toBe(0)
        ->and($book->getSheetByName('Orders')->getCell('K2')->getValue())->toBe('On Time');
});

// --- Settings ----------------------------------------------------------------------

it('saves each template\'s switch and cutoff, and the entity\'s target', function () {
    $controller = app(OrderingTemplateApprovalController::class);
    $save = fn (array $values, ?Supplier $supplier = null) => $controller->update(
        Request::create('/', 'POST', ['is_forapproval_massorders' => false] + $values), ($supplier ?? $this->supplier)->fresh()
    );
    $since = $this->supplier->fresh()->auto_commit_from;

    $this->travelTo(manila('2026-12-07 15:00'));
    $save(['auto_commit' => true, 'auto_commit_days_before' => 2, 'auto_commit_time' => '18:00', 'auto_commit_min_hours' => 6]);
    $saved = $this->supplier->fresh();
    expect($saved->auto_commit_from->eq($since))->toBeTrue() // still on: the moment it applies from does not move
        ->and([$saved->auto_commit_days_before, $saved->auto_commit_time, $saved->auto_commit_min_hours])->toBe([2, '18:00', 6]);

    $save(['auto_commit' => false]);
    expect($this->supplier->fresh()->auto_commit_from)->toBeNull();
    $save(['auto_commit' => true]);
    expect($this->supplier->fresh()->auto_commit_from->eq(now()->startOfSecond()))->toBeTrue();

    $cpo = Supplier::create(['supplier_code' => 'CPO', 'name' => 'CPO', 'is_active' => true]);
    $save(['auto_commit' => true], $cpo);
    expect($cpo->fresh()->auto_commit_from)->toBeNull();

    foreach ([['auto_commit_days_before' => 15], ['auto_commit_time' => '25:00'], ['auto_commit_min_hours' => 73]] as $bad) {
        expect(fn () => $save($bad))->toThrow(Illuminate\Validation\ValidationException::class);
    }

    $target = fn ($value) => $controller->updateTarget(Request::create('/', 'POST', ['target' => $value]));
    $target(95);
    expect(app(CommitPerformanceService::class)->target())->toBe(95.0);
    // Another entity has its own.
    expect(app(EntityContext::class)->runAs($this->entity->id + 1, fn () => app(CommitPerformanceService::class)->target()))->toBeNull();
    $target(null);
    expect(app(CommitPerformanceService::class)->target())->toBeNull();
});

it('offers the report\'s permissions in the role editor', function () {
    $permissions = ['view commit performance report', 'export commit performance report'];
    foreach ($permissions as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    expect(json_encode(app(RoleService::class)->getPermissionsGroup()))->toContain($permissions[0])->toContain($permissions[1]);
});

// --- Approval reminder -------------------------------------------------------------

/** The reminder switched on, with its mailer swapped for the in-memory one. */
function reminderMailer(array $settings = [])
{
    app(NotificationMailService::class)->save($settings + [
        'from_name' => 'DAVID', 'from_address' => 'no-reply@example.com', 'driver' => 'log', 'encryption' => 'tls',
        'commit_variance_enabled' => false, 'approval_reminder_enabled' => true, 'approval_reminder_days_before' => 2,
        'approval_reminder_time_1' => '09:00', 'approval_reminder_time_2' => '16:00',
    ]);
    $mailer = Mail::mailer('array');
    $mock = Mockery::mock(NotificationMailService::class)->makePartial();
    $mock->shouldReceive('mailer')->andReturn($mailer);
    app()->instance(NotificationMailService::class, $mock);

    return $mailer->getSymfonyTransport();
}

/** An active user of the entity whose role approves a level, assigned to the store. */
function reminderApprover(string $email, string $permission = 'approve mass order', bool $assigned = true, string $roleName = ''): User
{
    Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    $role = Role::firstOrCreate(['name' => $roleName ?: "Role {$email}", 'guard_name' => 'web']);
    $role->givePermissionTo($permission);
    test()->entity->roles()->syncWithoutDetaching([$role->id]);

    $user = User::factory()->create(['email' => $email, 'is_active' => true]);
    $user->assignRole($role);
    if ($assigned) {
        $user->store_branches()->attach(test()->store->id);
    }

    return $user;
}

it('reminds each approver of the orders waiting at their level for their stores, once per reminder time', function () {
    $this->supplier->update(['is_forapproval_massorders' => true, 'mass_order_approval_levels' => 2]);
    $transport = reminderMailer();
    reminderApprover('level1@example.com');
    reminderApprover('level2@example.com', 'approve mass order level 2');
    reminderApprover('elsewhere@example.com', assigned: false);
    reminderApprover('admin@example.com', roleName: 'admin');
    reminderApprover('inactive@example.com')->update(['is_active' => false]);

    $first = autoOrder('pending');
    $second = autoOrder('pending');
    DB::table('store_orders')->where('id', $second->id)->update(['approved_level' => 1, 'approval_levels' => 2]);
    autoOrder('pending', '2026-12-20'); // too far ahead
    autoOrder('approved');

    expect(app(OrderApprovalReminderService::class)->run())->toBe(2);

    $sent = $transport->messages()->map->getOriginalMessage()->keyBy(fn ($email) => $email->getTo()[0]->getAddress());
    expect($sent->keys()->sort()->values()->all())->toBe(['level1@example.com', 'level2@example.com'])
        ->and($sent['level1@example.com']->getHtmlBody())->toContain($first->order_number)->toContain('Level 1 of 2')
        ->toContain('the store may run out')->toContain('This is a no-reply email')
        ->and($sent['level1@example.com']->getHtmlBody())->not->toContain($second->order_number)
        ->and($sent['level2@example.com']->getHtmlBody())->toContain($second->order_number)
        ->and($sent['level1@example.com']->getSubject())->toBe('[No-Reply] 1 order is waiting for your approval, possible stock out - Auto Commit Entity');

    // The 9:00 AM reminder is sent once; the next one is at 4:00 PM.
    expect(app(OrderApprovalReminderService::class)->run())->toBe(0);
    $this->travelTo(manila('2026-12-07 16:01'));
    expect(app(OrderApprovalReminderService::class)->run())->toBe(2)
        ->and(app(OrderApprovalReminderService::class)->run())->toBe(0);

    // Decided, nobody is reminded again.
    StoreOrder::where('order_status', 'pending')->update(['order_status' => 'approved']);
    $this->travelTo(manila('2026-12-08 09:01'));
    expect(app(OrderApprovalReminderService::class)->run())->toBe(0);
});

it('sends no reminder while switched off, and starts with the next time once switched on', function () {
    $this->supplier->update(['is_forapproval_massorders' => true]);
    reminderMailer(['approval_reminder_enabled' => false]);
    reminderApprover('level1@example.com');
    autoOrder('pending');
    expect(app(OrderApprovalReminderService::class)->run())->toBe(0);

    // Switched on at 10 AM: 9 AM has passed, so the first one is at 4 PM.
    $payload = [
        'from_name' => 'DAVID', 'from_address' => 'no-reply@example.com', 'driver' => 'log', 'encryption' => 'tls', 'commit_variance_enabled' => false,
        'approval_reminder_enabled' => true, 'approval_reminder_days_before' => 2, 'approval_reminder_time_1' => '09:00', 'approval_reminder_time_2' => '16:00',
    ];
    $save = fn (array $values) => app(EmailNotificationsController::class)->update(Request::create('/email-notifications', 'POST', $values + $payload));
    $save([]);
    expect(app(OrderApprovalReminderService::class)->run())->toBe(0);
    $this->travelTo(manila('2026-12-07 16:01'));
    expect(app(OrderApprovalReminderService::class)->run())->toBe(1);

    foreach ([['approval_reminder_days_before' => 15], ['approval_reminder_time_1' => ''], ['approval_reminder_time_2' => '09:00']] as $bad) {
        expect(fn () => $save($bad))->toThrow(Illuminate\Validation\ValidationException::class);
    }
});
