<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Notification extends Model {
    protected $fillable = ['user_id','type','title','body','submission_id','read_at'];
    protected $casts = ['read_at' => 'datetime'];
    public function user() { return $this->belongsTo(User::class); }
    public function submission() { return $this->belongsTo(Submission::class); }
    public function scopeUnread($q) { return $q->whereNull('read_at'); }
}
