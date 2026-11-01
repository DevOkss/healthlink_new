<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

// Where a household's drinking water comes from (Household survey §17).
// Separate from Household::water_sanitation, which grades the water rather than
// naming the supply.
class WaterSourceType extends Model {
    protected $fillable = ['code', 'label'];
    public function households() { return $this->hasMany(Household::class); }
}