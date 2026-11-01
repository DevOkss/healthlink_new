<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class SubmissionSnapshot extends Model {
    protected $fillable = ['submission_id','version','record_type','record_id','data'];
    protected $casts = ['data' => 'array'];
    public function submission() { return $this->belongsTo(Submission::class); }
}
