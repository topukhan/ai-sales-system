<?php

declare(strict_types=1);

namespace Tests\Platform;

use App\Application\Audit\AuditedTransaction;
use App\Domain\Audit\AuditEntry;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\Tenancy\Exceptions\TeamChangeRejectedException;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use LogicException;
use PDOException;
use RuntimeException;

class AuditedTransactionTest extends PlatformTestCase
{
    private AuditedTransaction $transaction;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transaction = $this->app->make(AuditedTransaction::class);
        $this->tenant = Tenant::query()->create(['name' => 'Before', 'slug' => 'before']);
    }

    public function test_a_change_is_kept_and_its_result_returned(): void
    {
        $this->assertSame('done', $this->transaction->run(function (): string {
            $this->rename('After');

            return 'done';
        }));

        $this->assertSame('After', $this->tenant->fresh()->name);
        $this->assertSame(0, AuditLog::query()->count());
    }

    public function test_a_rejection_undoes_the_change_and_leaves_one_row(): void
    {
        $this->expectRejection(fn () => $this->transaction->run(function (): never {
            $this->rename('After');
            $this->reject('test.rejected');
        }));

        $this->assertSame('Before', $this->tenant->fresh()->name);
        $this->assertSame(['test.rejected'], $this->events());
    }

    public function test_the_row_is_written_when_no_transaction_can_undo_it(): void
    {
        $level = null;
        AuditLog::creating(function () use (&$level): void {
            $level = DB::transactionLevel();
        });

        $this->expectRejection(fn () => $this->transaction->run(fn () => $this->reject('test.rejected')));

        $this->assertSame(0, $level);
    }

    public function test_a_rejection_without_facts_and_any_other_error_leave_no_row(): void
    {
        $this->expectRejection(fn () => $this->transaction->run(fn () => throw new TeamChangeRejectedException('Bad input.')));
        try {
            $this->transaction->run(function (): never {
                $this->rename('After');
                throw new RuntimeException('Broken.');
            });
        } catch (RuntimeException $e) {
            $this->assertSame('Broken.', $e->getMessage());
        }

        $this->assertSame('Before', $this->tenant->fresh()->name);
        $this->assertSame([], $this->events());
    }

    public function test_it_refuses_to_start_inside_a_plain_transaction(): void
    {
        $ran = false;

        try {
            DB::transaction(function () use (&$ran): void {
                $this->transaction->run(function () use (&$ran): void {
                    $ran = true;
                });
            });
            $this->fail('It started.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('the audit row could be rolled back', $e->getMessage());
        }

        $this->assertFalse($ran);
        // The refusal leaves the helper usable.
        $this->transaction->run(fn () => $this->rename('After'));
        $this->assertSame('After', $this->tenant->fresh()->name);
    }

    public function test_a_rejection_inside_another_change_is_recorded_once_after_the_outermost_one(): void
    {
        $this->expectRejection(fn () => $this->transaction->run(function (): never {
            $this->rename('After');
            // Another service gets the helper from the container, not from this one.
            $this->app->make(AuditedTransaction::class)->run(fn () => $this->reject('test.inner'));
        }));

        $this->assertSame('Before', $this->tenant->fresh()->name);
        $this->assertSame(['test.inner'], $this->events());
    }

    public function test_a_caught_inner_rejection_is_recorded_whether_the_outer_change_succeeds_or_fails(): void
    {
        $this->transaction->run(function (): void {
            $this->expectRejection(fn () => $this->transaction->run(function (): never {
                $this->rename('Inner');
                $this->reject('test.first');
            }));
            Tenant::query()->create(['name' => 'Outer', 'slug' => 'outer']);
        });
        $this->assertSame('Before', $this->tenant->fresh()->name);
        $this->assertTrue(Tenant::query()->where('slug', 'outer')->exists());
        $this->assertSame(['test.first'], $this->events());

        $this->expectRejection(fn () => $this->transaction->run(function (): never {
            $this->expectRejection(fn () => $this->transaction->run(fn () => $this->reject('test.second')));
            $this->reject('test.third');
        }));
        $this->assertSame(['test.first', 'test.second', 'test.third'], $this->events());
    }

    public function test_a_change_repeated_after_a_deadlock_records_its_rejection_once(): void
    {
        $tries = 0;
        $work = function () use (&$tries): never {
            $tries++;
            try {
                $this->transaction->run(fn () => $this->reject('test.rejected'));
            } catch (TeamChangeRejectedException $e) {
                throw $tries === 1 ? new DeadlockException('Deadlock found when trying to get lock', 0, new PDOException) : $e;
            }
        };

        $this->expectRejection(fn () => $this->transaction->run($work));

        $this->assertSame(2, $tries);
        $this->assertSame(['test.rejected'], $this->events());
    }

    public function test_one_attempt_means_one_attempt(): void
    {
        $tries = 0;

        try {
            $this->transaction->run(function () use (&$tries): never {
                $tries++;
                throw new PDOException('Deadlock found when trying to get lock');
            }, attempts: 1);
        } catch (PDOException) {
        }

        $this->assertSame(1, $tries);
    }

    private function rename(string $name): void
    {
        Tenant::query()->whereKey($this->tenant->id)->update(['name' => $name]);
    }

    private function reject(string $event): never
    {
        throw new TeamChangeRejectedException('No.', new AuditEntry($this->tenant->id, $event, 'tenant', $this->tenant->id, null));
    }

    private function expectRejection(callable $work): void
    {
        try {
            $work();
        } catch (TeamChangeRejectedException) {
            return;
        }

        $this->fail('Expected a rejection.');
    }

    /** @return list<string> */
    private function events(): array
    {
        return AuditLog::query()->orderBy('id')->pluck('event')->all();
    }
}
