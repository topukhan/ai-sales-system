<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Infrastructure\Database\DatabaseVersionGuard;

class MigrationCycleTest extends CommandLineTestCase
{
    public function test_empty_database_migrates_rolls_back_and_migrates_again_without_any_v1_table(): void
    {
        $this->assertSame([], $this->database->tables());

        $this->assertSucceeded($this->database->artisan(false, ['migrate', '--force']));
        $this->assertSame($this->expectedTables(legacyMode: false), $this->database->tables());
        $first = array_column($this->database->snapshot(), 'definition');

        $this->assertSucceeded($this->database->artisan(false, ['migrate:rollback', '--force']));
        $this->assertSame(['migrations'], $this->database->tables());

        $this->assertSucceeded($this->database->artisan(false, ['migrate', '--force']));
        $this->assertSame($this->expectedTables(legacyMode: false), $this->database->tables());
        $this->assertSame(
            $this->withoutCounters($first),
            $this->withoutCounters(array_column($this->database->snapshot(), 'definition')),
        );

        $this->assertSame([], array_values(array_intersect($this->database->tables(), DatabaseVersionGuard::LEGACY_ONLY_TABLES)));
    }

    public function test_every_v2_migration_rolls_back_on_its_own(): void
    {
        $this->assertSucceeded($this->database->artisan(false, ['migrate', '--force']));
        $steps = count(glob(DatabaseVersionGuard::migrationPath(false).'/*.php') ?: []);
        $this->assertGreaterThan(0, $steps);

        for ($step = 1; $step <= $steps; $step++) {
            $before = array_column($this->database->snapshot(), 'definition');
            $this->assertSucceeded($this->database->artisan(false, ['migrate:rollback', '--step=1', '--force']));
            // A migration that only changes tables removes none, so the definitions are compared.
            $after = array_column($this->database->snapshot(), 'definition');
            $this->assertNotSame($this->withoutCounters($before), $this->withoutCounters($after), "Rollback step {$step} changed nothing.");
        }

        $this->assertSame(self::SHARED_TABLES, $this->database->tables());
    }

    public function test_an_order_confirmed_before_the_customers_yes_was_kept_stays_valid(): void
    {
        $this->assertSucceeded($this->database->artisan(false, ['migrate', '--force']));
        // Back to before the yes was kept: the two newest migrations.
        $this->assertSucceeded($this->database->artisan(false, ['migrate:rollback', '--step=2', '--force']));
        $this->database->execute('SET FOREIGN_KEY_CHECKS=0');
        $this->database->execute('INSERT INTO orders (tenant_id, shop_id, conversation_id, idempotency_key, status, subtotal, grand_total, due_amount,'
            ." payment_method, customer_name, normalized_phone, delivery_address) VALUES (1, 1, 1, 'old', 'confirmed', 100, 100, 100, 'cod', 'Old', '+8801711000000', 'Dhaka')");

        $this->assertSucceeded($this->database->artisan(false, ['migrate', '--force']));

        $row = $this->database->select('SELECT status, customer_yes_source, customer_confirmed_at, quote_id FROM orders')[0];
        $this->assertSame(['confirmed', null, null, null], array_values($row));
        // Only rows from before are excused: a new confirmed order still needs the customer's yes.
        $this->expectExceptionMessage('ck_ord_confirmed_yes');
        $this->database->execute('INSERT INTO orders (tenant_id, shop_id, conversation_id, idempotency_key, status, subtotal, delivery_charge, cod_fee, grand_total,'
            ." due_amount, payment_method, customer_name, normalized_phone, delivery_address) VALUES (1, 1, 1, 'new', 'confirmed', 100, 0, 0, 100, 100, 'cod', 'New', '+8801711000001', 'Dhaka')");
    }

    /** The guard recognises a version by fixed names. This fails when a migration adds or drops a table without updating them. */
    public function test_guard_tables_are_exactly_the_tables_only_one_version_has(): void
    {
        $this->assertSucceeded($this->database->artisan(false, ['migrate', '--force']));
        $platform = $this->database->tables();
        $this->assertSucceeded($this->database->artisan(false, ['db:wipe', '--force']));
        $this->assertSucceeded($this->database->artisan(true, ['migrate', '--force']));
        $legacy = $this->database->tables();

        $this->assertEqualsCanonicalizing(array_values(array_diff($platform, $legacy)), DatabaseVersionGuard::PLATFORM_ONLY_TABLES);
        $this->assertEqualsCanonicalizing(array_values(array_diff($legacy, $platform)), DatabaseVersionGuard::LEGACY_ONLY_TABLES);
    }

    /**
     * @param  list<string>  $definitions
     * @return list<string>
     */
    private function withoutCounters(array $definitions): array
    {
        return array_map(static fn (string $sql): string => (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', $sql), $definitions);
    }
}
