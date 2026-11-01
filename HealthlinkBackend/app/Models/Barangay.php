<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Barangay extends Model {
    protected $fillable = ['cluster_id','name','code'];
    public function cluster() { return $this->belongsTo(Cluster::class); }
    public function users() { return $this->belongsToMany(User::class, 'user_barangays')->withPivot('purok')->withTimestamps(); }
    public function households() { return $this->hasMany(Household::class); }
}
