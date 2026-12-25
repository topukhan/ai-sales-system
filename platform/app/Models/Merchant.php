<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
#[Fillable(['name'])]
class Merchant extends Model {
 use HasFactory;
 public function users() { return $this->belongsToMany(User::class)->withPivot('role')->withTimestamps(); }
 public function products() { return $this->hasMany(Product::class,'tenant_id'); }
}
