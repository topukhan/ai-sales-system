<?php
namespace App\Http\Middleware;
use App\Models\Widget;
use Closure;
use Illuminate\Http\Request;
class WidgetCors {
 public function handle(Request $r,Closure $next) {
  if ($r->isMethod('OPTIONS')) $response = response('',204);
  else $response = $next($r);
  // Reflect Origin only when this widget actually allows it; never reflect
  // arbitrary origins. No credentials are used by the widget API.
  $origin = $r->header('Origin');
  $widget = Widget::where('public_id',(string) $r->route('publicId'))->first();
  if ($origin && $widget && $widget->is_active !== false && $widget->originAllowed($origin)) {
   $response->headers->set('Access-Control-Allow-Origin',$origin);
   $response->headers->set('Access-Control-Allow-Methods','GET,POST,OPTIONS');
   $response->headers->set('Access-Control-Allow-Headers','Content-Type, X-Visitor-Token');
   $response->headers->set('Vary','Origin');
  }
  return $response;
 }
}
