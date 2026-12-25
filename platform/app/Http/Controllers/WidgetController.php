<?php
namespace App\Http\Controllers;
use App\Models\Widget;
use Illuminate\Http\Request;
class WidgetController extends Controller {
 private function own(Request $r, Widget $widget): Widget {
  abort_if($widget->tenant_id !== $r->user()->currentMerchant()->id, 404);
  return $widget;
 }
 private function origins(array $data): array {
  return array_values(array_unique(array_map(fn ($o) => Widget::normalizeOrigin($o), $data['allowed_origins'])));
 }
 private function rules(bool $creating): array {
  return ['name' => ($creating ? 'nullable' : 'sometimes').'|nullable|string|max:120',
   'allowed_origins' => ($creating ? 'required' : 'sometimes').'|array|min:1|max:20',
   'allowed_origins.*' => ['required','string','max:255',
    fn ($attr,$value,$fail) => Widget::normalizeOrigin($value) === null && $fail('Origin must be scheme://host[:port] with no path.')],
   'is_active' => 'sometimes|boolean'];
 }
 public function index(Request $r) {
  return Widget::where('tenant_id',$r->user()->currentMerchant()->id)->latest()->get();
 }
 public function store(Request $r) {
  $data = $r->validate($this->rules(true));
  $w = new Widget(['name'=>$data['name'] ?? null,'allowed_origins'=>$this->origins($data),'is_active'=>true]);
  $w->tenant_id = $r->user()->currentMerchant()->id; $w->save();
  return response()->json($w,201);
 }
 public function update(Request $r, Widget $widget) {
  $this->own($r,$widget);
  $data = $r->validate($this->rules(false));
  if (isset($data['allowed_origins'])) $data['allowed_origins'] = $this->origins($data);
  $widget->update($data);
  return $widget;
 }
 public function destroy(Request $r, Widget $widget) {
  $this->own($r,$widget); $widget->delete();
  return response()->noContent();
 }
}
