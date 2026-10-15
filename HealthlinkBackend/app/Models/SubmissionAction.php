<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class SubmissionAction extends Model {
    protected $fillable = ['submission_id','user_id','action','remarks','from_status','to_status'];
    public function submission() { return $this->belongsTo(Submission::class); }
    public function user() { return $this->belongsTo(User::class); }
}
