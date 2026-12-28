<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeMeta;

/** One business ($this->a) with one shop, and its owner signed in. */
abstract class ShopSetupTestCase extends PlatformTestCase
{
    /** @var array<string, mixed> */
    protected array $a;

    protected string $shop;

    protected FakeMeta $meta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->a = $this->seedTenantFixture('setup');
        $this->meta = $this->fakeMeta();
        $this->meta->knowsPage('page-setup', 'fake-token-setup');
        $this->meta->knowsPage('page-setup', 'fake-page-token-000001');
        $this->shop = "/merchant/shops/{$this->a['shop']->id}";
        $this->signIn($this->a['user'], $this->a['tenant']->id);
    }

    protected function setupPage(): TestResponse
    {
        return $this->getJson("{$this->shop}/setup")->assertOk();
    }

    /** @return array{key: string, label: string, is_missing: bool, default: string, blocks: ?string} */
    protected function statusRow(string $key): array
    {
        return array_column($this->setupPage()->json('status'), null, 'key')[$key];
    }

    /** The newest audit row must be this one. */
    protected function assertAudited(string $event, string $subjectType, int $subjectId, array $changedFields): void
    {
        $row = AuditLog::query()->latest('id')->firstOrFail();

        $this->assertSame(
            [$event, $subjectType, $subjectId, $this->a['tenant']->id, $this->a['shop']->id, $this->a['user']->id],
            [$row->event, $row->subject_type, (int) $row->subject_id, (int) $row->tenant_id, (int) $row->shop_id, (int) $row->actor_id],
        );
        $this->assertEqualsCanonicalizing($changedFields, $row->metadata['changed_fields']);
    }
}
