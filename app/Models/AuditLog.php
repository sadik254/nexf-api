<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class AuditLog extends Model { public $timestamps=false; protected $fillable=['actor_type','actor_id','actor_name','actor_role','staff_id','store_id','store_name','permission','action','path','area','summary','subject_type','subject_id','subject_label','changes','ip','created_at']; protected function casts():array{return ['changes'=>'array','created_at'=>'datetime'];} }
