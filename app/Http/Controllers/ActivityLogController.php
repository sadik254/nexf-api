<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Seller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ActivityLogController extends Controller
{
    public function admin(Request $request): JsonResponse { return $this->index($request, null); }
    public function seller(Request $request): JsonResponse { return $this->index($request, $request->user()); }
    private function index(Request $request, ?Seller $seller): JsonResponse
    {
        $data=$request->validate(['from'=>['nullable','date_format:Y-m-d'],'to'=>['nullable','date_format:Y-m-d'],'area'=>['nullable','in:orders,products,people,settings'],'actor'=>['nullable','string','max:100'],'role'=>['nullable','in:superadmin,admin,staff,moderator,seller,seller_staff'],'store'=>[$seller?'prohibited':'nullable','integer','exists:sellers,id'],'q'=>['nullable','string','max:200'],'page'=>['nullable','integer','min:1'],'per_page'=>['nullable','integer','min:1','max:50']]);
        $query=AuditLog::query()->when($seller,fn($q)=>$q->where('store_id',$seller->id)->whereIn('actor_type',['seller','seller_staff']));
        if($seller)$data['role']=in_array($data['role']??null,['seller','seller_staff'],true)?$data['role']:null;
        $this->filters($query,$data,false);$base=clone $query;
        $counts=collect(['orders','products','people','settings'])->mapWithKeys(fn($area)=>[$area=>(clone $base)->where('area',$area)->count()]);$counts->put('all',(clone $base)->count());
        $people=(clone $base)->select('actor_type','actor_id','actor_name','actor_role','store_name')->distinct()->orderBy('actor_name')->get()->map(fn($r)=>['key'=>"{$r->actor_type}:{$r->actor_id}",'name'=>$r->actor_name,'role'=>$r->actor_role,'store_name'=>$r->store_name])->values();
        $this->filters($query,$data,true);$entries=$query->latest('created_at')->paginate((int)($data['per_page']??50));$entries->getCollection()->transform(fn(AuditLog $row)=>$this->entry($row));
        return response()->json(['people'=>$people,'counts'=>$counts,'entries'=>$entries]);
    }
    private function filters($query,array $data,bool $area):void{$tz='Asia/Dhaka';if(!empty($data['from']))$query->where('created_at','>=',Carbon::createFromFormat('Y-m-d',$data['from'],$tz)->startOfDay()->utc());if(!empty($data['to']))$query->where('created_at','<=',Carbon::createFromFormat('Y-m-d',$data['to'],$tz)->endOfDay()->utc());if($area&&!empty($data['area']))$query->where('area',$data['area']);if(!empty($data['actor'])&&preg_match('/^([^:]+):(\d+)$/',$data['actor'],$m))$query->where('actor_type',$m[1])->where('actor_id',$m[2]);if(!empty($data['role']))$query->where('actor_role',$data['role']);if(!empty($data['store']))$query->where('store_id',$data['store']);if(!empty($data['q']))$query->where(fn($q)=>$q->where('summary','like','%'.$data['q'].'%')->orWhere('subject_label','like','%'.$data['q'].'%'));}
    private function entry(AuditLog $row):array{return ['id'=>$row->id,'created_at'=>$row->created_at?->setTimezone('Asia/Dhaka')->toIso8601String(),'actor'=>['key'=>"{$row->actor_type}:{$row->actor_id}",'name'=>$row->actor_name,'role'=>$row->actor_role,'store_name'=>$row->store_name],'area'=>$row->area,'action'=>$row->action,'summary'=>$row->summary,'subject'=>$row->subject_type?['type'=>$row->subject_type,'id'=>$row->subject_id,'label'=>$row->subject_label]:null,'changes'=>$row->changes,'ip'=>$row->ip];}
}
