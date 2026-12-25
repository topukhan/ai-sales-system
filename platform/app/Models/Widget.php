<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
#[Fillable(['name','allowed_origins','is_active'])]
class Widget extends Model {
 protected function casts(): array { return ['allowed_origins'=>'array','is_active'=>'boolean']; }
 protected static function booted(): void {
  static::creating(fn (Widget $w) => $w->public_id ??= 'wgt_'.Str::random(32));
 }
 public function merchant() { return $this->belongsTo(Merchant::class,'tenant_id'); }
 public function conversations() { return $this->hasMany(Conversation::class); }
 // Canonical origin: scheme://host[:port], lowercase host, default port
 // dropped, no path/query/fragment/credentials. Returns null for anything
 // malformed, so confusion tricks (subdomain, scheme, port, userinfo) can
 // never normalize into an allowed origin.
 public static function normalizeOrigin(?string $origin): ?string {
  if (!is_string($origin)) return null;
  $origin = trim($origin);
  if ($origin === '' || preg_match('/\s/', $origin)) return null;
  $parts = parse_url($origin);
  if ($parts === false) return null;
  $scheme = strtolower($parts['scheme'] ?? '');
  if (!in_array($scheme, ['http','https'], true)) return null;
  if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) return null;
  if (!in_array($parts['path'] ?? '', ['', '/'], true)) return null;
  $host = strtolower(rtrim($parts['host'] ?? '', '.'));
  if ($host === '') return null;
  if (str_starts_with($host, '[')) {
   if (!str_ends_with($host, ']') || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) return null;
  } elseif (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
   // Hostname: dot-separated labels of letters/digits/hyphens (punycode ok),
   // no empty label, no leading/trailing hyphen, no underscore.
   foreach (explode('.', $host) as $label) {
    if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', $label)) return null;
   }
  }
  $port = $parts['port'] ?? null;
  if ($port !== null && ($port < 1 || $port > 65535)) return null;
  $defaultPort = $scheme === 'https' ? 443 : 80;
  return $scheme.'://'.$host.($port !== null && $port !== $defaultPort ? ':'.$port : '');
 }
 public function originAllowed(?string $origin): bool {
  $normalized = static::normalizeOrigin($origin);
  if ($normalized === null) return false;
  $allowed = array_filter(array_map(fn ($o) => static::normalizeOrigin($o), $this->allowed_origins ?? []));
  return in_array($normalized, $allowed, true);
 }
}
