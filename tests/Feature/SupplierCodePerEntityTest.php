<?php

use App\Http\Controllers\SupplierController;
use App\Http\Services\UserService;
use App\Models\Entity;
use App\Models\StoreBranch;
use App\Models\Supplier;
use App\Models\User;
use App\Support\EntityContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A supplier code is unique per entity (TC may have its own CPO beside Nono's), and a user's
 * ordering templates and stores are assigned per entity: saving a user in one entity keeps
 * what they have in another. Controllers and services are called directly (an HTTP request
 * disconnects the database and rolls back RefreshDatabase).
 */
function twoEntities(): array
{
    return [
        Entity::create(['name' => 'Nonos QA', 'code' => 'NQA'.uniqid(), 'is_active' => true]),
        Entity::create(['name' => 'TC QA', 'code' => 'TQA'.uniqid(), 'is_active' => true]),
    ];
}

function createSupplierIn(Entity $entity, string $code, string $name): void
{
    app(EntityContext::class)->runAs($entity->id, fn () => app(SupplierController::class)->store(
        Request::create('/suppliers', 'POST', ['supplier_code' => $code, 'name' => $name])
    ));
}

afterEach(fn () => app(EntityContext::class)->clear());

it('lets another entity use a supplier code and name, but not the same entity twice', function () {
    [$nonos, $tc] = twoEntities();

    createSupplierIn($nonos, 'CPO', 'CPO');
    createSupplierIn($tc, 'CPO', 'CPO');

    expect(Supplier::where('supplier_code', 'CPO')->pluck('entity_id')->map(fn ($id) => (int) $id)->sort()->values()->all())
        ->toBe([$nonos->id, $tc->id]);

    try {
        createSupplierIn($tc, 'CPO', 'Another name');
        $this->fail('A second CPO in the same entity was accepted.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('supplier_code');
    }
});

it('assigns a template per entity, and saving a user in one entity keeps the other entity\'s templates and stores', function () {
    [$nonos, $tc] = twoEntities();
    $context = app(EntityContext::class);

    $nonosCpo = $context->runAs($nonos->id, fn () => Supplier::create(['supplier_code' => 'CPO', 'name' => 'CPO', 'is_active' => true]));
    $context->runAs($tc->id, fn () => Supplier::create(['supplier_code' => 'CPO', 'name' => 'CPO', 'is_active' => true]));
    $nonosStore = $context->runAs($nonos->id, fn () => StoreBranch::create(['branch_code' => 'NQ-1', 'brand_code' => 'NQ-1', 'name' => 'Nonos Store', 'store_status' => 'active', 'is_active' => true]));
    $tcStore = $context->runAs($tc->id, fn () => StoreBranch::create(['branch_code' => 'TQ-1', 'brand_code' => 'TQ-1', 'name' => 'TC Store', 'store_status' => 'active', 'is_active' => true]));

    $user = User::factory()->create();
    $context->runAs($nonos->id, function () use ($user, $nonosStore) {
        $user->suppliers()->attach('CPO');
        $user->store_branches()->attach($nonosStore->id);
    });

    // Assigned in Nono's only: TC's CPO is not the user's yet.
    expect($context->runAs($nonos->id, fn () => $user->suppliers()->pluck('suppliers.id')->all()))->toEqual([$nonosCpo->id])
        ->and($context->runAs($tc->id, fn () => $user->suppliers()->exists()))->toBeFalse();

    // Users > Edit in TC lists TC's stores and templates only, and saves those.
    $context->runAs($tc->id, fn () => app(UserService::class)->updateUser([
        'is_active' => true,
        'assignedBranches' => [$tcStore->id],
        'assignedSuppliers' => ['CPO'],
    ], $user));

    expect($context->runAs($tc->id, fn () => $user->suppliers()->pluck('suppliers.entity_id')->map(fn ($id) => (int) $id)->all()))->toBe([$tc->id])
        ->and($context->runAs($nonos->id, fn () => $user->suppliers()->pluck('suppliers.id')->all()))->toEqual([$nonosCpo->id])
        ->and($context->runAs($nonos->id, fn () => $user->store_branches()->pluck('store_branches.id')->all()))->toEqual([$nonosStore->id])
        ->and($context->runAs($tc->id, fn () => $user->store_branches()->pluck('store_branches.id')->all()))->toEqual([$tcStore->id]);

    // Unticking in TC removes TC's assignment only.
    $context->runAs($tc->id, fn () => app(UserService::class)->updateUser([
        'is_active' => true,
        'assignedBranches' => [],
        'assignedSuppliers' => [],
    ], $user));

    expect($context->runAs($tc->id, fn () => $user->suppliers()->exists()))->toBeFalse()
        ->and($context->runAs($tc->id, fn () => $user->store_branches()->exists()))->toBeFalse()
        ->and($context->runAs($nonos->id, fn () => $user->suppliers()->pluck('suppliers.id')->all()))->toEqual([$nonosCpo->id])
        ->and($context->runAs($nonos->id, fn () => $user->store_branches()->pluck('store_branches.id')->all()))->toEqual([$nonosStore->id]);
});

it('stamps the supplier\'s entity on an assignment made without an active entity', function () {
    [$nonos] = twoEntities();
    app(EntityContext::class)->runAs($nonos->id, fn () => Supplier::create(['supplier_code' => 'GSI-B', 'name' => 'GSI Bakery', 'is_active' => true]));

    $user = User::factory()->create();
    $user->suppliers()->attach('GSI-B');

    expect(app(EntityContext::class)->runAs($nonos->id, fn () => $user->suppliers()->pluck('suppliers.supplier_code')->all()))->toBe(['GSI-B']);
});

it('renames a supplier code with its assigned users, store delivery days, items and cutoff, in its own entity only', function () {
    [$nonos, $tc] = twoEntities();
    $context = app(EntityContext::class);
    $monday = \App\Models\DeliverySchedule::firstOrCreate(['day' => 'MONDAY']);
    $user = User::factory()->create();

    // Nonos has CPO; TC made its own template under another code before codes could repeat.
    $setUp = function (Entity $entity, string $code) use ($context, $monday, $user) {
        return $context->runAs($entity->id, function () use ($code, $monday, $user, $entity) {
            $supplier = Supplier::create(['supplier_code' => $code, 'name' => "{$code} {$entity->code}", 'is_active' => true]);
            $store = StoreBranch::create(['branch_code' => "{$code}-{$entity->id}", 'brand_code' => "{$code}-{$entity->id}", 'name' => "Store {$entity->id}", 'store_status' => 'active', 'is_active' => true]);
            $store->delivery_schedules()->attach($monday->id, ['variant' => $code]);
            \App\Models\SupplierItems::create([
                'ItemCode' => "ITEM-{$entity->id}", 'item_name' => 'Item', 'SupplierCode' => $code, 'uom' => 'PCS',
                'category' => '', 'brand' => '', 'classification' => '', 'packaging_config' => '', 'config' => 0, 'cost' => 1, 'is_active' => true,
            ]);
            \App\Models\OrdersCutoff::create(['ordering_template' => $code, 'cutoff_1_day' => 1, 'cutoff_1_time' => '10:00:00']);
            $user->suppliers()->attach($code);

            return [$supplier, $store];
        });
    };
    $setUp($nonos, 'CPO');
    [$tcTemplate, $tcStore] = $setUp($tc, 'CPO-TC');

    $context->runAs($tc->id, fn () => app(SupplierController::class)->update(
        Request::create("/suppliers/{$tcTemplate->id}", 'PUT', ['supplier_code' => 'CPO', 'name' => 'CPO', 'is_active' => true]),
        $tcTemplate->id
    ));

    $codes = fn (Entity $entity) => $context->runAs($entity->id, fn () => [
        'assigned' => $user->suppliers()->pluck('suppliers.supplier_code')->all(),
        'schedules' => DB::table('d_t_s_delivery_schedules')->join('store_branches', 'store_branches.id', '=', 'd_t_s_delivery_schedules.store_branch_id')
            ->where('store_branches.entity_id', $entity->id)->pluck('variant')->all(),
        'items' => \App\Models\SupplierItems::pluck('SupplierCode')->all(),
        'cutoffs' => \App\Models\OrdersCutoff::pluck('ordering_template')->all(),
    ]);

    $everywhere = ['assigned' => ['CPO'], 'schedules' => ['CPO'], 'items' => ['CPO'], 'cutoffs' => ['CPO']];
    expect($codes($tc))->toBe($everywhere)
        ->and($codes($nonos))->toBe($everywhere)
        ->and((string) Supplier::withoutGlobalScopes()->find($tcTemplate->id)->supplier_code)->toBe('CPO');
});
