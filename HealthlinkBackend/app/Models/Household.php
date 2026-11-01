<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

// Household is the top-level record: one dwelling, identified by household_no,
// located in a purok/barangay for a calendar year. It owns the water/sanitation
// answers and groups one or more families.
class Household extends Model {
    protected $fillable = ['household_no','household_name','purok','calendar_year','water_sanitation','water_source_id','barangay_id','cluster_id','created_by'];
    public function barangay() { return $this->belongsTo(Barangay::class); }
    public function cluster() { return $this->belongsTo(Cluster::class); }
    public function families() { return $this->hasMany(Family::class); }
    public function members() { return $this->hasManyThrough(Member::class, Family::class, 'household_id', 'family_id', 'id', 'id'); }
    public function sanitationTypes() { return $this->belongsToMany(EnvironmentalSanitationType::class, 'household_environmental_sanitation', 'household_id', 'environmental_sanitation_type_id')->withTimestamps(); }
    // Where the household's water comes from, distinct from water_sanitation.
    public function waterSource() { return $this->belongsTo(WaterSourceType::class); }
}
