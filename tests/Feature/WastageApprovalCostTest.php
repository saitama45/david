<?php

use App\Enums\WastageStatus;
use App\Http\Controllers\WastageApprovalLevel1Controller;
use App\Http\Controllers\WastageApprovalLevel2Controller;
use App\Models\Entity;
use App\Models\SAPMasterfile;
use App\Models\StoreBranch;
use App\Models\User;
use App\Models\UserAssignedStoreBranch;
use App\Models\Wastage;
use App\Support\EntityContext;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;

// Controllers are called directly: every test HTTP request disconnects the database on
// terminate(), which rolls back RefreshDatabase's transaction.

/** The props of the approval page of one 95 Gm line at 0.89, opened by an approver of that level. */
function wastageApprovalProps(int $level, bool $canViewCost): array
{
    $entity = Entity::create(['name' => 'Cost Entity', 'code' => 'CE'.uniqid(), 'is_active' => true]);
    app(EntityContext::class)->set($entity->id);

    $costPermission = "view total cost in wastage approval level {$level}";
    foreach (["approve wastage level {$level}", "edit wastage approval level {$level}", "delete wastage approval level {$level}", $costPermission] as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $user = User::factory()->create();
    if ($canViewCost) {
        $user->givePermissionTo($costPermission);
    }

    $store = StoreBranch::create([
        'branch_code' => 'TCST', 'brand_code' => 'TCST', 'name' => 'Cost Store', 'store_status' => 'Active', 'is_active' => 1,
    ]);
    UserAssignedStoreBranch::create(['user_id' => $user->id, 'store_branch_id' => $store->id]);
    $sap = SAPMasterfile::create([
        'ItemCode' => '721A2H', 'ItemDescription' => 'Espresso Blend',
        'AltUOM' => 'Gm', 'BaseUOM' => 'Gm', 'AltQty' => 1, 'BaseQty' => 1, 'is_active' => true,
    ]);

    $wastage = Wastage::create([
        'store_branch_id' => $store->id, 'wastage_no' => 'WS-COST-1', 'sap_masterfile_id' => $sap->id,
        'wastage_qty' => 95, 'approverlvl1_qty' => 95, 'cost' => 0.89, 'reason' => 'Wastage', 'created_by' => $user->id,
        'wastage_status' => ($level === 1 ? WastageStatus::PENDING : WastageStatus::APPROVED_LVL1)->value,
    ]);

    test()->actingAs($user);
    $controller = app($level === 1 ? WastageApprovalLevel1Controller::class : WastageApprovalLevel2Controller::class);
    $request = Request::create('/');
    $request->headers->set('X-Inertia', 'true');

    return $controller->show($wastage)->toResponse($request)->getData(true)['props'];
}

it('shows the cost of each line to an approver allowed to see it', function (int $level) {
    $props = wastageApprovalProps($level, true);

    expect($props['permissions']['can_view_cost'])->toBeTrue()
        ->and((float) $props['wastage']['items'][0]['cost'])->toBe(0.89);
})->with([1, 2]);

it('sends no cost to an approver who may not see it', function (int $level) {
    $props = wastageApprovalProps($level, false);

    expect($props['permissions']['can_view_cost'])->toBeFalse()
        ->and($props['wastage']['items'][0]['cost'])->toBeNull();
})->with([1, 2]);
