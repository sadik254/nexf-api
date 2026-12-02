<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Admin;
use App\Models\SellerStaff;
use App\Models\Seller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ActivityLogController extends Controller
{
    private array $actors = [];
    public function admin(Request $request): JsonResponse { return $this->index($request, null); }
    public function seller(Request $request): JsonResponse { return $this->index($request, $request->user()); }
    private function index(Request $request, ?Seller $seller): JsonResponse
    {
        $data=$request->validate(['from'=>['nullable','date_format:Y-m-d'],'to'=>['nullable','date_format:Y-m-d'],'area'=>['nullable','in:orders,products,people,settings'],'actor'=>['nullable','string','max:100'],'role'=>['nullable','in:superadmin,admin,staff,moderator,seller,seller_staff'],'store'=>[$seller?'prohibited':'nullable','integer','exists:sellers,id'],'q'=>['nullable','string','max:200'],'page'=>['nullable','integer','min:1'],'per_page'=>['nullable','integer','min:1','max:50']]);
        $query=AuditLog::query()->when($seller,fn($q)=>$q->where('store_id',$seller->id)->whereIn('actor_type',['seller','seller_staff',Admin::class,Seller::class,SellerStaff::class]));
        if($seller)$data['role']=in_array($data['role']??null,['seller','seller_staff'],true)?$data['role']:null;
        $this->filters($query,$data,false);$base=clone $query;
        $counts=collect(['orders','products','people','settings'])->mapWithKeys(fn($area)=>[$area=>(clone $base)->where('area',$area)->count()]);$counts->put('all',(clone $base)->count());
        $people=(clone $base)->select('actor_type','actor_id','actor_name','actor_role','store_name')->distinct()->get()->map(fn($r)=>$this->actor($r))->unique('key')->sortBy('name')->values();
        $this->filters($query,$data,true);$entries=$query->latest('created_at')->paginate((int)($data['per_page']??50));$entries->getCollection()->transform(fn(AuditLog $row)=>$this->entry($row));
        return response()->json(['people'=>$people,'counts'=>$counts,'entries'=>$entries]);
    }
    private function filters($query,array $data,bool $area):void{$tz='Asia/Dhaka';if(!empty($data['from']))$query->where('created_at','>=',Carbon::createFromFormat('Y-m-d',$data['from'],$tz)->startOfDay()->utc());if(!empty($data['to']))$query->where('created_at','<=',Carbon::createFromFormat('Y-m-d',$data['to'],$tz)->endOfDay()->utc());if($area&&!empty($data['area']))$query->where('area',$data['area']);if(!empty($data['actor'])&&preg_match('/^([^:]+):(\d+)$/',$data['actor'],$m))$query->whereIn('actor_type',$this->typeValues($m[1]))->where('actor_id',$m[2]);if(!empty($data['role']))$this->roleFilter($query,$data['role']);if(!empty($data['store']))$query->where('store_id',$data['store']);if(!empty($data['q']))$query->where(fn($q)=>$q->where('summary','like','%'.$data['q'].'%')->orWhere('subject_label','like','%'.$data['q'].'%'));}
    private function entry(AuditLog $row):array{return ['id'=>$row->id,'created_at'=>$row->created_at?->setTimezone('Asia/Dhaka')->toIso8601String(),'actor'=>$this->actor($row),'area'=>$row->area,'action'=>$row->action,'summary'=>$row->summary,'subject'=>$row->subject_type?['type'=>$row->subject_type,'id'=>$row->subject_id,'label'=>$row->subject_label]:null,'changes'=>$row->changes,'ip'=>$row->ip];}
    private function actor(object $row):array{$type=$this->type((string)$row->actor_type);$cache="{$type}:{$row->actor_id}";$saved=$this->actors[$cache]??null;if($saved===null){$model=match($type){'admin'=>Admin::withTrashed()->find($row->actor_id),'seller'=>Seller::find($row->actor_id),'seller_staff'=>SellerStaff::with('seller:id,store_name')->find($row->actor_id),default=>null};$saved=$this->actors[$cache]=$model?:false;}$account=$saved?:null;$name=$row->actor_name?:($account?($type==='seller'?$account->seller_name:$account->name):'Deleted account');$role=$row->actor_role?:($account?($type==='admin'?($account->role==='super_admin'?'superadmin':$account->role):$type):'Deleted account');$store=$row->store_name?:($type==='seller'?$account?->store_name:($type==='seller_staff'?$account?->seller?->store_name:null));return ['key'=>$cache,'name'=>$name?:'Deleted account','role'=>$role?:'Deleted account','store_name'=>$store];}
    private function type(string $type):string{return match($type){Admin::class,'admin'=>'admin',Seller::class,'seller'=>'seller',SellerStaff::class,'seller_staff'=>'seller_staff',default=>'admin'};}
    private function typeValues(string $type):array{return match($type){'admin'=>['admin',Admin::class],'seller'=>['seller',Seller::class],'seller_staff'=>['seller_staff',SellerStaff::class],default=>[$type]};}
    private function roleFilter($query,string $role):void{$query->where(function($q)use($role){$q->where('actor_role',$role);if(in_array($role,['superadmin','admin','staff','moderator'],true)){$dbRole=$role==='superadmin'?'super_admin':$role;$q->orWhere(fn($old)=>$old->whereIn('actor_type',$this->typeValues('admin'))->whereIn('actor_id',Admin::withTrashed()->where('role',$dbRole)->select('id')));}elseif($role==='seller'){$q->orWhere(fn($old)=>$old->whereIn('actor_type',$this->typeValues('seller'))->whereIn('actor_id',Seller::query()->select('id')));}elseif($role==='seller_staff'){$q->orWhere(fn($old)=>$old->whereIn('actor_type',$this->typeValues('seller_staff'))->whereIn('actor_id',SellerStaff::query()->select('id')));}});}
}
