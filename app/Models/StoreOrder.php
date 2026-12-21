<?php

namespace App\Models;

use App\Enum\OrderStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\BelongsToEntity;
use OwenIt\Auditing\Contracts\Auditable;
use App\Enums\IntercoStatus;

class StoreOrder extends Model implements Auditable
{
    /** @use HasFactory<\Database\Factories\StoreOrderFactory> */
    use HasFactory, \OwenIt\Auditing\Auditable, BelongsToEntity;
    // Ordering -> Store Order
    //NNSSR-00001

    // Ensure relationships are always loaded for JSON serialization
    protected $with = ['sendingStore', 'store_branch', 'encoder'];

    // Append computed attributes to JSON
    protected $appends = [
        'from_store_name',
        'to_store_name'
    ];

    protected $fillable = [
        'encoder_id',
        'supplier_id',
        'store_branch_id',
        'approver_id',
        'commiter_id', // New
        'order_number',
        'order_date',
        'order_status',
        'remarks',
        'variant',
        'approval_action_date',
        'commited_action_date', // New
        'batch_reference',
        // Interco fields
        'interco_number',
        'sending_store_branch_id',
        'interco_reason',
        'interco_status',
        'transfer_date',
        // CPO Orders: the vendor the store bought from, as it was when the order was placed
        'cpo_vendor_id',
        'cpo_vendor_name',
        'cpo_vendor_tin',
        'cpo_vendor_address',
    ];

    protected $casts = [
        // 'order_date' => 'date:F d, Y',
        'order_approved_date' => 'date:F d, Y',
        'approval_action_date' => 'date:F d, Y h:i a',
        'transfer_date' => 'date',
        'interco_status' => IntercoStatus::class,
        'receiving_finalized_at' => 'datetime',
        // Mass Orders Approval levels: how many this order passes (fixed at its first
        // approval) and how many it has passed. Not fillable: written by the approval only.
        'approval_levels' => 'integer',
        'approved_level' => 'integer',
        // The commit cutoff CS is measured against, fixed at the first commit (AutoCommitService).
        // Not fillable, like the levels above.
        'commit_deadline_at' => 'datetime',
        'commit_short_notice' => 'boolean',
    ];

    /**
     * Prepare a date for array / JSON serialization.
     *
     * @param  \DateTimeInterface  $date
     * @return string
     */
    protected function serializeDate(\DateTimeInterface $date)
    {
        return $date->format('Y-m-d H:i:s');
    }

    public function storeOrderItems()
    {
        return $this->hasMany(StoreOrderItem::class);
    }

    
    public function encoder()
    {
        return $this->belongsTo(User::class, 'encoder_id');
    }

    /** Who clicked "Final Receive All", which locked this order's receiving item list. */
    public function receivingFinalizedBy()
    {
        return $this->belongsTo(User::class, 'receiving_finalized_by');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approver_id');
    }

    /** Each Mass Orders Approval level's decision on this order, oldest first. */
    public function approvalSteps()
    {
        return $this->hasMany(StoreOrderApproval::class)->orderBy('id');
    }

    public function commiter()
    {
        return $this->belongsTo(User::class, 'commiter_id');
    }

    public function store_branch()
    {
        return $this->belongsTo(StoreBranch::class);
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    // Interco relationship for sending store
    public function sendingStore()
    {
        return $this->belongsTo(StoreBranch::class, 'sending_store_branch_id');
    }

    public function store_order_items()
    {
        return $this->hasMany(StoreOrderItem::class);
    }

    public function ordered_item_receive_dates()
    {
        return $this->hasManyThrough(OrderedItemReceiveDate::class, StoreOrderItem::class);
    }

    public function delivery_receipts()
    {
        return $this->hasMany(DeliveryReceipt::class);
    }

    public function store_order_remarks()
    {
        return $this->hasMany(StoreOrderRemark::class);
    }

    public function image_attachments()
    {
        return $this->hasMany(ImageAttachment::class);
    }

    public function cpoVendor()
    {
        return $this->belongsTo(CpoVendor::class);
    }

    /** The invoice / receipt files of a CPO order. */
    public function cpoAttachments()
    {
        return $this->hasMany(CpoOrderAttachment::class);
    }

    /**
     * Everything that shows a CPO order's invoice / receipt: the files uploaded as such, and any
     * image it got under Image Attachments, the only upload receiving offered it before.
     */
    public function invoiceFiles(): \Illuminate\Support\Collection
    {
        $files = $this->cpoAttachments()->get()->map(fn (CpoOrderAttachment $file) => [
            'id' => "file-{$file->id}",
            'url' => $file->url,
            'original_name' => $file->original_name,
            'mime_type' => $file->mime_type,
        ]);

        $images = $this->image_attachments()->get()->map(fn (ImageAttachment $image) => [
            'id' => "image-{$image->id}",
            'url' => $image->image_url,
            'original_name' => basename((string) $image->file_path),
            'mime_type' => $image->mime_type,
        ]);

        return collect($files)->concat($images)->values();
    }

    /** Whether this is a CPO order: receiving it needs the vendor's invoice / receipt. */
    public function isCpo(): bool
    {
        return strcasecmp((string) $this->supplier?->supplier_code, Supplier::CPO) === 0;
    }

    /**
     * What makes a store_orders row wait for CS commit, as an EXISTS subquery on its template:
     * a mass order still `approved`, placed since the template's CS Commit Required switch was
     * turned on (Ordering Template Approval). CS's first committed line moves the order to
     * `partial_committed` and releases it. Everything else, older orders included, is received
     * as before, without a commit.
     */
    public static function csCommitWait(): \Closure
    {
        return fn ($suppliers) => $suppliers->selectRaw('1')->from('suppliers')
            ->whereColumn('suppliers.id', 'store_orders.supplier_id')
            ->whereNotNull('suppliers.cs_commit_required_from')
            ->whereColumn('store_orders.created_at', '>=', 'suppliers.cs_commit_required_from')
            ->where('store_orders.order_status', OrderStatus::APPROVED->value)
            ->where('store_orders.variant', 'mass regular');
    }

    public function scopeWaitingForCsCommit(Builder $query): Builder
    {
        return $query->whereExists(self::csCommitWait());
    }

    public function scopeNotWaitingForCsCommit(Builder $query): Builder
    {
        return $query->whereNotExists(self::csCommitWait());
    }

    /**
     * Read from the database, since a page may have loaded the supplier without the switch's
     * column. Inbound Orders neither lists nor receives such an order.
     */
    public function waitsForCsCommit(): bool
    {
        return $this->order_status === OrderStatus::APPROVED->value
            && static::withoutGlobalScopes()->whereKey($this->getKey())->waitingForCsCommit()->exists();
    }

    // Interco-specific methods
    public function isInterco()
    {
        return !is_null($this->interco_number) && !is_null($this->sending_store_branch_id);
    }

    public function getIntercoNumberDisplayAttribute()
    {
        if ($this->isInterco()) {
            return $this->interco_number;
        }
        return null;
    }

    public function getIntercoStatusLabelAttribute()
    {
        return $this->interco_status?->getLabel() ?? 'N/A';
    }

    public function getIntercoStatusColorAttribute()
    {
        return $this->interco_status?->getColor() ?? 'gray';
    }

    public function canBeEditedByUser($user)
    {
        if (!$this->isInterco()) {
            return false;
        }

        return $this->interco_status?->canBeEdited() &&
               ($this->encoder_id === $user->id ||
                $this->store_branch_id === $user->store_branch_id ||
                $user->hasPermissionTo('edit interco requests'));
    }

    public function canBeApprovedByUser($user)
    {
        if (!$this->isInterco()) {
            return false;
        }

        return $this->interco_status?->canBeApproved() &&
               $user->hasPermissionTo('approve interco requests');
    }

    public function canBeCommittedByUser($user)
    {
        if (!$this->isInterco()) {
            return false;
        }

        return $this->interco_status?->canBeCommitted() &&
               $user->hasPermissionTo('commit interco requests');
    }

    public function canBeReceivedByUser($user)
    {
        if (!$this->isInterco()) {
            return false;
        }

        return $this->interco_status?->canBeReceived() &&
               $this->store_branch_id === $user->store_branch_id &&
               $user->hasPermissionTo('receive orders');
    }

    /**
     * Get the from store name attribute for JSON serialization
     */
    public function getFromStoreNameAttribute()
    {
        if (!$this->sendingStore) {
            return 'Unknown Sending Store';
        }

        return $this->sendingStore->name ?:
               $this->sendingStore->branch_name ?:
               $this->sendingStore->brand_name ?:
               'Unknown Sending Store';
    }

    /**
     * Get the to store name attribute for JSON serialization
     */
    public function getToStoreNameAttribute()
    {
        if (!$this->store_branch) {
            return 'Unknown Receiving Store';
        }

        return $this->store_branch->name ?:
               $this->store_branch->branch_name ?:
               'Unknown Receiving Store';
    }

    /**
     * Check if this order has any committed items
     */
    public function hasCommittedItems()
    {
        return $this->store_order_items()->committed()->exists();
    }

    /**
     * Get the count of committed items
     */
    public function getCommittedItemsCount()
    {
        return $this->store_order_items()->committed()->count();
    }

    /**
     * Get the count of total items
     */
    public function getTotalItemsCount()
    {
        return $this->store_order_items()->count();
    }

    /**
     * Check if all items in this order are committed
     */
    public function isFullyCommitted()
    {
        $totalItems = $this->getTotalItemsCount();
        $committedItems = $this->getCommittedItemsCount();

        return $totalItems > 0 && $totalItems === $committedItems;
    }

    /**
     * Check if this order is partially committed (some but not all items)
     */
    public function isPartiallyCommitted()
    {
        $totalItems = $this->getTotalItemsCount();
        $committedItems = $this->getCommittedItemsCount();

        return $totalItems > 0 && $committedItems > 0 && $committedItems < $totalItems;
    }

    /**
     * Get items that can be committed by the given user based on permissions
     */
    public function getCommittableItemsByUser($user)
    {
        if (!$user) {
            return collect();
        }

        return $this->store_order_items->filter(function ($item) use ($user) {
            return $item->canBeCommittedBy($user);
        });
    }

    /**
     * Get items that are already committed by the given user
     */
    public function getItemsCommittedByUser($user)
    {
        if (!$user) {
            return collect();
        }

        return $this->store_order_items->filter(function ($item) use ($user) {
            return $item->isCommittedBy($user->id);
        });
    }

    /**
     * Get items that are committed by other users
     */
    public function getItemsCommittedByOthers($user)
    {
        if (!$user) {
            return collect();
        }

        return $this->store_order_items->filter(function ($item) use ($user) {
            return $item->committed_by && $item->committed_by !== $user->id;
        });
    }

    /**
     * Get items that are not yet committed by anyone
     */
    public function getUncommittedItems()
    {
        return $this->store_order_items->filter(function ($item) {
            return ! $item->isCommitted();
        });
    }

    /**
     * Update order status based on commit status of items
     */
    public function updateOrderStatusBasedOnCommits()
    {
        $totalItems = $this->getTotalItemsCount();
        $committedItems = $this->getCommittedItemsCount();

        \Illuminate\Support\Facades\Log::info('StoreOrder - updateOrderStatusBasedOnCommits', [
            'order_id' => $this->id,
            'totalItems' => $totalItems,
            'committedItems' => $committedItems,
            'isFullyCommitted' => $totalItems > 0 && $totalItems === $committedItems,
            'isPartiallyCommitted' => $totalItems > 0 && $committedItems > 0 && $committedItems < $totalItems
        ]);

        if ($this->isFullyCommitted()) {
            $this->order_status = \App\Enum\OrderStatus::COMMITTED->value;
        } elseif ($this->isPartiallyCommitted()) {
            $this->order_status = \App\Enum\OrderStatus::PARTIAL_COMMITTED->value;
        }

        $this->save();
    }
}
