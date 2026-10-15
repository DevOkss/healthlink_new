<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class DewormingRecord extends Model {
    protected $fillable = ['member_id','date_given','deworming_type','quantity','remarks','calendar_year','round','barangay_id','cluster_id','created_by'];
    protected $casts = ['date_given' => 'date', 'round' => 'integer'];
    public function member() { return $this->belongsTo(Member::class); }
}
