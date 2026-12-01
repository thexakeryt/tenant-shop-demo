<?php

declare(strict_types=1);

/*
 * Reads a PHPUnit Clover report, prints line coverage for app/ in total and per directory as a
 * Markdown table (CI appends it to $GITHUB_STEP_SUMMARY) and exits 1 below the threshold.
 *
 * Usage: php .github/scripts/coverage-summary.php build/clover.xml 85
 */
[$script, $file, $threshold] = $argv + [null, 'build/clover.xml', '0'];
$xml = simplexml_load_file($file) ?: exit("Cannot read {$file}\n");
$root = rtrim((string) realpath(__DIR__.'/../..'), '/').'/';

$dirs = [];
foreach ($xml->xpath('//file') ?: [] as $node) {
    $path = str_replace($root, '', (string) $node['name']);
    if (! str_starts_with($path, 'app/')) {
        continue;
    }
    $dir = dirname($path);
    $dirs[$dir] ??= [0, 0];
    $dirs[$dir][0] += (int) $node->metrics['statements'];
    $dirs[$dir][1] += (int) $node->metrics['coveredstatements'];
}
ksort($dirs);

$percent = fn (int $all, int $covered): float => $all === 0 ? 100.0 : round(100 * $covered / $all, 1);
$total = [array_sum(array_column($dirs, 0)), array_sum(array_column($dirs, 1))];
$totalPercent = $percent(...$total);

echo "### Line coverage of app/: {$totalPercent} % (threshold {$threshold} %)\n\n";
echo "| Directory | Lines | Covered | % |\n|---|---:|---:|---:|\n";
foreach ($dirs as $dir => [$all, $covered]) {
    echo "| `{$dir}` | {$all} | {$covered} | {$percent($all, $covered)} |\n";
}
echo "| **app/** | **{$total[0]}** | **{$total[1]}** | **{$totalPercent}** |\n";

if ($totalPercent < (float) $threshold) {
    fwrite(STDERR, "Line coverage {$totalPercent} % is below the threshold of {$threshold} %\n");
    exit(1);
}
