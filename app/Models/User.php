<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\HasApiTokens;
use OwenIt\Auditing\Contracts\Auditable;
use Spatie\Permission\Traits\HasRoles;
use OwenIt\Auditing\Models\Audit;

class User extends Authenticatable implements Auditable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, HasRoles, SoftDeletes, \OwenIt\Auditing\Auditable;


    protected $fillable = [
        'first_name',
        'middle_name',
        'last_name',
        'phone_number',
        'email',
        'password',
        'remarks',
        'is_active',
        'last_entity_id',
    ];

    protected $append = ['full_name'];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Made inactive in Users > Edit > Status: cannot log in, and is signed out on the next request.
     * Only a stored false counts; a user object built without the column (the database default
     * is active) is not inactive.
     */
    public function isInactive(): bool
    {
        $active = $this->getAttribute('is_active');

        return $active !== null && ! filter_var($active, FILTER_VALIDATE_BOOLEAN);
    }


    public function templates()
    {
        return $this->hasMany(Template::class);
    }

    public function store_orders()
    {
        return $this->hasMany(StoreOrder::class, 'encoder_id');
    }

    public function usage_records()
    {
        return $this->hasMany(UsageRecord::class, 'encoder_id');
    }

    public function store_order_remarks()
    {
        return $this->hasMany(StoreOrderRemark::class);
    }


    public function ordered_item_received_date()
    {
        return $this->hasMany(OrderedItemReceiveDate::class);
    }

    public function store_branches()
    {
        return $this->belongsToMany(
            StoreBranch::class,
            'user_assigned_store_branches',
            'user_id',
            'store_branch_id'
        );
    }

    /**
     * Entities this user may access, derived from their roles
     * (an entity is accessible if any of the user's roles is granted it).
     */
    public function accessibleEntities(): \Illuminate\Database\Eloquent\Builder
    {
        $roleIds = $this->roles()->pluck('roles.id');

        return Entity::query()->whereHas('roles', function ($q) use ($roleIds) {
            $q->whereIn('roles.id', $roleIds);
        });
    }

    public function last_entity()
    {
        return $this->belongsTo(Entity::class, 'last_entity_id');
    }

    /**
     * The ordering templates assigned to the user in the active entity. A code can exist in
     * several entities, so the assignment carries its entity: reads see this entity's only, and
     * sync / detach on the Users page never touch another entity's templates.
     */
    public function suppliers()
    {
        $relation = $this->belongsToMany(
            Supplier::class,
            'user_suppliers',
            'user_id',
            'supplier_code',
            'id',
            'supplier_code'
        )->using(UserSupplier::class)->withTimestamps();

        $entityId = app(\App\Support\EntityContext::class)->id();

        return $entityId === null ? $relation : $relation->withPivotValue('entity_id', $entityId);
    }

    public function user_roles()
    {
        return $this->hasMany(UserRole::class);
    }

    public function scopeRolesAndAssignedBranches(Builder $query)
    {
        $user = $query->with(['roles', 'store_branches'])->findOrFail(Auth::id());

        $isAdmin = $user->roles->contains('name', 'admin');
        $assignedBranches = $user->store_branches->pluck('id')->toArray();
        return [
            'isAdmin' => $isAdmin,
            'assignedBranches' => $assignedBranches,
            'user' => $user
        ];
    }

    public function scopeUsersOption(Builder $query)
    {
        return $query->select(['id', 'first_name', 'last_name'])->get()->pluck('full_name', 'id');
    }

    public function getFullNameAttribute()
    {
        return $this->first_name . " " . $this->last_name;
    }

    public function auditEvent($event)
    {
        Audit::create([
            'user_type' => self::class,
            'user_id' => Auth::id(),
            'auditable_type' => self::class,
            'auditable_id'  => $this->id,
            'event'         => $event,
            'url'           => request()->fullUrl(),
            'ip_address'    => request()->ip(),
            'user_agent'    => request()->userAgent(),
            'created_at'    => now(),
        ]);
    }

    public function scopeUserWithRolesAndBranches(Builder $query, $id)
    {
        return $query->with(['roles', 'store_branches'])->find($id);
    }
}