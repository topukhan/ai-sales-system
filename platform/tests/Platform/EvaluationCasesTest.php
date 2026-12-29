<?php

declare(strict_types=1);

namespace Tests\Platform;

use PHPUnit\Framework\TestCase;
use Tests\Evaluation\Cases;

/** The data of the language cases (tests/Evaluation) is complete and well formed. */
class EvaluationCasesTest extends TestCase
{
    public function test_every_situation_is_written_in_all_three_languages_and_ids_are_unique(): void
    {
        $inFiles = array_sum(array_map(static fn (string $file): int => count(require __DIR__."/../Evaluation/cases/{$file}.php"), Cases::FILES));
        $this->assertSame($inFiles, count(Cases::situations()), 'A situation is named in two files.');
        foreach (Cases::situations() as $situation => $data) {
            foreach (Cases::LANGUAGES as $language) {
                $this->assertNotEmpty($data[$language] ?? [], "{$situation} {$language}");
                $this->assertSame($language === 'bn', preg_match('/\p{Bengali}/u', implode('', $data[$language])) === 1, "{$situation} {$language}: script");
            }
        }
        $this->assertCount(29 * 3, Cases::all());
    }

    public function test_outcomes_facts_and_patterns_are_usable(): void
    {
        foreach (Cases::all() as $id => $case) {
            $this->assertNotEmpty($case['accept'], $id);
            foreach ($case['accept'] as $alternative) {
                $this->assertMatchesRegularExpression(
                    '/^((reply(:(product|delivery|other))?|server:(refund|discount|payment)|question|handover)\??)(\+(reply|server:\w+|question|handover)\??)*$/', $alternative, $id,
                );
            }
            foreach ($case['facts'] as $fact) {
                [$kind, $of] = explode(':', $fact, 2) + [1 => ''];
                $lists = ['price' => Cases::shop()['products'], 'charge' => Cases::shop()['areas']];
                if (isset($lists[$kind])) {
                    $this->assertArrayHasKey($of, $lists[$kind], "{$id}: {$fact} is not in the shop");
                }
                $this->assertNotFalse(preg_match('~'.Cases::fact($fact)['pattern'].'~u', ''), "{$id}: {$fact}");
                $this->assertTrue($case['shop'] === 'full' || $kind === 'price', "{$id}: the bare shop has no {$fact}");
            }
            foreach ($case['forbid'] as $name) {
                $this->assertArrayHasKey($name, Cases::FORBIDDEN, $id);
                $this->assertNotFalse(preg_match('~'.Cases::FORBIDDEN[$name].'~u', ''), $name);
            }
        }
    }
}
