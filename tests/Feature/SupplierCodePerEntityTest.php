<?php

use App\Http\Controllers\SupplierController;
use App\Http\Services\UserService;
use App\Models\Entity;
use App\Models\StoreBranch;
use App\Models\Supplier;
use App\Models\User;
use App\Support\EntityContext;
use Illuminate\Http\Request;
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
