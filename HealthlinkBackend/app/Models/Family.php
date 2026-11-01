<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

// Family is a family within a household. A household can hold several
// (e.g. extended families sharing one dwelling). The household number lives
// on the household, not here.
class Family extends Model {
    protected $fillable = ['household_id','family_name','is_4ps'];
    protected $casts = ['is_4ps' => 'boolean'];
    public function household() { return $this->belongsTo(Household::class); }
    public function members() { return $this->hasMany(Member::class); }
    public function head() { return $this->hasOne(Member::class)->where('is_head', true); }
}
