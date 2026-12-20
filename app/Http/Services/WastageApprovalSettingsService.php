<?php

namespace App\Http\Services;

use App\Enums\WastageStatus;
use App\Models\Setting;
use App\Models\Wastage;
use App\Support\EntityContext;

/**
 * Wastage Settings, kept per entity: every stored key ends in `.entity_<id>`.
 *
 * Approval levels and negative stock were one value for every entity until 2026-12-21. That
 * value, stored under the bare key, is still what an entity reads until it saves its own, so
 * making them per entity changed nothing for the entities already running.
 */
class WastageApprovalSettingsService
{
    public const REQUIRED_LEVELS_KEY = 'wastage.approval_required_levels';

    public const ALLOW_NEGATIVE_STOCK_KEY = 'wastage.approval_allow_negative_stock';

    public const ALLOW_OUT_OF_STOCK_KEY = 'wastage.create_allow_out_of_stock';

    /** 0: no approval, saving posts the record. 1: Level 1 is final. 2: Level 1, then Level 2. */
    public const LEVELS = [0, 1, 2];

    public function requiredLevels(?int $entityId = null): int
    {
        $levels = (int) $this->entityValue(self::REQUIRED_LEVELS_KEY, $entityId, 2);

        return in_array($levels, self::LEVELS, true) ? $levels : 2;
    }

    public function setRequiredLevels(int $levels, ?int $entityId = null): void
    {
        if (!in_array($levels, self::LEVELS, true)) {
            throw new \InvalidArgumentException('Wastage approval levels must be 0, 1 or 2.');
        }

        Setting::set($this->entityKey(self::REQUIRED_LEVELS_KEY, $entityId), $levels, 'integer');
    }

    /** Whether approving a wastage may take stock (SOH) below zero. On unless turned off in Wastage Settings. */
    public function allowsNegativeStock(?int $entityId = null): bool
    {
        return (bool) $this->entityValue(self::ALLOW_NEGATIVE_STOCK_KEY, $entityId, true);
    }

    public function setAllowNegativeStock(bool $allow, ?int $entityId = null): void
    {
        Setting::set($this->entityKey(self::ALLOW_NEGATIVE_STOCK_KEY, $entityId), $allow ? 'true' : 'false', 'boolean');
    }

    /**
     * Whether a store may add an item with no stock on hand (SOH) to a wastage record. Off unless
     * switched on in Wastage Settings, and set per entity: TC switched it on while its stores were
     * not yet receiving through the system, which must not open it for every other entity.
     * Approving such a line still follows Negative Stock on Approval.
     */
    public function allowsOutOfStockItems(?int $entityId = null): bool
    {
        return (bool) Setting::get($this->entityKey(self::ALLOW_OUT_OF_STOCK_KEY, $entityId), false);
    }

    public function setAllowOutOfStockItems(bool $allow, ?int $entityId = null): void
    {
        Setting::set($this->entityKey(self::ALLOW_OUT_OF_STOCK_KEY, $entityId), $allow ? 'true' : 'false', 'boolean');
    }

    /** The key an entity's own value is stored under; the bare key when no entity is active. */
    private function entityKey(string $key, ?int $entityId): string
    {
        $entityId ??= app(EntityContext::class)->id();

        return $key . ($entityId ? ".entity_{$entityId}" : '');
    }

    /** The entity's own value, else the one every entity shared before it was per entity, else the default. */
    private function entityValue(string $key, ?int $entityId, mixed $default): mixed
    {
        $entityKey = $this->entityKey($key, $entityId);

        if ($entityKey !== $key && ($value = Setting::get($entityKey)) !== null) {
            return $value;
        }

        return Setting::get($key, $default);
    }

    /** No approval: a record is posted, and its stock deducted, the moment the store saves it. */
    public function postsOnSave(): bool
    {
        return $this->requiredLevels() === 0;
    }

    public function isOneLevelMode(): bool
    {
        return $this->requiredLevels() === 1;
    }

    /**
     * Whether a Level 1 approval is the final one. Also true with approval switched off: a record
     * saved before the switch still waits at Level 1, and nothing waits for a Level 2 after it.
     */
    public function level1IsFinal(): bool
    {
        return $this->requiredLevels() <= 1;
    }

    public function guidanceDefinitions(): array
    {
        $levels = $this->requiredLevels();

        $negativeStock = $this->allowsNegativeStock()
            ? ' Items without enough stock can still be approved after you confirm they will go to negative stock.'
            : ' If stock validation blocks approval, correct the quantity or resolve the stock discrepancy first.';

        return [
            'wastage' => [
                'rule' => match ($levels) {
                    0 => 'Create a wastage record with the actual quantities, reasons and required evidence. Approval is switched off in Wastage Settings, so saving posts the record at once: stock is deducted and the record can no longer be edited.',
                    1 => 'Create a wastage record with the actual quantities, reasons and required evidence. Submit it for Level 1 final approval.',
                    default => 'Create a wastage record with the actual quantities, reasons and required evidence. Submit it for Level 1 review, followed by Level 2 final approval.',
                }.' A store with no wastage that day marks it with No Wastage for the Day instead.',
            ],
            'wastage_1' => [
                'label' => $levels <= 1 ? 'Review wastage Level 1 (final approval)' : 'Review wastage Level 1',
                'rule' => match ($levels) {
                    0 => 'This record was saved before approval was switched off in Wastage Settings. Level 1 is its final approval: approving completes the record and updates inventory. New records are posted when the store saves them.',
                    1 => 'Review quantities and available stock. Level 1 is the final approval under the current Wastage Settings. Approval completes this record and updates inventory.',
                    default => 'Review quantities and available stock. After Level 1 approval, the record goes to Level 2 for final approval.',
                }.$negativeStock,
            ],
            'wastage_2' => [
                'rule' => match ($levels) {
                    0 => 'This record reached Level 2 before the approval setup changed. Complete its Level 2 final review. New records are now posted when the store saves them.',
                    1 => 'This record reached Level 2 before the approval setup changed. Complete its Level 2 final review. New and pending records now finish at Level 1.',
                    default => 'Review the Level 1 approved quantities and complete Level 2 final approval.',
                },
            ],
        ];
    }

    /** Records saved while approval was on that still wait for Level 1. */
    public function hasInFlightLevel1Records(): bool
    {
        return Wastage::where('wastage_status', WastageStatus::PENDING->value)->exists();
    }

    public function hasInFlightLevel2Records(): bool
    {
        return Wastage::where('wastage_status', WastageStatus::APPROVED_LVL1->value)->exists();
    }

    public function shouldShowLevel1(): bool
    {
        return $this->requiredLevels() >= 1 || $this->hasInFlightLevel1Records();
    }

    public function shouldShowLevel2(): bool
    {
        return $this->requiredLevels() === 2 || $this->hasInFlightLevel2Records();
    }

    public function sharedConfig(): array
    {
        $levels = $this->requiredLevels();
        // Only a switched-off approval can leave records behind at Level 1.
        $inFlightLevel1 = $levels === 0 && $this->hasInFlightLevel1Records();
        $inFlightLevel2 = $this->hasInFlightLevel2Records();

        return [
            'required_levels' => $levels,
            'no_approval' => $levels === 0,
            'is_one_level_mode' => $levels === 1,
            'level1_is_final' => $levels <= 1,
            'has_in_flight_level1_records' => $inFlightLevel1,
            'has_in_flight_level2_records' => $inFlightLevel2,
            'show_level1' => $levels >= 1 || $inFlightLevel1,
            'show_level2' => $levels === 2 || $inFlightLevel2,
            'allow_negative_stock' => $this->allowsNegativeStock(),
            'allow_out_of_stock_items' => $this->allowsOutOfStockItems(),
        ];
    }
}
