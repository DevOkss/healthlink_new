<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Cluster extends Model {
    protected $fillable = ['name','code','head_user_id'];
    public function barangays() { return $this->hasMany(Barangay::class); }
    public function head() { return $this->belongsTo(User::class, 'head_user_id'); }
    public function users() { return $this->belongsToMany(User::class, 'user_clusters')->withTimestamps(); }
}
