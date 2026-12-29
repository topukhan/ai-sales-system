<?php

declare(strict_types=1);

/*
 * php tests/Evaluation/summary.php <results.jsonl> [<summary.md>]   makes the summary
 * php tests/Evaluation/summary.php --count <summary.md>             counts what a person wrote into it
 */

use Tests\Evaluation\ResultsFile;
use Tests\Evaluation\Summary;

require __DIR__.'/../../vendor/autoload.php';

$arguments = array_slice($argv, 1);
$isCount = ($arguments[0] ?? '') === '--count';
$file = $arguments[$isCount ? 1 : 0] ?? '';
if (! is_file($file)) {
    fwrite(STDERR, "Give the path of the file. See the top of this script.\n");
    exit(1);
}
if ($isCount) {
    foreach (Summary::count((string) file_get_contents($file)) as $value => $number) {
        echo "{$value}: {$number}\n";
    }
    exit(0);
}
$target = $arguments[1] ?? preg_replace('/\.jsonl$/', '', $file).'.md';
// A summary may hold what a person wrote into it, so none is overwritten.
for ($number = 2; file_exists($target); $number++) {
    $target = preg_replace('/(-\d+)?\.md$/', '', $target)."-{$number}.md";
}
file_put_contents($target, Summary::of((new ResultsFile($file))->read()));
echo "{$target}\n";
