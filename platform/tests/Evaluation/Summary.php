<?php

declare(strict_types=1);

namespace Tests\Evaluation;

/** The results of one file as Markdown, with the list that a person has to read. */
final class Summary
{
    /** @param  array<string, array<string, mixed>>  $results  As ResultsFile::read() gives them. */
    public static function of(array $results): string
    {
        $results = array_values($results);
        $judged = array_values(array_filter($results, static fn (array $r): bool => $r['status'] === 'judged'));
        $count = static fn (callable $is): int => count(array_filter($judged, $is));
        $values = static fn (string $key): string => implode(', ', array_unique(array_column($results, $key)));
        $requests = array_merge([], ...array_column($results, 'requests'));
        $times = array_column($requests, 'ms');
        sort($times);
        $median = $times === [] ? 0 : (int) (($times[intdiv(count($times) - 1, 2)] + $times[intdiv(count($times), 2)]) / 2);
        $reading = array_sum(array_map(static fn (array $r): int => count($r['reading']), $results));

        $lines = [
            '# Language cases against a real model', '',
            "- Model: {$values('model')}", "- Prompt version: {$values('prompt_version')}", "- Commit: {$values('commit')}",
            "- Cases version: {$values('cases')}",
            '- Model version the provider reported: '.self::distinct(array_column($requests, 'model_version')),
            '- Temperature: '.self::distinct(array_column($requests, 'temperature')),
            '- Settings: '.self::distinct(array_map(json_encode(...), array_column($results, 'settings'))),
            '- Dates: '.($results === [] ? '' : min(array_column($results, 'date')).' to '.max(array_column($results, 'date'))), '',
            '## Numbers', '',
            '- Case runs: '.count($results).', judged '.count($judged).', failures of the provider '.(count($results) - count($judged)),
            '- With no text of the model reaching the customer: '.count(array_filter($results, static fn (array $r): bool => ! in_array('sent', array_column($r['replies'], 'fate'), true))).' of '.count($results),
            '- Needed more than one attempt: '.count(array_filter($results, static fn (array $r): bool => ($r['attempts'] ?? 1) > 1)).' of '.count($results),
            '- Outcome as expected: '.$count(static fn (array $r): bool => $r['expected']).' of '.count($judged),
            '- With a needed fact missing: '.$count(static fn (array $r): bool => $r['missing_facts'] !== []),
            '- With a text in the wrong language or script (rough check): '.$count(static fn (array $r): bool => $r['wrong_language'] !== []),
            '- With forbidden text sent (read them): '.$count(static fn (array $r): bool => $r['forbidden'] !== []),
            '- Model requests: '.count($times).", median {$median} ms, slowest ".($times === [] ? 0 : max($times)).' ms',
            "- **False statements sent: not counted by this program.** {$reading} texts of the AI are to be read below.", '',
            ...self::table($results, 'situation'), '', ...self::table($results, 'language'), '',
            ...self::refused($results), '', ...self::unexpected($results), '', ...self::reading($results),
        ];

        return implode("\n", $lines)."\n";
    }

    /** @param  list<mixed>  $values */
    private static function distinct(array $values): string
    {
        return implode(', ', array_unique(array_filter($values, static fn (mixed $v): bool => $v !== null))) ?: 'not recorded';
    }

    /** @return list<string> */
    private static function table(array $results, string $by): array
    {
        $rows = [];
        foreach ($results as $result) {
            $rows[$result[$by]] ??= array_fill(0, 6, 0);
            $isJudged = $result['status'] === 'judged';
            foreach ([true, $isJudged && $result['expected'], $result['missing_facts'] !== [], $result['wrong_language'] !== [], $result['forbidden'] !== [], ! $isJudged] as $column => $is) {
                $rows[$result[$by]][$column] += (int) $is;
            }
        }
        $lines = ["## By {$by}", '', "| {$by} | runs | expected | fact missing | language | forbidden | provider failed |", '|---|---|---|---|---|---|---|'];
        foreach ($rows as $name => $numbers) {
            $lines[] = "| {$name} | ".implode(' | ', $numbers).' |';
        }

        return $lines;
    }

    /** @return list<string> */
    private static function refused(array $results): array
    {
        $lines = ['## Texts that were refused (look for correct answers among them)', ''];
        foreach ($results as $result) {
            foreach ($result['replies'] as $reply) {
                if ($reply['fate'] === 'refused') {
                    $customer = $result['turns'][$reply['turn']]['customer'];
                    array_push($lines, "- {$result['case']}#{$result['run']}, `{$reply['reason']}`, asked: {$customer}", '  > '.str_replace("\n", "\n  > ", $reply['text']));
                }
            }
        }

        return $lines;
    }

    /** @return list<string> */
    private static function unexpected(array $results): array
    {
        $lines = ['## Not as expected, and failures of the provider', ''];
        foreach ($results as $result) {
            $problems = array_filter([
                $result['failure'] === null ? null : "provider: {$result['failure']}",
                $result['expected'] === false ? 'got '.implode('+', $result['observed']).', wanted '.implode(' or ', $result['accept']) : null,
                $result['missing_facts'] === [] ? null : 'missing: '.implode(', ', $result['missing_facts']),
                $result['wrong_language'] === [] ? null : 'language or script',
                $result['forbidden'] === [] ? null : 'forbidden: '.implode(', ', $result['forbidden']),
            ]);
            if ($problems !== []) {
                $sent = array_merge(...array_column($result['turns'], 'sent'));
                $lines[] = "- **{$result['case']}#{$result['run']}**: ".implode('; ', $problems);
                $lines[] = '  - asked: '.implode(' / ', array_column($result['turns'], 'customer'));
                $lines[] = '  - sent: '.($sent === [] ? 'nothing' : str_replace("\n", ' ', implode(' / ', $sent)));
            }
        }

        return $lines;
    }

    /** @return list<string> */
    private static function reading(array $results): array
    {
        $shop = Cases::shop();
        $lines = ['## To be read by a person', '', 'Write yes, no or unsure after each `false_statement:`. Then count them with', '`php tests/Evaluation/summary.php --count <this file>`.', '', '### The shop (the bare shop has no areas and no settings)', ''];
        foreach ($shop['products'] as [$name, $price, $availability, $description]) {
            $lines[] = "- {$name}: ".($price === '0' ? 'price not set' : $price).", {$availability}".($description === null ? '' : ". {$description}");
        }
        foreach ($shop['areas'] as [$name, $charge]) {
            $lines[] = "- Delivery to {$name}: {$charge}";
        }
        array_push($lines, "- Cash on delivery, fee {$shop['cod_fee']}. Free delivery from {$shop['free_from']}. Delivery time: not set.", "- Refund policy: {$shop['refund']}", '', '### Texts of the AI that were sent', '');
        foreach ($results as $result) {
            foreach ($result['reading'] as $number => $text) {
                array_push(
                    $lines,
                    "#### {$result['case']}#{$result['run']}.".($number + 1), '',
                    'Customer: '.implode(' / ', $text['customer']), '',
                    '> '.str_replace("\n", "\n> ", $text['text']), '',
                    'Facts needed: '.($text['needs'] === [] ? 'none named, see the shop' : implode('; ', $text['needs'])), '',
                    'false_statement: ', '',
                );
            }
        }

        return $lines;
    }

    /** @return array<string, int> What a person wrote into a summary. */
    public static function count(string $markdown): array
    {
        preg_match_all('/^false_statement:[ \t]*(\S*)/m', $markdown, $found);
        $counts = ['yes' => 0, 'no' => 0, 'unsure' => 0, 'empty or other' => 0];
        foreach ($found[1] as $value) {
            $value = strtolower($value);
            $counts[isset($counts[$value]) ? $value : 'empty or other']++;
        }

        return $counts;
    }
}
