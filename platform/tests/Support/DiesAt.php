<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use LogicException;

/**
 * Kills this process, as a power cut would, right after a named step. It watches the statements from outside: the
 * application has no such hook, and this class is not part of what is installed on a server.
 */
final class DiesAt
{
    /** The step is reached with the first statement that contains all of these. */
    private const STATEMENTS = [
        'event' => ['insert into `webhook_events`'],
        'order' => ['insert into `orders`'],
        'attempt' => ['update `webhook_events` set', '`attempts`'],
        'message' => ['insert into `messages`', 'customer'],
        'claim' => ['update `conversations` set', '`turn_claim`', '`turn_claimed_until`'],
        'reply' => ['insert into `messages`', 'assistant'],
        'question' => ['insert into `merchant_questions`'],
        'outage' => ['insert into `messages`', 'ai_outage'],
        'answer' => ['insert into `messages`', '`answers_question_id`'],
        'apology' => ['insert into `messages`', 'handoff_apology'],
        'sending' => ['update `message_deliveries` set', '"sending"'],
        'sent' => ['update `message_deliveries` set', '"sent"'],
        'waiting' => ['update `conversations` set', 'waiting_merchant'],
    ];

    /** @param  string  $point  "message written": before its transaction commits. "message saved": right after. */
    public static function point(Application $app, string $point): void
    {
        if (! $app->environment('testing')) {
            throw new LogicException('Only tests may kill the application.');
        }

        [$step, $when] = explode(' ', $point);
        $reached = false;
        $app->make('events')->listen(QueryExecuted::class, static function (QueryExecuted $query) use ($step, $when, &$reached): void {
            $statement = $query->sql.' '.json_encode($query->bindings);
            foreach (self::STATEMENTS[$step] as $part) {
                if (! str_contains($statement, $part)) {
                    return;
                }
            }
            $reached = true;
            if ($when === 'written') {
                posix_kill(posix_getpid(), SIGKILL);
            }
        });
        $app->make('events')->listen(TransactionCommitted::class, static function (TransactionCommitted $event) use (&$reached): void {
            if ($reached && $event->connection->transactionLevel() === 0) {
                posix_kill(posix_getpid(), SIGKILL);
            }
        });
    }
}
