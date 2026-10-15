<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Family extends Model {
    protected $fillable = ['family_name','purok','calendar_year','water_sanitation','water_source_id','barangay_id','cluster_id','created_by'];
    public function barangay() { return $this->belongsTo(Barangay::class); }
    public function cluster() { return $this->belongsTo(Cluster::class); }
    public function households() { return $this->hasMany(Household::class); }
    public function sanitationTypes() { return $this->belongsToMany(EnvironmentalSanitationType::class, 'family_environmental_sanitation', 'family_id', 'environmental_sanitation_type_id')->withTimestamps(); }
    // Where the household's water comes from, distinct from water_sanitation.
    public function waterSource() { return $this->belongsTo(WaterSourceType::class); }
}
