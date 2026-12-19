<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEntity;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use OwenIt\Auditing\Contracts\Auditable;
use App\Traits\HasSelections; // Import the trait
use Illuminate\Database\Eloquent\Builder; // Import Builder

class POSMasterfile extends Model implements Auditable
{
    use HasFactory, \OwenIt\Auditing\Auditable, HasSelections, BelongsToEntity; // Add HasSelections trait
    
    protected $table = 'pos_masterfiles';

    protected $fillable = [
        'POSCode',
        'POSDescription',
        'POSName',
        'Category',
        'SubCategory',
        'UOM',
        'SRP',
        'DeliveryPrice',
        'TableVibePrice',
        'is_active'
    ];

    protected $casts = [
        'SRP' => 'decimal:4', // Cast to decimal with 4 decimal places
        'DeliveryPrice' => 'decimal:4', // Cast to decimal with 4 decimal places
        'TableVibePrice' => 'decimal:4', // Cast to decimal with 4 decimal places
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    // Ensure 'id' is used as the unique key for upsert
    protected $primaryKey = 'id';
    public $incrementing = true; // Assuming id is not auto-incrementing

    /** The Category of an item a store prepares itself (a mix, a sauce) rather than sells. */
    public const SUB_PREP_CATEGORY = 'SUB-PREP';

    /** What a wasted POS item is called on a wastage line and in the reports. */
    public const SUB_PREP_LABEL = 'Sub-Prep';

    public const FINISHED_GOOD_LABEL = 'Finished Good';

    /** The unit a finished good with no UOM is wasted by: one order of it, as its BOM is written. */
    public const ORDER_UNIT = 'Order';

    /** A Sub-Prep can be wasted as itself; its BOM says which raw materials that used up. */
    public function isSubPrep(): bool
    {
        return self::isSubPrepCategory($this->Category);
    }

    public static function isSubPrepCategory(?string $category): bool
    {
        return strtoupper(trim((string) $category)) === self::SUB_PREP_CATEGORY;
    }

    /**
     * A POS item is wasted as itself as a Sub-Prep or - any other product, something the store
     * sells - a Finished Good. Either way its BOM says which raw materials that used up.
     */
    public function wastageType(): string
    {
        return self::wastageTypeOf($this->Category);
    }

    public static function wastageTypeOf(?string $category): string
    {
        return self::isSubPrepCategory($category) ? self::SUB_PREP_LABEL : self::FINISHED_GOOD_LABEL;
    }

    /** wastageTypeOf() in SQL, for a query that words a line by its POS item's Category. */
    public static function wastageTypeSql(string $categoryColumn): string
    {
        return "CASE WHEN UPPER(LTRIM(RTRIM(COALESCE({$categoryColumn}, '')))) = '" . self::SUB_PREP_CATEGORY . "' "
            . "THEN '" . self::SUB_PREP_LABEL . "' ELSE '" . self::FINISHED_GOOD_LABEL . "' END";
    }

    /**
     * The unit its wastage is filed in: its UOM. A finished good usually has none, and is
     * wasted by the Order; a Sub-Prep without one cannot be wasted at all.
     */
    public function wastageUnit(): string
    {
        return self::wastageUnitOf($this->Category, $this->UOM);
    }

    public static function wastageUnitOf(?string $category, ?string $uom): string
    {
        $unit = trim((string) $uom);

        return $unit !== '' || self::isSubPrepCategory($category) ? $unit : self::ORDER_UNIT;
    }

    /**
     * Get the POSMasterfileBOM entries (ingredients) for this POS item.
     */
    public function posMasterfileBOMs()
    {
        return $this->hasMany(POSMasterfileBOM::class, 'POSCode', 'POSCode');
    }

    /**
     * Scope a query to return options for select dropdowns.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @return \Illuminate\Support\Collection
     */
    public function scopeOptions(Builder $query)
    {
        // Filter by is_active if available
        // Assuming pos_masterfiles table has an 'is_active' column.
        // If not, remove this line or adjust to your schema.
        $baseQuery = $query->where('is_active', true); 

        $options = $baseQuery->get()->map(function ($item) {
            return [
                'label' => $item->POSDescription . ' (' . $item->POSCode . ')', // Using POSDescription and POSCode for label
                'value' => $item->id, // Use 'id' as the value, as it's the foreign key in StoreTransactionItem
            ];
        });

        // No 'All' option needed here as this is for selecting individual menu items for a transaction item.
        return $options;
    }
}
