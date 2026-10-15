<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class SubmissionItem extends Model {
    protected $fillable = ['submission_id','record_type','record_id'];
    public function submission() { return $this->belongsTo(Submission::class); }
}
