<?php

namespace App\Http\Services;

use App\Models\Role;
use Exception;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

class RoleService
{
    public function createRole(array $data)
    {
        DB::beginTransaction();
        try {
            $role = Role::create(['name' => $data['name']]);
            if (isset($data['selectedPermissions']) && ! empty($data['selectedPermissions'])) {
                // Fetch Permission models by their IDs
                $permissions = Permission::whereIn('id', $data['selectedPermissions'])->get();
                $role->syncPermissions($permissions);
            } else {
                $role->syncPermissions([]); // Revoke all permissions if none selected
            }
            DB::commit();
        } catch (Exception $e) {
            DB::rollBack();
            throw new Exception('Failed to create role: '.$e->getMessage());
        }
    }

    public function updateRole(array $data, Role $role)
    {
        DB::beginTransaction();
        try {
            $role->update([
                'name' => $data['name'],
            ]);
            if (isset($data['selectedPermissions']) && ! empty($data['selectedPermissions'])) {
                // Fetch Permission models by their IDs
                $permissions = Permission::whereIn('id', $data['selectedPermissions'])->get();
                $role->syncPermissions($permissions);
            } else {
                $role->syncPermissions([]); // Revoke all permissions if none selected
            }
            DB::commit();
        } catch (Exception $e) {
            DB::rollBack();
            throw new Exception('Failed to update role: '.$e->getMessage());
        }
    }

    public function getPermissionsGroup()
    {
        $allPermissions = Permission::all()->keyBy('name'); // Get all permissions keyed by their name

        $groupedPermissions = [];

        // Define the desired hierarchical structure and map permission names to it.
        $permissionStructure = [
            'Dashboard' => [
                'Overview' => [
                    'view dashboard overview',
                ],
                'Go-Live Stores' => [
                    'view go-live stores dashboard',
                ],
                'Sales Mix' => [
                    'view sales mix',
                ],
                'Adoption Rate' => [
                    'view adoption rate dashboard',
                ],
                'Success Rate' => [
                    'view success rate dashboard',
                    'manage success rate tickets',
                ],
            ],
            'Business Rule Exceptions' => [
                'Exception Log' => [
                    'view rule exception log',
                ],
            ],
            'Administration' => [
                'Entities' => [
                    'view entities', 'create entities', 'edit entities', 'delete entities',
                ],
                'Users' => [
                    'view users', 'create users', 'edit users', 'view user', 'delete users',
                ],
                'Roles' => [
                    'view roles', 'create roles', 'edit roles', 'delete roles', 'show roles',
                ],
                'Masterfile' => [
                    'view items list', 'create new items', 'edit items', 'view item', 'delete items', 'export items list',
                    'view sapitems list', 'create sapitems', 'edit sapitems', 'delete sapitems', 'export sapitems list', 'manage sapitem types',
                    'view SupplierItems list', 'create SupplierItems', 'edit SupplierItems', 'delete SupplierItems', 'export SupplierItems list',
                    'view POSMasterfile list', 'create POSMasterfile', 'edit POSMasterfile', 'delete POSMasterfile', 'export POSMasterfile list',
                    'view branches', 'create branch', 'edit branch', 'delete branch', 'export branches',
                    'view suppliers', 'create supplier', 'edit supplier', 'delete supplier', 'export suppliers',
                    'view import logs',
                ],
                'Templates' => [
                    'view templates', 'create templates', 'edit templates', 'delete templates', 'export templates',
                    'view ordering template approval', 'edit ordering template approval',
                    'view month end count templates', 'create month end count templates', 'edit month end count templates', 'delete month end count templates', 'export month end count templates', 'import month end count templates',
                ],
                'Schedules' => [
                    'view dts delivery schedules', 'edit dts delivery schedules', 'export dts delivery schedules',
                    'view dsp delivery schedules', 'view dsp delivery schedule', 'edit dsp delivery schedules',
                    'view month end schedules', 'create month end schedules', 'edit month end schedules', 'delete month end schedules', 'manage month end count settings', 'reopen month end count', 'add missed month end count items',
                    'view orders cutoff', 'edit orders cutoff', 'create orders cutoff', 'show orders cutoff',
                ],
                'Knowledge Base Articles' => [
                    'view knowledge base articles', 'create knowledge base articles', 'edit knowledge base articles', 'delete knowledge base articles',
                ],
                'Wastage Settings' => [
                    'manage wastage settings',
                ],
                'Email Notifications' => [
                    'manage email notifications',
                ],
                'Sidebar Management' => [
                    'manage sidebar',
                ],
            ],
            'Ordering' => [
                'Regular' => [
                    'view store orders', 'create store orders', 'edit store orders', 'view store order', 'export store orders',
                    'view orders for approval list', 'view order for approval', 'approve/decline order request',
                    'view orders for cs approval list', 'view order for cs approval', 'cs approve/decline order request', 'export orders for cs approval list',
                ],
                'Regular DTS' => [
                    'view dts orders', 'create dts orders', 'edit dts orders', 'view dts order', 'export dts orders',
                ],
                'Regular Mass Orders' => [
                    'view mass orders', 'create mass orders', 'edit mass orders', 'show mass orders', 'view cost mass orders',
                    'view cpo orders', 'create cpo orders', 'edit cpo orders',
                    'view mass order approval', 'approve mass order', 'reject mass order',
                    'approve mass order level 2', 'reject mass order level 2', 'approve mass order level 3', 'reject mass order level 3',
                    'view cs mass commits', 'create cs mass commits', 'edit cs mass commits', 'edit finished good commits', 'edit other commits', 'edit control commits', 'change commit uom', 'export cs mass commits',
                ],
                'DTS Mass Orders' => [
                    'view dts mass orders', 'create dts mass orders', 'edit dts mass orders', 'export dts mass orders',
                    'view cs dts mass commit', 'edit cs dts mass commit',
                ],
                'Stock Transfer' => [
                    'view interco requests', 'create interco requests', 'edit interco requests', 'approve interco requests', 'commit interco requests', 'export interco requests',
                    'view interco approvals', 'view store commits', 'commit store orders', 'export store commits',
                ],
                'Ordering Tools' => [
                    'view ordering calendar', 'export ordering calendar', 'view order calculator',
                ],
                'Others' => [
                    'view emergency orders', 'create emergency orders', 'edit emergency orders', 'delete emergency orders', 'export emergency orders',
                    'view emergency order approval', 'approve emergency order', 'decline emergency order',
                    'view additional orders', 'create additional orders', 'edit additional orders', 'delete additional orders', 'export additional orders',
                    'view additional order approval', 'approve additional order', 'decline additional order',
                ],
            ],
            'Receiving' => [
                'Direct Receiving' => [
                    'view direct receiving', 'create direct receiving', 'edit direct receiving', 'delete direct receiving', 'export direct receiving',
                ],
                'Approved Orders' => [
                    'view approved orders', 'view approved order', 'receive orders', 'export approved orders',
                ],
                'Receiving Approvals' => [
                    'view received orders for approval list', 'view approved order for approval', 'approve received orders', 'approve image attachments', 'export received orders for approval list',
                ],
                'Confirmed/Approved Received SO' => [
                    'view approved received items', 'view approved received item', 'cancel approved received item', 'export approved received items',
                ],
                'Interco Receiving' => [
                    'view interco receiving', 'receive interco requests', 'view interco receiving approvals', 'export interco receiving',
                ],
            ],
            'Sales' => [
                'Store Transactions' => [
                    'view store transactions', 'create store transactions', 'view store transaction', 'edit store transactions', 'export store transactions',
                ],
                'Store Transactions Approval' => [
                    'view store transactions approval', 'approve store transactions', 'decline store transactions',
                ],
                'Sales/Budget Uploader' => [
                    'view sales budget uploader',
                ],
            ],
            'Inventory' => [
                'Stock Management' => [
                    'view stock management', 'log stock usage', 'add stock quantity', 'view stock management history', 'export stock management', 'export stock management history',
                ],
                'SOH Adjustment' => [
                    'view soh adjustment', 'create soh adjustment', 'approve soh adjustment', 'edit soh adjustment', 'delete soh adjustment', 'export soh adjustment',
                ],
                'Wastage' => [
                    'view wastage record', 'create wastage record', 'edit wastage record', 'delete wastage record', 'export wastage record', 'view cost wastage record',
                    'view wastage approval level 1', 'approve wastage level 1', 'cancel wastage approval level 1', 'edit wastage approval level 1', 'delete wastage approval level 1', 'view total cost in wastage approval level 1',
                    'view wastage approval level 2', 'approve wastage level 2', 'cancel wastage approval level 2', 'edit wastage approval level 2', 'delete wastage approval level 2', 'view total cost in wastage approval level 2',
                ],
                'MEC' => [
                    'perform month end count', 'download month end count template', 'upload month end count transaction', 'edit month end count items', 'view month end count transaction',
                    'view month end count approvals', 'edit month end count approval items', 'approve month end count level 1',
                    'view month end count approvals level 2', 'approve month end count level 2',
                ],
                'Low on Stocks' => [
                    'view low on stocks', 'export low on stocks',
                ],
            ],
            'Bill of Materials' => [
                'BOM List' => [
                    'view bom list', 'view bom', 'create bom', 'edit bom', 'delete bom', 'export bom list',
                    'view POSMasterfile BOM list', 'view POSMasterfile BOM', 'create POSMasterfile BOM', 'edit POSMasterfile BOM', 'delete POSMasterfile BOM', 'import POSMasterfile BOM', 'export POSMasterfile BOM',
                ],
            ],
            'Reports' => [
                'Consolidated SO Report' => [
                    'view consolidated so report', 'export consolidated so report',
                ],
                'Interco Report' => [
                    'view interco report', 'export interco report',
                ],
                'Inventory Movement Report' => [
                    'view inventory movement report', 'export inventory movement report', 'adjust inventory movement variance',
                ],
                'PMIX Report' => [
                    'view pmix report', 'export pmix report',
                ],
                'Wastage Report' => [
                    'view wastage report', 'export wastage report',
                ],
                'Qty Variance / Cost Variance Report' => [
                    'view qty variance cost variance report', 'export qty variance cost variance report',
                ],
                'Actual Cost / COGS Report' => [
                    'view actual cost cogs report', 'export actual cost cogs report',
                ],
                'Delivery Report' => [
                    'view delivery report', 'export delivery report',
                ],
                'Commit Performance' => [
                    'view commit performance report', 'export commit performance report',
                ],
                'Adoption Rate Tracking' => [
                    'view adoption rate tracking report', 'export adoption rate tracking report', 'edit adoption rate tracking remarks',
                ],
                'Top 10 Inventories' => [
                    'view top 10 inventories', 'export top 10 inventories',
                ],
                'Days Inventory Outstanding' => [
                    'view days inventory outstanding', 'export days inventory outstanding',
                ],
                'Days Payable Outstanding' => [
                    'view days payable outstanding', 'export days payable outstanding',
                ],
                'Sales Report' => [
                    'view sales report', 'export sales report',
                ],
                'Inventories Report' => [
                    'view inventories report', 'export inventories report',
                ],
                'Upcoming Inventories' => [
                    'view upcoming inventories', 'export upcoming inventories',
                ],
                'Account Payable' => [
                    'view account payable', 'export account payable',
                ],
                'Cost Of Goods' => [
                    'view cost of goods', 'export cost of goods',
                ],
                'Item Orders Summary' => [
                    'view items order summary', 'export items order summary',
                ],
                'Ice Cream Orders' => [
                    'view ice cream orders', 'export ice cream orders',
                ],
                'Salmon Orders' => [
                    'view salmon orders', 'export salmon orders',
                ],
                'Fruits and Vegetables Orders' => [
                    'view fruits and vegetables orders', 'export fruits and vegetables orders',
                ],
            ],
            'References' => [
                'Categories' => [
                    'view category list', 'create category', 'edit category', 'delete category', 'export category list',
                ],
                'WIP List' => [
                    'view wip list', 'create wip', 'edit wip', 'delete wip', 'export wip list',
                ],
                'Menu Categories' => [
                    'view menu categories', 'create menu category', 'edit menu category', 'delete menu category', 'export menu categories',
                ],
                'UOM Conversions' => [
                    'view uom conversions', 'create uom conversion', 'edit uom conversion', 'delete uom conversion', 'export uom conversions',
                ],
                'Inventory Categories' => [
                    'view inventory categories', 'create inventory category', 'edit inventory category', 'delete inventory category', 'export inventory categories',
                ],
                'Unit of Measurements' => [
                    'view unit of measurements', 'create unit of measurement', 'edit unit of measurement', 'delete unit of measurement', 'export unit of measurements',
                ],
                'Cost Centers' => [
                    'view cost centers', 'create cost center', 'edit cost center', 'delete cost center', 'export cost centers',
                ],
            ],
        ];

        foreach ($permissionStructure as $mainCategoryLabel => $subCategories) {
            $groupedPermissions[$mainCategoryLabel] = [];
            foreach ($subCategories as $subCategoryLabel => $permissionNames) {
                $currentSubCategoryPermissions = [];
                foreach ($permissionNames as $permissionName) {
                    if ($allPermissions->has($permissionName)) {
                        $permission = $allPermissions->get($permissionName);
                        // Store as an object {id: ..., name: ...}
                        $currentSubCategoryPermissions[] = ['id' => $permission->id, 'name' => $permission->name];
                    }
                }
                // Only add sub-category if it has permissions
                if (! empty($currentSubCategoryPermissions)) {
                    $groupedPermissions[$mainCategoryLabel][$subCategoryLabel] = $currentSubCategoryPermissions;
                }
            }
            // If a main category ends up empty after filtering, remove it
            if (empty($groupedPermissions[$mainCategoryLabel])) {
                unset($groupedPermissions[$mainCategoryLabel]);
            }
        }

        return $groupedPermissions;
    }

    public function getRolesList()
    {
        $search = request('search');
        $query = Role::query()->with('permissions');

        if ($search) {
            $query->where('name', 'like', "%$search%");
        }

        return $query->latest()->paginate(10);
    }

    public function deleteRole(Role $role)
    {
        $role->load(['users']);
        if ($role->users->count() > 0) {
            throw new Exception("Can't delete this role because there are users associated with it.");
        }
        $role->delete();
    }
}
