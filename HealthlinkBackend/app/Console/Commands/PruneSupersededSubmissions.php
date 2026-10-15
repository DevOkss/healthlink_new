<?php
namespace App\Console\Commands;

use App\Models\Submission;
use Illuminate\Console\Command;

class PruneSupersededSubmissions extends Command {
    protected $signature = 'submissions:prune-superseded
                            {--dry-run : Report what would change without writing}';

    protected $description = 'Mark returned/rejected submissions that were replaced by a later batch covering the same records';

    // Repairs duplicates created before submissions gained a superseded marker.
    // For each open (returned/rejected) submission, finds a NEWER submission
    // from the same BHW that shares at least one record, and marks the older
    // one superseded so it leaves every queue. Nothing is deleted.
    public function handle(): int {
        $dry = (bool) $this->option('dry-run');
        if ($dry) $this->warn('DRY RUN — nothing will be written.');

        $open = Submission::whereIn('status', ['returned', 'rejected'])
            ->whereNull('superseded_at')
            ->with('items')->orderBy('id')->get();

        if ($open->isEmpty()) {
            $this->info('No returned/rejected submissions to reconcile.');
            return self::SUCCESS;
        }

        $marked = 0;
        foreach ($open as $sub) {
            $keys = $sub->items->map(fn($i) => $i->record_type . ':' . $i->record_id);
            if ($keys->isEmpty()) continue;

            $replacement = Submission::where('submitted_by', $sub->submitted_by)
                ->where('id', '>', $sub->id)
                ->whereNull('superseded_at')
                ->with('items')->get()
                ->first(fn($c) => $c->items->contains(
                    fn($i) => $keys->contains($i->record_type . ':' . $i->record_id)
                ));
            if (!$replacement) continue;

            $this->line(sprintf(
                '  #%d (%s) -> superseded by #%d (%s)',
                $sub->id, $sub->status, $replacement->id, $replacement->status
            ));
            if (!$dry) {
                $sub->update(['superseded_at' => now(), 'superseded_by_id' => $replacement->id]);
            }
            $marked++;
        }

        $this->info($marked === 0
            ? 'No superseded pairs found.'
            : ($dry ? "Would mark $marked submission(s) superseded." : "Marked $marked submission(s) superseded."));
        return self::SUCCESS;
    }
}
