<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

// Where a household's drinking water comes from (Household survey §17).
// Separate from Family::water_sanitation, which grades the water rather than
// naming the supply.
class WaterSourceType extends Model {
    protected $fillable = ['code', 'label'];
    public function families() { return $this->hasMany(Family::class); }
}