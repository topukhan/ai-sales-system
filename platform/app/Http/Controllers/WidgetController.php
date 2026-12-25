<?php
namespace App\Http\Controllers;
use App\Models\Widget;
use Illuminate\Http\Request;
class WidgetController extends Controller {
 public function index(Request $r) {
  return Widget::where('tenant_id',$r->user()->currentMerchant()->id)->latest()->get();
 }
 public function store(Request $r) {
  $data = $r->validate(['allowed_origins'=>'required|array|min:1',
   'allowed_origins.*'=>['required','string','max:255',
    fn ($attr,$value,$fail) => Widget::normalizeOrigin($value) === null && $fail('Origin must be scheme://host[:port] with no path.')]]);
  $origins = array_values(array_unique(array_map(fn ($o)=>Widget::normalizeOrigin($o),$data['allowed_origins'])));
  $w = new Widget(['allowed_origins'=>$origins]);
  $w->tenant_id = $r->user()->currentMerchant()->id; $w->save();
  return response()->json($w,201);
 }
}
