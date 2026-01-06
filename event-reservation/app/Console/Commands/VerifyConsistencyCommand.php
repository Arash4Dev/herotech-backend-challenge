<?php

namespace App\Console\Commands;

use App\Enums\ReservationStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Verify consistency between events.reserved_count and actual CONFIRMED reservations.
 *
 * Primary Invariant: events.reserved_count == COUNT(reservations WHERE event_id=? AND status='CONFIRMED')
 *
 * @see Requirements 2.4
 */
class VerifyConsistencyCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'reservations:verify-consistency
                            {--fix : Automatically fix inconsistencies}
                            {--event= : Check specific event ID only}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Verify reserved_count matches actual CONFIRMED reservations count';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->info('Starting consistency verification...');

        $eventId = $this->option('event');
        $shouldFix = $this->option('fix');

        // Build query
        $query = DB::table('events')
            ->select([
                'events.id',
                'events.title',
                'events.reserved_count',
                DB::raw('COUNT(reservations.id) as actual_count'),
            ])
            ->leftJoin('reservations', function ($join) {
                $join->on('events.id', '=', 'reservations.event_id')
                    ->where('reservations.status', '=', ReservationStatus::CONFIRMED->value);
            })
            ->groupBy('events.id', 'events.title', 'events.reserved_count');

        if ($eventId !== null) {
            $query->where('events.id', $eventId);
        }

        $results = $query->get();

        $inconsistencies = [];
        $totalEvents = 0;

        foreach ($results as $row) {
            $totalEvents++;

            if ((int) $row->reserved_count !== (int) $row->actual_count) {
                $inconsistencies[] = [
                    'event_id' => $row->id,
                    'title' => $row->title,
                    'reserved_count' => $row->reserved_count,
                    'actual_count' => $row->actual_count,
                    'difference' => $row->reserved_count - $row->actual_count,
                ];
            }
        }

        if (empty($inconsistencies)) {
            $this->info("✓ All {$totalEvents} events are consistent.");
            Log::info('Consistency verification passed', ['total_events' => $totalEvents]);

            return Command::SUCCESS; // exit(0)
        }

        // Report inconsistencies
        $this->error('✗ Found '.count($inconsistencies).' inconsistent event(s):');
        $this->newLine();

        $this->table(
            ['Event ID', 'Title', 'reserved_count', 'Actual CONFIRMED', 'Difference'],
            array_map(fn ($i) => [
                $i['event_id'],
                substr($i['title'], 0, 30),
                $i['reserved_count'],
                $i['actual_count'],
                $i['difference'] > 0 ? "+{$i['difference']}" : $i['difference'],
            ], $inconsistencies)
        );

        // Log critical for each inconsistency (fail-fast alerting)
        foreach ($inconsistencies as $inconsistency) {
            Log::critical('Data inconsistency detected - REQUIRES INVESTIGATION', [
                'event_id' => $inconsistency['event_id'],
                'reserved_count' => $inconsistency['reserved_count'],
                'actual_confirmed_count' => $inconsistency['actual_count'],
                'difference' => $inconsistency['difference'],
            ]);
        }

        // Fix if requested
        if ($shouldFix) {
            $this->warn('Fixing inconsistencies...');

            foreach ($inconsistencies as $inconsistency) {
                DB::table('events')
                    ->where('id', $inconsistency['event_id'])
                    ->update(['reserved_count' => $inconsistency['actual_count']]);

                $this->line("  Fixed event {$inconsistency['event_id']}: {$inconsistency['reserved_count']} → {$inconsistency['actual_count']}");

                Log::warning('Inconsistency fixed', [
                    'event_id' => $inconsistency['event_id'],
                    'old_reserved_count' => $inconsistency['reserved_count'],
                    'new_reserved_count' => $inconsistency['actual_count'],
                ]);
            }

            $this->info('✓ All inconsistencies fixed.');
            Log::warning('Consistency verification: inconsistencies were auto-fixed', [
                'fixed_count' => count($inconsistencies),
            ]);

            return Command::SUCCESS;
        }

        // Return FAILURE (exit code 1) when inconsistencies found and not fixed
        // This enables fail-fast in CI pipelines
        return Command::FAILURE; // exit(1)
    }
}
