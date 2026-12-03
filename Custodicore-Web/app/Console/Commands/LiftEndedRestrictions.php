<?php

namespace App\Console\Commands;

use App\Models\PdlRestriction;
use Illuminate\Console\Command;

/**
 * Lifts every restriction whose end date has passed, with no officer
 * needed: active -> lifted, end date kept. The end date is the last day a
 * restriction covers, so one ending on the 24th blocks the 24th and is
 * lifted at midnight, when the 25th begins.
 *
 * Bookings and the gate already stop applying a restriction after its end
 * date; this also makes its saved status say so (the admin PDL counts read
 * it). Restrictions without an end date stay until an officer lifts them.
 *
 * Safe to run repeatedly: each row is locked and re-checked before it
 * changes (PdlRestriction::liftEnded(), also run when PDL Records pages
 * open). Scheduled daily at 00:00 Asia/Manila in routes/console.php.
 */
class LiftEndedRestrictions extends Command
{
    protected $signature = 'restrictions:lift-ended';

    protected $description = 'Lift PDL restrictions whose end date has passed';

    public function handle(): int
    {
        ['lifted' => $lifted, 'failed' => $failed] = PdlRestriction::liftEnded();

        $this->info("Lifted ended restrictions: {$lifted}");

        if ($failed > 0) {
            $this->error("Failed: {$failed} (see log)");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
