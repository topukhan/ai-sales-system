<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class AuditLog extends Model {
 protected $guarded = [];
 protected function casts(): array { return ['metadata'=>'array']; }
 public static function record(?int $tenantId,string $event,?Model $subject=null,array $meta=[]): void {
  static::create(['tenant_id'=>$tenantId,'event'=>$event,
   'subject_type'=>$subject?->getMorphClass(),'subject_id'=>$subject?->getKey(),'metadata'=>$meta]);
 }
}
