<?php

declare(strict_types=1);

namespace Tests\Platform;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** `npm run type-check`, the command CI runs for the merchant screens. Needs `npm ci`. */
class TypeCheckTest extends TestCase
{
    private const APP = __DIR__.'/../..';

    public function test_the_merchant_screens_pass_and_ci_runs_the_check(): void
    {
        $check = $this->typeCheck();
        $this->assertSame(0, $check->getExitCode(), $check->getOutput().$check->getErrorOutput());

        $this->assertMatchesRegularExpression('/^\s+run: npm run type-check$/m', (string) file_get_contents(self::APP.'/../.github/workflows/ci.yml'));
        $this->assertFileExists(self::APP.'/resources/js/merchant/inbox/InboxPage.vue');
        $this->assertFileExists(self::APP.'/resources/js/merchant/orders/OrdersPage.vue');
    }

    /** @return array<string, array{string, string, string}> A line of the inbox, the mistake in it, and the error. */
    public static function mistakes(): array
    {
        return [
            'a value that may be missing' => ['import type { Message } from \'./types\';', "\nconst broken: string = null;", 'TS2322'],
            'in the script' => ['import type { Message } from \'./types\';', "\nconst broken: number = roleLabel('customer');", 'TS2322'],
            'in the template' => ['{{ message.body }}', '{{ message.boddy }}', 'TS2551'],
        ];
    }

    #[DataProvider('mistakes')]
    public function test_a_type_error_in_a_screen_fails_the_check(string $line, string $mistake, string $error): void
    {
        // The broken copy is outside the source, so that nobody else can meet it. It uses the real files and settings.
        $app = (string) realpath(self::APP);
        $name = 'BrokenOnPurpose'.getmypid();
        $copy = "{$app}/storage/framework/testing/{$name}.vue";
        $settings = "{$app}/storage/framework/testing/{$name}.json";
        $screen = (string) file_get_contents("{$app}/resources/js/merchant/inbox/MessageItem.vue");
        $this->assertStringContainsString($line, $screen);
        $broken = str_replace($line, str_starts_with($mistake, "\n") ? $line.$mistake : $mistake, $screen);

        try {
            file_put_contents($copy, str_replace("from './", "from '../../../resources/js/merchant/inbox/", $broken));
            file_put_contents($settings, json_encode(['extends' => "{$app}/tsconfig.json", 'include' => [$copy]], JSON_THROW_ON_ERROR));
            $check = $this->typeCheck('-p', $settings);
        } finally {
            @unlink($copy);
            @unlink($settings);
        }

        $this->assertNotSame(0, $check->getExitCode());
        $this->assertStringContainsString("{$name}.vue", $check->getOutput());
        // Exactly this mistake: a copy that cannot find its imports would fail for another reason.
        $this->assertSame(1, substr_count($check->getOutput(), 'error TS'), $check->getOutput());
        $this->assertStringContainsString($error, $check->getOutput());
    }

    private function typeCheck(string ...$arguments): Process
    {
        $process = new Process(['npm', 'run', 'type-check', '--', ...$arguments], self::APP);
        $process->setTimeout(120);
        $process->run();

        return $process;
    }
}
