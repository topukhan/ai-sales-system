<?php

declare(strict_types=1);

namespace App\Domain\Audit;

/** One audit row before it is stored. Never put tokens, keys, links or message text in the metadata. */
final readonly class AuditEntry
{
    /** @param  array<string, mixed>  $metadata */
    public function __construct(
        public int $tenantId,
        public string $event,
        public string $subjectType,
        public int $subjectId,
        public ?int $actorUserId,
        public ?int $shopId = null,
        public array $metadata = [],
        public ?string $actorType = null,
    ) {}

    /** @return array<string, mixed> */
    public function toAttributes(): array
    {
        return [
            'tenant_id' => $this->tenantId,
            'shop_id' => $this->shopId,
            'actor_type' => $this->actorType ?? ($this->actorUserId !== null ? 'user' : 'system'),
            'actor_id' => $this->actorUserId,
            'event' => $this->event,
            'subject_type' => $this->subjectType,
            'subject_id' => $this->subjectId,
            'metadata' => $this->metadata,
        ];
    }
}
