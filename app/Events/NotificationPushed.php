<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/** A new item for one user's bell/popup (`item`), or just "your counts changed, refresh" (`item` null). Only the user's own private channel carries it. */
class NotificationPushed implements ShouldBroadcast
{
    use Dispatchable;

    public function __construct(public int $userId, public ?array $item = null) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel("users.{$this->userId}")];
    }

    public function broadcastWith(): array
    {
        return ['item' => $this->item];
    }
}
