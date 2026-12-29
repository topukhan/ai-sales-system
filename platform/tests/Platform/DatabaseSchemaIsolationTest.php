<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Domain\Audit\Models\AuditLog;
use App\Domain\Catalog\Models\ProductSource;
use App\Domain\Channels\Models\Channel;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Customers\Models\Customer;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Tenancy\Models\AiProviderConfig;
use Closure;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DatabaseSchemaIsolationTest extends PlatformTestCase
{
    /** @var list<string> */
    private const PLATFORM_TABLES = [
        'tenants', 'shops', 'tenant_memberships', 'membership_shop_scopes', 'tenant_invitations', 'shop_policies',
        'ai_provider_configs',
        'product_sources', 'products', 'product_variants', 'availability_records', 'catalog_imports',
        'channels', 'webhook_events',
        'customers', 'channel_identities', 'ad_attributions',
        'conversations', 'conversation_slots', 'handoff_episodes', 'messages', 'message_deliveries', 'server_heartbeats',
        'delivery_zones', 'orders', 'order_items', 'order_payment_submissions',
        'audit_logs', 'system_audit_logs', 'tool_calls', 'merchant_questions', 'order_drafts', 'order_quotes',
    ];

    /** @var list<string> */
    private const SHARED_TABLES = [
        'migrations', 'users', 'password_reset_tokens', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
    ];

    public function test_all_33_platform_tables_and_no_others_exist_beside_the_shared_ones(): void
    {
        $this->assertCount(33, self::PLATFORM_TABLES);
        $this->assertEqualsCanonicalizing([...self::SHARED_TABLES, ...self::PLATFORM_TABLES], $this->currentTableNames());
    }

    public function test_clean_rollback_and_remigrate_drops_and_recreates_all_33_tables(): void
    {
        Artisan::call('migrate:rollback', ['--step' => 14, '--force' => true]);
        $this->assertEqualsCanonicalizing(self::SHARED_TABLES, $this->currentTableNames());

        Artisan::call('migrate', ['--force' => true]);
        $this->assertEqualsCanonicalizing([...self::SHARED_TABLES, ...self::PLATFORM_TABLES], $this->currentTableNames());
    }

    public function test_nt08_rejects_cross_tenant_composite_foreign_keys_at_mysql_layer(): void
    {
        $a = $this->seedTenantFixture('a');
        $b = $this->seedTenantFixture('b');
        $now = now();
        $messageOf = static fn (array $of): int => DB::table('messages')->insertGetId([
            'tenant_id' => $of['tenant']->id, 'shop_id' => $of['shop']->id, 'conversation_id' => $of['conversation']->id,
            'role' => 'assistant', 'body' => 'Hello', 'sent_at_ms' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $crossTenantInserts = [
            'membership_shop_scopes(B shop)' => fn () => DB::table('membership_shop_scopes')->insert([
                'tenant_id' => $a['tenant']->id, 'membership_id' => $a['membership']->id, 'shop_id' => $b['shop']->id, 'created_at' => $now, 'updated_at' => $now,
            ]),
            'shop_policies(B shop)' => fn () => DB::table('shop_policies')->insert([
                'tenant_id' => $a['tenant']->id, 'shop_id' => $b['shop']->id, 'created_at' => $now, 'updated_at' => $now,
            ]),
            'ai_provider_configs(B shop)' => fn () => DB::table('ai_provider_configs')->insert([
                'tenant_id' => $a['tenant']->id, 'shop_id' => $b['shop']->id, 'provider' => 'gemini', 'created_at' => $now, 'updated_at' => $now,
            ]),
            'channels(B shop)' => fn () => DB::table('channels')->insert([
                'tenant_id' => $a['tenant']->id, 'shop_id' => $b['shop']->id, 'type' => 'whatsapp', 'name' => 'WA', 'external_identifier' => 'wa-x', 'created_at' => $now, 'updated_at' => $now,
            ]),
            'webhook_events(B channel)' => fn () => DB::table('webhook_events')->insert([
                'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'channel_id' => $b['channel']->id,
                'event_source' => 'messenger', 'external_event_id' => 'evt-x', 'verification_status' => 'verified',
                'payload_hash' => str_repeat('a', 64), 'received_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]),
            'products(B source)' => fn () => DB::table('products')->insert([
                'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'product_source_id' => $b['source']->id,
                'name' => 'Cross', 'price' => '100.00', 'created_at' => $now, 'updated_at' => $now,
            ]),
            'availability_records(B variant)' => fn () => DB::table('availability_records')->insert([
                'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'product_id' => $a['product']->id,
                'product_variant_id' => $b['variant']->id, 'created_at' => $now, 'updated_at' => $now,
            ]),
            'channel_identities(B customer)' => fn () => DB::table('channel_identities')->insert([
                'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'channel_id' => $a['channel']->id,
                'external_user_id' => 'psid-x', 'customer_id' => $b['customer']->id, 'created_at' => $now, 'updated_at' => $now,
            ]),
            'conversations(B shop)' => fn () => DB::table('conversations')->insert([
                'tenant_id' => $a['tenant']->id, 'shop_id' => $b['shop']->id, 'channel_id' => $a['channel']->id,
                'channel_identity_id' => $a['identity']->id, 'created_at' => $now, 'updated_at' => $now,
            ]),
            'conversations(B assignee)' => fn () => DB::table('conversations')->insert([
                'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'channel_id' => $a['channel']->id,
                'channel_identity_id' => $a['identity']->id, 'assigned_user_id' => $b['user']->id, 'created_at' => $now, 'updated_at' => $now,
            ]),
            'handoff_episodes(B conv)' => fn () => DB::table('handoff_episodes')->insert([
                'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'conversation_id' => $b['conversation']->id,
                'episode_id' => '11111111-1111-4111-8111-111111111111', 'reason' => 'unknown', 'triggered_by' => 'ai',
                'started_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]),
            'orders(B shop)' => fn () => DB::table('orders')->insert([
                'tenant_id' => $a['tenant']->id, 'shop_id' => $b['shop']->id, 'conversation_id' => $a['conversation']->id,
                'idempotency_key' => 'k-x', 'subtotal' => '10.00', 'delivery_charge' => '0.00', 'cod_fee' => '0.00', 'grand_total' => '10.00', 'due_amount' => '10.00',
                'payment_method' => 'cod', 'customer_name' => 'X', 'normalized_phone' => '+8801700000000',
                'delivery_address' => 'Dhaka', 'created_at' => $now, 'updated_at' => $now,
            ]),
            'order_items(B product)' => fn () => DB::table('order_items')->insert([
                'tenant_id' => $a['tenant']->id, 'order_id' => $a['order']->id, 'product_id' => $b['product']->id,
                'product_name_snapshot' => 'X', 'unit_price' => '10.00', 'quantity' => 1, 'line_total' => '10.00', 'created_at' => $now, 'updated_at' => $now,
            ]),
            'messages(B order)' => fn () => DB::table('messages')->insert([
                'sent_at_ms' => 1, 'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'conversation_id' => $a['conversation']->id,
                'order_id' => $b['order']->id, 'role' => 'system', 'body' => 'linked', 'created_at' => $now, 'updated_at' => $now,
            ]),
            ...array_combine(
                ['message_deliveries(B message)', 'message_deliveries(B conv)', 'message_deliveries(B channel)', 'message_deliveries(B shop)'],
                array_map(static fn (array $foreign): Closure => static fn () => DB::table('message_deliveries')->insert($foreign + [
                    'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'conversation_id' => $a['conversation']->id, 'channel_id' => $a['channel']->id,
                    'message_id' => $messageOf($a), 'reference' => (string) Str::uuid(), 'origin' => 'ai',
                ]), [['message_id' => $messageOf($b)], ['conversation_id' => $b['conversation']->id], ['channel_id' => $b['channel']->id], ['shop_id' => $b['shop']->id]]),
            ),
            'audit_logs(B shop)' => fn () => DB::table('audit_logs')->insert([
                'tenant_id' => $a['tenant']->id, 'shop_id' => $b['shop']->id, 'actor_type' => 'system', 'event' => 'test', 'created_at' => $now,
            ]),
        ];

        foreach ($crossTenantInserts as $label => $insert) {
            $this->assertMysqlError(1452, $insert, $label);
        }
    }

    public function test_history_columns_point_to_users_so_they_never_block_removing_a_member(): void
    {
        $a = $this->seedTenantFixture('h');
        $now = now();
        $policy = ['tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'created_at' => $now, 'updated_at' => $now];
        $payment = $policy + ['order_id' => $a['order']->id, 'method' => 'bkash'];

        $this->assertMysqlError(1452, fn () => DB::table('shop_policies')->insert($policy + ['updated_by_user_id' => 999999]), 'shop_policies(unknown updater)');
        $this->assertMysqlError(1452, fn () => DB::table('order_payment_submissions')->insert($payment + ['verified_by_user_id' => 999999]), 'order_payment_submissions(unknown verifier)');

        DB::table('shop_policies')->insert($policy + ['updated_by_user_id' => $a['user']->id]);
        DB::table('order_payment_submissions')->insert($payment + ['verified_by_user_id' => $a['user']->id]);

        // The current assignee is not history: it needs a membership, and holds it until the chat is unassigned.
        DB::table('conversations')->where('id', $a['conversation']->id)->update(['assigned_user_id' => $a['user']->id]);
        $this->assertMysqlError(1451, fn () => DB::table('tenant_memberships')->where('id', $a['membership']->id)->delete(), 'membership with an assigned chat');
        DB::table('conversations')->where('id', $a['conversation']->id)->update(['assigned_user_id' => null]);

        $this->assertSame(1, DB::table('tenant_memberships')->where('id', $a['membership']->id)->delete());
        $this->assertSame($a['user']->id, (int) DB::table('shop_policies')->where('shop_id', $a['shop']->id)->value('updated_by_user_id'));
        $this->assertSame($a['user']->id, (int) DB::table('order_payment_submissions')->where('order_id', $a['order']->id)->value('verified_by_user_id'));

        // The person stays on record while their history exists: once per history column.
        $this->assertMysqlError(1451, fn () => DB::table('users')->where('id', $a['user']->id)->delete(), 'user with policy and payment history');
        DB::table('shop_policies')->where('shop_id', $a['shop']->id)->delete();
        $this->assertMysqlError(1451, fn () => DB::table('users')->where('id', $a['user']->id)->delete(), 'user with payment history');
    }

    public function test_unique_dedup_constraints_and_p05_non_unique_phone_at_mysql_layer(): void
    {
        $a = $this->seedTenantFixture('u');
        $now = now();

        // P05: duplicate phone in same tenant MUST be allowed (warning, never DB rejection).
        $dupCustomer = Customer::query()->create(['tenant_id' => $a['tenant']->id, 'normalized_phone' => '+8801711000001', 'display_name' => 'Family']);
        $this->assertNotSame($a['customer']->id, $dupCustomer->id);

        // Unique dedup keys MUST reject duplicates with MySQL 1062.
        $this->assertMysqlError(1062, fn () => DB::table('channels')->insert([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'type' => 'messenger',
            'name' => 'Dup', 'external_identifier' => 'page-u', 'status' => 'active', 'connection' => 'confirmed', 'created_at' => $now, 'updated_at' => $now,
        ]), 'channels(type, active_identifier)');

        DB::table('webhook_events')->insert([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'product_source_id' => $a['source']->id,
            'event_source' => 'external_sync', 'external_event_id' => 'sync-1', 'verification_status' => 'verified',
            'payload_hash' => str_repeat('b', 64), 'received_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->assertMysqlError(1062, fn () => DB::table('webhook_events')->insert([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'product_source_id' => $a['source']->id,
            'event_source' => 'external_sync', 'external_event_id' => 'sync-1', 'verification_status' => 'verified',
            'payload_hash' => str_repeat('b', 64), 'received_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]), 'webhook_events(source dedup)');

        $apologyKey = "handoff_apology:{$a['conversation']->id}:ep-1";
        DB::table('messages')->insert([
            'sent_at_ms' => 1, 'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'conversation_id' => $a['conversation']->id,
            'role' => 'system', 'body' => 'Sorry', 'client_message_id' => $apologyKey, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->assertMysqlError(1062, fn () => DB::table('messages')->insert([
            'sent_at_ms' => 1, 'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'conversation_id' => $a['conversation']->id,
            'role' => 'system', 'body' => 'Sorry dup', 'client_message_id' => $apologyKey, 'created_at' => $now, 'updated_at' => $now,
        ]), 'messages(handoff apology client_message_id)');

        $this->assertMysqlError(1062, fn () => DB::table('orders')->insert([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'conversation_id' => $a['conversation']->id,
            'idempotency_key' => 'idem-u', 'subtotal' => '850.00', 'delivery_charge' => '0.00', 'cod_fee' => '0.00', 'grand_total' => '850.00', 'due_amount' => '850.00',
            'payment_method' => 'cod', 'customer_name' => 'Dup', 'normalized_phone' => '+8801711000001',
            'delivery_address' => 'Dhaka', 'created_at' => $now, 'updated_at' => $now,
        ]), 'orders(idempotency_key)');
    }

    public function test_p07_order_and_product_restrict_on_delete_at_mysql_layer(): void
    {
        $a = $this->seedTenantFixture('r');
        OrderItem::query()->create([
            'tenant_id' => $a['tenant']->id, 'order_id' => $a['order']->id, 'product_id' => $a['product']->id,
            'product_variant_id' => $a['variant']->id, 'product_name_snapshot' => 'Prod r',
            'unit_price' => '850.00', 'quantity' => 1, 'line_total' => '850.00',
        ]);

        $this->assertMysqlError(1451, fn () => DB::table('orders')->where('id', $a['order']->id)->delete(), 'orders ON DELETE RESTRICT');
        $this->assertMysqlError(1451, fn () => DB::table('products')->where('id', $a['product']->id)->delete(), 'products ON DELETE RESTRICT');
    }

    public function test_models_encrypt_and_hide_credentials_with_zero_serialization_leak(): void
    {
        $a = $this->seedTenantFixture('s');

        $ai = AiProviderConfig::query()->create([
            'tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'provider' => 'gemini', 'encrypted_api_key' => 'fake-test-ai-key',
        ]);
        $channel = Channel::query()->findOrFail($a['channel']->id);
        $channel->update(['encrypted_credentials' => 'fake-test-page-token']);
        $source = ProductSource::query()->findOrFail($a['source']->id);
        $source->update(['encrypted_api_token' => 'fake-test-api-token', 'encrypted_webhook_secret' => 'fake-test-hmac-secret']);
        $conv = Conversation::query()->findOrFail($a['conversation']->id);
        $conv->update(['visitor_token_hash' => hash('sha256', 'fake-visitor')]);

        $rawAi = DB::table('ai_provider_configs')->where('id', $ai->id)->value('encrypted_api_key');
        $this->assertNotSame('fake-test-ai-key', $rawAi);
        $this->assertSame('fake-test-ai-key', $ai->fresh()->encrypted_api_key);

        $serialized = json_encode([$ai->toArray(), $channel->fresh()->toArray(), $source->fresh()->toArray(), $conv->fresh()->toArray()]);
        $this->assertStringNotContainsString('fake-test-ai-key', (string) $serialized);
        $this->assertStringNotContainsString('fake-test-page-token', (string) $serialized);
        $this->assertStringNotContainsString('fake-test-api-token', (string) $serialized);
        $this->assertStringNotContainsString('fake-test-hmac-secret', (string) $serialized);
        $this->assertStringNotContainsString('visitor_token_hash', (string) $serialized);

        $log = AuditLog::query()->create(['tenant_id' => $a['tenant']->id, 'shop_id' => $a['shop']->id, 'actor_type' => 'system', 'event' => 'schema.verified']);
        $this->assertSame($a['tenant']->id, $log->tenant->id);
        $this->assertSame($a['shop']->id, $log->shop->id);
    }

    /** @return list<string> */
    private function currentTableNames(): array
    {
        $rows = DB::select('SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()');

        return array_values(array_map(static fn (object $row): string => (string) $row->name, $rows));
    }
}
