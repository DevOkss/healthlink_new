<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Household extends Model {
    protected $fillable = ['family_id','household_no','household_name','is_4ps'];
    protected $casts = ['is_4ps' => 'boolean'];
    public function family() { return $this->belongsTo(Family::class); }
    public function members() { return $this->hasMany(Member::class); }
}
