<?php

namespace App\Mail;

use App\Http\Services\MassOrderApprovalLevelService;
use App\Models\Entity;
use App\Models\StoreOrder;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

/**
 * Tells an approver which mass orders are still waiting for them close to the delivery date, since
 * an order that is not approved is not delivered. Sent from the no-reply notification mailbox.
 */
class OrderApprovalReminderMail extends Mailable
{
    /** @var list<array{delivery: string, days: string, urgent: bool, store: string, template: string, order_number: string, level: string}> */
    public array $rows;

    /**
     * @param  Collection<int, StoreOrder>  $orders  the orders this approver can approve now
     */
    public function __construct(public User $approver, Collection $orders, public Entity $entity)
    {
        $levels = app(MassOrderApprovalLevelService::class);
        $today = Carbon::today('Asia/Manila');

        $this->rows = $orders->map(function (StoreOrder $order) use ($levels, $today) {
            $delivery = Carbon::parse(Carbon::parse($order->order_date)->toDateString(), 'Asia/Manila');
            $days = (int) $today->diffInDays($delivery);

            return [
                'delivery' => $delivery->format('D, M j, Y'),
                'days' => match ($days) {
                    0 => 'Today',
                    1 => 'Tomorrow',
                    default => "In {$days} days",
                },
                'urgent' => $days <= 1,
                'store' => (string) $order->store_branch?->name,
                'template' => (string) ($order->supplier?->name ?: $order->supplier?->supplier_code),
                'order_number' => (string) $order->order_number,
                'level' => 'Level '.$levels->decisionLevel($order).' of '.$levels->requiredLevels($order),
            ];
        })->values()->all();
    }

    public function envelope(): Envelope
    {
        $count = count($this->rows);

        return new Envelope(
            subject: "[No-Reply] {$count} ".($count === 1 ? 'order is' : 'orders are')." waiting for your approval, possible stock out - {$this->entity->name}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.order-approval-reminder',
            with: [
                'approverName' => trim((string) $this->approver->first_name),
                'entityName' => $this->entity->name,
            ],
        );
    }
}
