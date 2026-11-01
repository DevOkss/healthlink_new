<?php
namespace App\Services;
use App\Models\Submission;
use App\Models\SubmissionSnapshot;

class SubmissionSnapshotService {
    public static function capture(Submission $submission): int {
        $submission->loadMissing('items');
        $rows = RecordPresenter::hydrateItems($submission->items);
        $version = ((int) SubmissionSnapshot::where('submission_id', $submission->id)->max('version')) + 1;
        $now = now()->toDateTimeString();

        $snapshots = array_map(fn($row) => [
            'submission_id' => $submission->id,
            'version' => $version,
            'record_type' => $row['record_type'],
            'record_id' => $row['record_id'],
            'data' => json_encode($row, JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
            'updated_at' => $now,
        ], $rows);

        if ($snapshots) SubmissionSnapshot::insert($snapshots);
        return $version;
    }

    public static function has(Submission $submission): bool {
        return SubmissionSnapshot::where('submission_id', $submission->id)->exists();
    }

    public static function latestRows(Submission $submission): ?array {
        $version = SubmissionSnapshot::where('submission_id', $submission->id)->max('version');
        if ($version === null) return null;

        return SubmissionSnapshot::where('submission_id', $submission->id)
            ->where('version', $version)
            ->orderBy('id')
            ->get()
            ->map(fn($snapshot) => $snapshot->data)
            ->values()
            ->all();
    }

    public static function latestRowsBySubmission(array $submissionIds): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $submissionIds))));
        if (!$ids) return [];

        return SubmissionSnapshot::whereIn('submission_id', $ids)
            ->whereRaw('version = (select max(version) from submission_snapshots as latest where latest.submission_id = submission_snapshots.submission_id)')
            ->orderBy('id')
            ->get()
            ->groupBy('submission_id')
            ->map(fn($group) => $group->map(fn($snapshot) => $snapshot->data)->values()->all())
            ->all();
    }
}
