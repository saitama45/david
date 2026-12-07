<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * An ordering template assigned to a user (Users > Assigned Suppliers), per entity: a code such
 * as CPO can exist in several entities, and each one is assigned on its own.
 */
class UserSupplier extends Pivot
{
    protected $table = 'user_suppliers';

    protected static function booted(): void
    {
        // In a request the relation stamps the active entity. Without one (console, tests) the
        // code's own supplier gives it, the oldest first if several entities share the code.
        static::creating(function (UserSupplier $pivot) {
            if ($pivot->entity_id === null && $pivot->supplier_code !== null) {
                $pivot->entity_id = Supplier::where('supplier_code', $pivot->supplier_code)
                    ->orderBy('id')
                    ->value('entity_id');
            }
        });
    }
}
