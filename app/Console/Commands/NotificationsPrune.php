<?php

namespace App\Console\Commands;

use App\Services\Notify;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class NotificationsPrune extends Command
{
    protected $signature = 'notifications:prune';

    protected $description = 'Delete bell items older than 30 days (readers already ignore them)';

    public function handle(): int
    {
        $n = DB::table('notifications')->where('created_at', '<', Carbon::now()->subDays(Notify::KEEP_DAYS))->delete();
        $this->info("Deleted $n item(s).");

        return self::SUCCESS;
    }
}
