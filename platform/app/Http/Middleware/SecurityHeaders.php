<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
// Baseline response headers (security-audit guidance). Dashboard/auth pages
// must never be framed (clickjacking); widget API JSON is not framed either,
// and widget.js is a static script include, so DENY breaks no embed. No
// full CSP yet: Vite/Blade inline needs are unverified, frame-ancestors
// covers the framing risk without breaking assets.
class SecurityHeaders {
 public function handle(Request $request, Closure $next): Response {
  $response = $next($request);
  $response->headers->set('X-Content-Type-Options','nosniff');
  $response->headers->set('Referrer-Policy','same-origin');
  $response->headers->set('X-Frame-Options','DENY');
  $response->headers->set('Content-Security-Policy',"frame-ancestors 'none'");
  $response->headers->set('Permissions-Policy','camera=(), microphone=(), geolocation=()');
  return $response;
 }
}
