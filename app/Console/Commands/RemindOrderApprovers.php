<?php

namespace App\Console\Commands;

use App\Http\Services\OrderApprovalReminderService;
use Illuminate\Console\Command;

/**
 * Sends the "orders waiting for your approval" emails at the times set in Email Notifications.
 * Run every two minutes beside orders:auto-commit; each time of day is sent once.
 */
class RemindOrderApprovers extends Command
{
    protected $signature = 'orders:remind-approvers';

    protected $description = 'Email approvers the mass orders still waiting for their approval close to the delivery date';

    public function handle(OrderApprovalReminderService $reminders): int
    {
        if (($sent = $reminders->run()) > 0) {
            $this->info('['.now()->toDateTimeString()."] {$sent} approval reminder email(s) sent.");
        }

        return self::SUCCESS;
    }
}
