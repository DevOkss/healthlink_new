<?php
namespace App\Services;
use App\Models\Notification;
use App\Models\Submission;
use App\Models\User;

class NotificationService {
    public static function broadcast(Submission $sub, string $action, User $actor, ?string $remarks = null): void {
        $sub->loadMissing(['submitter']);
        $title = match ($action) {
            'submit' => "New submission #{$sub->id} for review",
            'return' => "Submission #{$sub->id} returned for correction",
            'approve' => "Submission #{$sub->id} approved by BHW Head",
            'forward' => "Submission #{$sub->id} forwarded",
            'receive' => "Submission #{$sub->id} received by PHN (official)",
            'reject' => "Submission #{$sub->id} rejected",
            default => "Submission #{$sub->id} updated",
        };
        $body = trim(($remarks ? $remarks.' — ' : '')."by {$actor->name} ({$actor->role?->name}). Type: {$sub->submission_type}, Year: {$sub->calendar_year}.");

        $targets = collect();
        $barangayHeads = User::whereHas('role', fn($w) => $w->where('slug', 'bhw-head'))
            ->whereHas('barangays', fn($w) => $w->where('barangays.id', $sub->barangay_id))->get();
        $clusterRhms = User::whereHas('role', fn($w) => $w->whereIn('slug', ['rhm', 'rhm-head']))
            ->whereHas('clusters', fn($w) => $w->where('clusters.id', $sub->cluster_id))->get();
        $phns = User::whereHas('role', fn($w) => $w->where('slug', 'phn'))->where('is_active', true)->get();

        match ($action) {
            'submit' => $targets = $targets->merge($barangayHeads),
            'return', 'reject' => $targets = $targets->push($sub->submitter),
            'approve', 'forward' => $targets = $action === 'forward' && $actor->role?->slug !== 'bhw-head'
                ? $targets->merge($phns)
                : $targets->merge($clusterRhms),
            'receive' => $targets = $targets->push($sub->submitter)->merge($barangayHeads)->merge($clusterRhms),
            default => $targets = $targets,
        };

        foreach ($targets->filter()->unique('id')->reject(fn($u) => $u->id === $actor->id) as $u) {
            Notification::create([
                'user_id' => $u->id, 'type' => 'submission',
                'title' => $title, 'body' => $body, 'submission_id' => $sub->id,
            ]);
        }
    }
}
