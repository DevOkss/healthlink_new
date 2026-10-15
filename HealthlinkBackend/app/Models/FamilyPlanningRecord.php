<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class FamilyPlanningRecord extends Model {
    protected $fillable = ['member_id','calendar_year','status','is_pregnant','method_used','occupation','education','number_of_children','monthly_income','partner_member_id','barangay_id','cluster_id','created_by'];
    protected $casts = ['is_pregnant' => 'boolean'];
    public function member() { return $this->belongsTo(Member::class); }
    public function partner() { return $this->belongsTo(Member::class, 'partner_member_id'); }
}
