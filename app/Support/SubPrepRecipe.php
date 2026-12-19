<?php

namespace App\Support;

use App\Models\POSMasterfile;
use App\Models\POSMasterfileBOM;
use App\Models\SAPMasterfile;
use Illuminate\Support\Collection;

/**
 * What one unit of a POS item wasted as itself - a Sub-Prep, or a finished good - uses of
 * each raw material.
 *
 * The BOM is read the way a sale reads it (StoreTransactionReceiptProcessor): its BOM Qty
 * is for one unit of the POS item, so 5 ml of a mix whose BOM has 100 Gm of sugar used
 * 500 Gm of sugar, and 2 orders of a drink use twice its BOM. A BOM line naming a Sub-Prep
 * (a prep mix, which holds no stock) stands for the raw materials on that mix's own BOM.
 */
final class SubPrepRecipe
{
    /**
     * One entry per raw material + BOM unit, repeated lines added up:
     *   item_code, item_description, bom_qty, bom_uom - as the BOM spells them
     *   cost       - the BOM cost of that quantity: the line's Total Cost, or BOM Qty x Unit
     *                Cost where the BOM gives no total
     *   stock_row  - the SAP row the item's stock lives on; null when SAP has no such item or unit
     *   stock_unit - the unit of that row
     *   factor     - stock units per one BOM unit; null when the BOM unit does not convert
     *   sub_prep_code, sub_prep_description - the prep mix on the BOM the raw material came
     *                through; null for a line of the BOM itself
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function ingredients(POSMasterfile $posItem): Collection
    {
        return self::forItems([$posItem])->first();
    }

    /**
     * ingredients() of several POS items at once, under the keys they were given by: the
     * search lists ten products, and reads their BOMs and SAP rows in one go.
     *
     * @param  iterable<int|string, POSMasterfile>  $posItems
     * @return Collection<int|string, Collection<int, array<string, mixed>>>
     */
    public static function forItems(iterable $posItems): Collection
    {
        $posItems = collect($posItems);
        $uses = [];
        $stockUnits = [];

        // The entity is the item's own, so a job with no entity bound reads the same BOM.
        foreach ($posItems->groupBy(fn (POSMasterfile $posItem) => self::entityKey($posItem), true) as $entityKey => $group) {
            $entityId = $entityKey === '' ? null : (int) $entityKey;
            $ofEntity = fn ($query) => $entityId === null ? $query : $query->withoutEntityScope()->where('entity_id', $entityId);

            $codes = $group->map(fn (POSMasterfile $posItem) => trim((string) $posItem->POSCode))->filter()->unique()->values()->all();
            $bom = $codes === [] ? collect() : $ofEntity(POSMasterfileBOM::query()->whereIn('POSCode', $codes)->orderBy('id'))->get()
                // A negative BOM Qty is kept: wasting the item adds that raw material back, as a sale would.
                ->filter(fn ($line) => (float) $line->BOMQty != 0)
                ->groupBy(fn ($line) => self::key($line->POSCode));
            $subPreps = $bom->isEmpty() ? null : SubPrepBreakdown::forEntities([$entityId]);

            foreach ($group as $index => $posItem) {
                $uses[$index] = self::uses($posItem, $bom->get(self::key($posItem->POSCode), collect()), $subPreps, $entityId);
            }

            $itemCodes = collect($uses)->only($group->keys()->all())->flatten(1)->pluck('item_code')
                ->map(fn ($code) => trim((string) $code))->filter()->unique()->values()->all();
            $sapRows = $itemCodes === [] ? collect() : $ofEntity(SAPMasterfile::query()->whereIn('ItemCode', $itemCodes)->orderBy('id'))->get()
                ->groupBy(fn ($row) => self::key($row->ItemCode));

            foreach ($itemCodes as $itemCode) {
                $stockUnits[$entityKey.'|'.self::key($itemCode)] = ItemStockUnit::fromRows($sapRows->get(self::key($itemCode), collect()));
            }
        }

        return $posItems->map(function (POSMasterfile $posItem, $index) use ($uses, $stockUnits) {
            return collect($uses[$index])
                ->groupBy(fn (array $use) => self::key($use['item_code']) . '|' . self::key($use['unit']) . '|' . self::key($use['sub_prep_code']))
                ->map(function (Collection $same) use ($posItem, $stockUnits) {
                    $first = $same->first();
                    /** @var ItemStockUnit $stockUnit */
                    $stockUnit = $stockUnits[self::entityKey($posItem) . '|' . self::key($first['item_code'])];
                    // A mix in a unit its own SAP rows do not convert cannot be deducted at all.
                    $converts = $same->every(fn (array $use) => $use['converts']);

                    return [
                        'item_code' => $first['item_code'],
                        'item_description' => $first['item_description'],
                        'bom_qty' => (float) $same->sum('qty'),
                        'bom_uom' => $first['unit'],
                        'cost' => (float) $same->sum('cost'),
                        'stock_row' => $converts ? $stockUnit->stockRowFor($first['unit']) : null,
                        'stock_unit' => $stockUnit->unitFor($first['unit']),
                        'factor' => $converts ? $stockUnit->factor($first['unit']) : null,
                        'sub_prep_code' => $first['sub_prep_code'],
                        'sub_prep_description' => $first['sub_prep_description'],
                    ];
                })
                ->values();
        });
    }

    /**
     * What one unit of the POS item costs, never its SRP, a selling price.
     *
     * A Sub-Prep: the Cost of its line on the Supplier Items list, under its POS Code and the
     * unit its wastage is filed in. Priced only in another unit SAP links to that one (a Batch
     * of 200 Ml), the cost is converted; priced nowhere, it is 0.
     *
     * A finished good is on no supplier's list: it costs what its raw materials do, the total
     * of its BOM (the Total Cost of every line).
     *
     * @param  Collection<int, array<string, mixed>>|null  $ingredients  its ingredients(), when already read
     */
    public static function unitCost(POSMasterfile $posItem, ?Collection $ingredients = null): float
    {
        if (! $posItem->isSubPrep()) {
            return round((float) ($ingredients ?? self::ingredients($posItem))->sum('cost'), 4);
        }

        $entityId = $posItem->entity_id !== null ? (int) $posItem->entity_id : null;

        return SupplierUnitCost::forItems([$posItem->POSCode])
            ->find($posItem->POSCode, ItemStockUnit::forItem($posItem->POSCode, $entityId), $posItem->UOM) ?? 0.0;
    }

    /**
     * The BOM lines of one POS item as what they use: the line itself, or - a line naming a
     * prep mix - the raw materials of that mix for the line's quantity, as a sale posts them.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function uses(POSMasterfile $posItem, Collection $bom, ?SubPrepBreakdown $subPreps, ?int $entityId): array
    {
        $uses = [];

        foreach ($bom as $line) {
            $itemCode = trim((string) $line->ItemCode);
            $unit = trim((string) $line->BOMUOM);
            $qty = (float) $line->BOMQty;
            // The line's own Total Cost is what it costs. A BOM may give its Unit Cost per recipe
            // unit (a gram) beside a BOM Qty in another (0.15 LIT), so the two are multiplied
            // only where the total is blank. A line that gives the item back costs it back.
            $total = (float) $line->TotalCost;
            $own = [
                'item_code' => $itemCode, 'item_description' => $line->ItemDescription, 'unit' => $unit, 'qty' => $qty,
                'cost' => $total != 0.0 ? abs($total) * ($qty < 0 ? -1 : 1) : $qty * (float) $line->UnitCost,
                'sub_prep_code' => null, 'sub_prep_description' => null, 'converts' => true,
            ];

            // Its own code on its own BOM is not a mix inside it.
            if ($subPreps === null || self::key($itemCode) === self::key($posItem->POSCode) || ! $subPreps->isSubPrep($entityId, $itemCode)) {
                $uses[] = $own;

                continue;
            }

            $inner = $subPreps->breakDown($entityId, $itemCode, $unit, $qty);

            if ($inner === null) {
                $uses[] = ['converts' => false] + $own;

                continue;
            }

            foreach ($inner as $part) {
                $uses[] = [
                    'item_code' => trim((string) $part['item_code']), 'item_description' => $part['item_description'],
                    'unit' => trim((string) $part['unit']), 'qty' => (float) $part['qty'],
                    'cost' => (float) $part['qty'] * (float) $part['unit_cost'],
                    'sub_prep_code' => $part['sub_prep_code'], 'sub_prep_description' => $part['sub_prep_description'], 'converts' => true,
                ];
            }
        }

        return $uses;
    }

    private static function entityKey(POSMasterfile $posItem): string
    {
        return $posItem->entity_id !== null ? (string) (int) $posItem->entity_id : '';
    }

    private static function key(?string $value): string
    {
        return strtoupper(trim((string) $value));
    }
}
