<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('kitchen', fn (User $user) => $user->can('kitchen.view'));
Broadcast::channel('cashier', fn (User $user) => $user->can('pos.order'));
// Notifications are private to their owner.
Broadcast::channel('users.{id}', fn (User $user, int $id) => $user->id === $id);
