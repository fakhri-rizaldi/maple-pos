<?php

namespace App\Events;

use App\Models\Order;
use App\Models\OrderLine;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** Staff copy goes to kitchen + cashier; the queue TV copy carries only pickup number and status. */
class OrderUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public Order $order, public bool $forQueue = false) {}

    /** Dispatch the staff copy, plus the public queue copy for takeaway. */
    public static function send(Order $order): void
    {
        event(new self($order));
        if ($order->bill->type === 'takeaway') {
            event(new self($order, forQueue: true));
        }
    }

    public function broadcastOn(): array
    {
        // A takeaway gets its pickup number at payment; until then the TV has nothing to show.
        if ($this->forQueue) {
            return $this->order->bill->pickup_number === null ? [] : [new Channel('queue')];
        }

        return [new PrivateChannel('kitchen'), new PrivateChannel('cashier')];
    }

    public function broadcastWith(): array
    {
        $o = $this->order->loadMissing('bill.diningTable', 'lines');
        if ($this->forQueue) {
            return ['pickup_number' => $o->bill->pickup_number, 'status' => $o->status];
        }

        return [
            'id' => $o->id,
            'number' => $o->number,
            'bill_id' => $o->bill_id,
            'type' => $o->bill->type,
            'table' => $o->bill->diningTable?->name,
            'pickup_number' => $o->bill->pickup_number,
            'status' => $o->status,
            'source' => $o->source,
            'lines' => $o->lines->map(fn (OrderLine $l) => [
                ...$l->only('id', 'name', 'qty', 'note'),
                'options' => array_column($l->options, 'choice'),
                'voided' => $l->voided_at !== null,
            ])->all(),
        ];
    }
}
