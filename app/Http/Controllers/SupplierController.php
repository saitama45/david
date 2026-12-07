<?php

namespace App\Http\Controllers;

use App\Exports\SuppliersExport;
use App\Models\Supplier;
use App\Support\EntityContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

class SupplierController extends Controller
{
    public function index()
    {
        $search = request('search');
        $query = Supplier::query();

        if ($search)
            $query->where('name', 'like', "%$search%");

        $suppliers = $query->latest()->paginate(10)->withQueryString();
        return Inertia::render('Supplier/Index', [
            'data' => $suppliers,
            'filters' => request()->only(['search'])
        ]);
    }

    public function edit($id)
    {
        $supplier = Supplier::findOrFail($id);
        return Inertia::render('Supplier/Edit', [
            'supplier' => $supplier
        ]);
    }

    public function export(Request $request)
    {
        $search = $request->input('search');

        return Excel::download(
            new SuppliersExport($search),
            'suppliers-' . now()->format('Y-m-d') . '.xlsx'
        );
    }

    public function destroy($id)
    {
        $category = Supplier::with('store_orders')->findOrFail($id);

        if ($category->store_orders->count() > 0) {
            return back()->withErrors([
                'message' => "Can't delete this supplier because there are data associated with it."
            ]);
        }

        $category->delete();
        return to_route('suppliers.index');
    }

    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'name' => ['required', $this->uniqueInEntity('name', $id)],
            'supplier_code' => ['required', $this->uniqueInEntity('supplier_code', $id)],
            'remarks' => ['nullable'],
            'is_active' => ['required', 'boolean'] // Added validation for is_active
        ], $this->uniqueMessages());
        $supplier = Supplier::findOrFail($id);

        DB::transaction(function () use ($supplier, $validated) {
            $oldCode = $supplier->supplier_code;
            // Users assigned to it follow through the assignment's key (on update cascade).
            $supplier->update($validated);

            if ($supplier->supplier_code !== $oldCode) {
                $this->carryCodeChange($supplier, $oldCode);
            }
        });

        return redirect()->route('suppliers.index');
    }

    /**
     * The template's setup in its own entity is filed under its code: the stores' delivery days,
     * its Supplier Items and its ordering cutoff. They move to the new code with it, so a renamed
     * template keeps its stores and items. Another entity's template of the old code is untouched.
     */
    private function carryCodeChange(Supplier $supplier, string $oldCode): void
    {
        $entityId = $supplier->entity_id;
        $newCode = $supplier->supplier_code;

        DB::table('d_t_s_delivery_schedules')
            ->where('variant', $oldCode)
            ->whereIn('store_branch_id', DB::table('store_branches')->where('entity_id', $entityId)->select('id'))
            ->update(['variant' => $newCode, 'updated_at' => now()]);

        DB::table('supplier_items')
            ->where('entity_id', $entityId)
            ->where('SupplierCode', $oldCode)
            ->update(['SupplierCode' => $newCode, 'updated_at' => now()]);

        DB::table('orders_cutoff')
            ->where('entity_id', $entityId)
            ->where('ordering_template', $oldCode)
            ->update(['ordering_template' => $newCode, 'updated_at' => now()]);
    }

    public function create()
    {
        return Inertia::render('Supplier/Create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', $this->uniqueInEntity('name')],
            'supplier_code' => ['required', $this->uniqueInEntity('supplier_code')],
            'remarks' => ['nullable']
        ], $this->uniqueMessages());

        Supplier::create($validated);
        return redirect()->route('suppliers.index');
    }

    /** A name or code is used once per entity: TC may have its own CPO beside Nono's. */
    private function uniqueInEntity(string $column, $ignoreId = null)
    {
        return Rule::unique('suppliers', $column)
            ->where('entity_id', app(EntityContext::class)->id())
            ->ignore($ignoreId);
    }

    private function uniqueMessages(): array
    {
        return [
            'name.unique' => 'Another supplier in this entity already has this name.',
            'supplier_code.unique' => 'Another supplier in this entity already has this supplier code.',
        ];
    }

    public function show(Supplier $supplier)
    {
        // This method receives a Supplier model instance via route model binding
        // and returns it as JSON.
        return response()->json($supplier);
    }
}
