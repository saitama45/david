<?php

namespace App\Http\Services;

use App\Models\MonthEndCountSetting;
use App\Support\EntityContext;
use Illuminate\Support\Carbon;

/**
 * Resolves and applies the per-entity Month End Count business rules.
 *
 * All date math runs in the Asia/Manila timezone to match the rest of the
 * Month End Count flow. A "business" unit skips weekends while counting; a
 * "calendar" unit counts raw days.
 */
class MonthEndCountSettingsService
{
    public const TZ = 'Asia/Manila';

    /** 0: the store's submit posts the count. 1: Level 1 is final. 2: Level 1, then Level 2. */
    public const APPROVAL_LEVELS = [0, 1, 2];

    /**
     * Effective settings for the active entity (DB row merged over defaults).
     */
    public function current(): array
    {
        $entityId = app(EntityContext::class)->id();

        return $this->forEntity($entityId);
    }

    /**
     * Effective settings for a specific entity. Falls back to defaults when no
     * row exists (or when there is no active entity).
     */
    public function forEntity(?int $entityId): array
    {
        $defaults = MonthEndCountSetting::defaults();

        if (! $entityId) {
            return $defaults;
        }

        $row = MonthEndCountSetting::where('entity_id', $entityId)->first();

        if (! $row) {
            return $defaults;
        }

        return array_merge($defaults, [
            'download_lead_days' => $row->download_lead_days,
            'download_lead_unit' => $row->download_lead_unit,
            'block_on_weekends' => $row->block_on_weekends,
            'upload_start_days' => $row->upload_start_days,
            'upload_start_unit' => $row->upload_start_unit,
            'upload_cutoff_enabled' => $row->upload_cutoff_enabled,
            'upload_cutoff_days' => $row->upload_cutoff_days,
            'upload_cutoff_unit' => $row->upload_cutoff_unit,
            'upload_cutoff_time' => $row->upload_cutoff_time
                ? Carbon::parse($row->upload_cutoff_time)->format('H:i:s')
                : $defaults['upload_cutoff_time'],
            'incident_report_required' => (bool) ($row->incident_report_required ?? $defaults['incident_report_required']),
            'approval_levels' => in_array((int) ($row->approval_levels ?? -1), self::APPROVAL_LEVELS, true)
                ? (int) $row->approval_levels
                : $defaults['approval_levels'],
        ]);
    }

    /**
     * How many approvals an entity's count passes before it is posted to stock (0, 1 or 2).
     * Ask it with the store's entity where one is at hand: a count is posted by its store's rule.
     */
    public function approvalLevels(?int $entityId = null): int
    {
        return $entityId ? $this->forEntity($entityId)['approval_levels'] : $this->current()['approval_levels'];
    }

    /**
     * What the sidebar and the guidance panel need: the levels, and whether each approval page
     * still has something to show. A count submitted before the levels were lowered stays with
     * the level it waits at, so that page stays while such a count exists.
     */
    public function approvalConfig(): array
    {
        $levels = $this->approvalLevels();
        $waiting = fn (string $status) => \App\Models\MonthEndCountItem::where('status', $status)->exists();

        return [
            'required_levels' => $levels,
            'show_level1' => $levels >= 1 || $waiting('pending_level1_approval'),
            'show_level2' => $levels === 2 || $waiting('level1_approved'),
        ];
    }

    /**
     * The guidance panel's wording for the count's steps under the entity's approval levels.
     * Two levels is the wording in config/workflow_guidance.php, so nothing is replaced then.
     */
    public function guidanceDefinitions(): array
    {
        return match ($this->approvalLevels()) {
            0 => [
                'mec' => ['label' => 'Upload and submit month end count', 'rule' => 'Download the branch template, enter the physical count, upload, then review and submit. Uploading alone does not submit the count. Approval is switched off in the Month End Count configuration, so submitting posts the count: stock is set to what was counted and the dates of the period close. The displayed opening date, cutoff and any branch reopening determine when uploads are allowed.'],
                'mec_review' => ['label' => 'Review count and submit', 'rule' => 'The count is uploaded but has not yet been submitted. Review the quantities carefully, then submit. No approval follows: submitting posts the count to stock and it can no longer be changed.'],
                'mec_1' => ['label' => 'Review month end count Level 1 (final approval)', 'rule' => 'This count was submitted before approval was switched off. Level 1 is its final approval: approving posts the count to stock. New counts are posted when the store submits them.'],
                'mec_2' => ['rule' => 'This count reached Level 2 before the approval setup changed. Complete its Level 2 final approval. New counts are posted when the store submits them.'],
            ],
            1 => [
                'mec_review' => ['rule' => 'The count is uploaded but has not yet been submitted. Review the quantities and submit for Level 1 final approval.'],
                'mec_1' => ['label' => 'Review month end count Level 1 (final approval)', 'rule' => 'Review the submitted branch quantities. Level 1 is the final approval under the current Month End Count configuration: approving posts the count to stock.'],
                'mec_2' => ['rule' => 'This count reached Level 2 before the approval setup changed. Complete its Level 2 final approval. New and pending counts now finish at Level 1.'],
            ],
            default => [],
        };
    }

    /**
     * Add or subtract a number of days from a date, optionally skipping
     * weekends ("business" unit).
     */
    public function shiftDays(Carbon $date, int $days, string $unit, bool $forward): Carbon
    {
        $result = $date->copy();

        if ($unit === 'business') {
            $remaining = $days;
            while ($remaining > 0) {
                $forward ? $result->addDay() : $result->subDay();
                if (! $result->isWeekend()) {
                    $remaining--;
                }
            }

            return $result;
        }

        return $forward ? $result->addDays($days) : $result->subDays($days);
    }

    /**
     * First date the download is available for a schedule.
     */
    public function downloadStart(Carbon $calculatedDate, array $settings): Carbon
    {
        return $this->shiftDays(
            $calculatedDate->copy()->startOfDay(),
            (int) $settings['download_lead_days'],
            $settings['download_lead_unit'],
            false
        );
    }

    /**
     * Whether the template download is open today for the given schedule.
     */
    public function isDownloadOpen(Carbon $today, Carbon $calculatedDate, array $settings): bool
    {
        if ($settings['block_on_weekends'] && $today->isWeekend()) {
            return false;
        }

        $start = $this->downloadStart($calculatedDate, $settings)->startOfDay();
        $end = $calculatedDate->copy()->endOfDay();

        return $today->betweenIncluded($start, $end);
    }

    /**
     * First date the upload is allowed for a schedule (start of that day).
     */
    public function uploadStart(Carbon $calculatedDate, array $settings): Carbon
    {
        return $this->shiftDays(
            $calculatedDate->copy()->startOfDay(),
            (int) $settings['upload_start_days'],
            $settings['upload_start_unit'],
            true
        )->startOfDay();
    }

    /**
     * Upload cutoff datetime for a schedule, or null when disabled (open-ended).
     */
    public function uploadCutoff(Carbon $calculatedDate, array $settings): ?Carbon
    {
        if (! $settings['upload_cutoff_enabled'] || is_null($settings['upload_cutoff_days'])) {
            return null;
        }

        $date = $this->shiftDays(
            $calculatedDate->copy()->startOfDay(),
            (int) $settings['upload_cutoff_days'],
            $settings['upload_cutoff_unit'],
            true
        );

        [$h, $m, $s] = array_pad(explode(':', $settings['upload_cutoff_time']), 3, 0);

        return $date->setTime((int) $h, (int) $m, (int) $s);
    }

    /**
     * Whether uploading is currently open for the given schedule.
     */
    public function isUploadOpen(Carbon $now, Carbon $calculatedDate, array $settings): bool
    {
        if ($now->lt($this->uploadStart($calculatedDate, $settings))) {
            return false;
        }

        $cutoff = $this->uploadCutoff($calculatedDate, $settings);

        return is_null($cutoff) || $now->lte($cutoff);
    }

    /**
     * Whether a specific branch may upload right now — either the normal window
     * is open, or support granted that branch a reopen that has not expired.
     */
    public function isUploadOpenForBranch(Carbon $now, Carbon $calculatedDate, array $settings, ?Carbon $reopenedUntil): bool
    {
        if ($this->isUploadOpen($now, $calculatedDate, $settings)) {
            return true;
        }

        return $reopenedUntil !== null && $now->lte($reopenedUntil);
    }

    /**
     * Human-readable phrase for a day offset, e.g. "5 calendar days" or
     * "1 working day". Used to explain the rules on screen.
     */
    public function describeOffset(int $days, string $unit): string
    {
        $noun = $unit === 'business' ? 'working day' : 'calendar day';

        if ($days === 0) {
            return 'the same day';
        }

        return $days.' '.$noun.($days === 1 ? '' : 's');
    }

    /**
     * Plain-language summary of the upload rules, built from the entity's own
     * settings so the on-screen explanation can never drift from the rules
     * actually being enforced.
     */
    public function describeUploadRule(array $settings): string
    {
        $start = (int) $settings['upload_start_days'] === 0
            ? 'Uploading opens on the count date'
            : 'Uploading opens '.$this->describeOffset((int) $settings['upload_start_days'], $settings['upload_start_unit']).' after the count date';

        if (! $settings['upload_cutoff_enabled'] || is_null($settings['upload_cutoff_days'])) {
            return $start.' and stays open until the count is approved.';
        }

        $time = Carbon::parse($settings['upload_cutoff_time'])->format('g:i A');

        return $start.' and closes '
            .$this->describeOffset((int) $settings['upload_cutoff_days'], $settings['upload_cutoff_unit'])
            .' after it, at '.$time.'.';
    }
}
