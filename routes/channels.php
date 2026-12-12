<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('kitchen', fn (User $user) => $user->can('kitchen.view'));
Broadcast::channel('cashier', fn (User $user) => $user->can('pos.order'));
