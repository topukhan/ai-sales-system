<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
class WidgetCors {
 public function handle(Request $r,Closure $next) {
  if ($r->isMethod('OPTIONS')) $response = response('',204);
  else $response = $next($r);
  if ($origin = $r->header('Origin')) {
   $response->headers->set('Access-Control-Allow-Origin',$origin);
   $response->headers->set('Access-Control-Allow-Methods','GET,POST,OPTIONS');
   $response->headers->set('Access-Control-Allow-Headers','Content-Type');
   $response->headers->set('Vary','Origin');
  }
  return $response;
 }
}
