<?php
namespace App\Http\Controllers;
use App\Models\Widget;
use Illuminate\Http\Request;
class WidgetController extends Controller {
 public function index(Request $r) {
  return Widget::where('tenant_id',$r->user()->currentMerchant()->id)->latest()->get();
 }
 public function store(Request $r) {
  $data = $r->validate(['allowed_origins'=>'required|array|min:1','allowed_origins.*'=>'required|url|max:255']);
  $origins = array_map(fn ($o)=>rtrim(strtolower($o),'/'),$data['allowed_origins']);
  $w = new Widget(['allowed_origins'=>$origins]);
  $w->tenant_id = $r->user()->currentMerchant()->id; $w->save();
  return response()->json($w,201);
 }
}
