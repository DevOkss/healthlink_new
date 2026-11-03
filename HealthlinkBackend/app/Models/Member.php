<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;
class Member extends Model {
    protected $fillable = ['family_id','first_name','middle_name','last_name','birth_date','sex','relationship','civil_status','philhealth_id','is_head'];
    protected $casts = ['birth_date' => 'date', 'is_head' => 'boolean'];
    public function family() { return $this->belongsTo(Family::class); }
    public function familyPlanningRecords() { return $this->hasMany(FamilyPlanningRecord::class); }
    public function ageYears($at = null): int { return Carbon::parse($this->birth_date)->diffInYears($at ? Carbon::parse($at) : now()); }
    public function ageMonths($at = null): int { return Carbon::parse($this->birth_date)->diffInMonths($at ? Carbon::parse($at) : now()); }
    public function isDewormingEligible(): bool { $y = $this->ageYears(); return $y >= 1 && $y <= 19; }
    public function isVitaminAEligible(): bool { $m = $this->ageMonths(); return $m >= 6 && $m <= 59; }
    // Family planning follows the WRA window (10–49).
    public function isFamilyPlanningEligible(): bool { $y = $this->ageYears(); return $y >= 10 && $y <= 49 && strtolower($this->sex) === 'female'; }
}
