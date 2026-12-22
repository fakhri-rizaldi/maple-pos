<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Audit;
use Illuminate\Console\Command;

class UnlockUser extends Command
{
    protected $signature = 'maple:unlock {username}';

    protected $description = 'Clear the PIN lock and failed-attempt counter of a user';

    public function handle(): int
    {
        $user = User::where('username', $this->argument('username'))->first();
        if (! $user) {
            $this->error('No user with that username.');

            return self::FAILURE;
        }

        $user->forceFill(['locked_at' => null, 'failed_pin_attempts' => 0, 'pin_locks' => 0])->save();
        Audit::log('user.unlocked', $user, ['via' => 'cli']);
        $this->info("User {$user->username} is unlocked.");

        return self::SUCCESS;
    }
}
