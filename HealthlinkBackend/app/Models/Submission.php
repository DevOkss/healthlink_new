<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Submission extends Model {
    protected $fillable = ['submitted_by','barangay_id','cluster_id','calendar_year','submission_type','status','current_stage','submitted_at','approved_at','received_at','superseded_at','superseded_by_id'];
    protected $casts = ['submitted_at' => 'datetime', 'approved_at' => 'datetime', 'received_at' => 'datetime', 'superseded_at' => 'datetime'];
    public const STATUSES = ['draft','submitted','returned','approved','forwarded','received','rejected'];
    public const STAGES = ['BHW Head','RHM','PHN','Completed','Rejected'];
    public function items() { return $this->hasMany(SubmissionItem::class); }
    public function snapshots() { return $this->hasMany(SubmissionSnapshot::class); }
    public function actions() { return $this->hasMany(SubmissionAction::class); }
    public function submitter() { return $this->belongsTo(User::class, 'submitted_by'); }
    // The submission that replaced this one, if it was superseded.
    public function supersededBy() { return $this->belongsTo(self::class, 'superseded_by_id'); }
    public function isOfficial(): bool { return $this->status === 'received'; }
    public function isSuperseded(): bool { return $this->superseded_at !== null; }
}
