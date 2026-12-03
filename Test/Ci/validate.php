<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * CI only: the validation table for the synthetic catalog. Compares the module's report
 * (bin/magento chooza:arc:report --items) with the expected statuses written by the
 * catalog generator from its own decisions (never by an evaluator).
 *
 *   php Test/Ci/validate.php <report.json> <expected.json.gz> <out.md>
 *
 * Store view syn_en is checked against the English items, syn_ar against the Arabic ones.
 * Exit 1 on any difference.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

// phpcs:disable -- CI script run from the command line, never loaded by Magento.

// Command line only: never run from a web request, even if vendor/ is reachable.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

[, $reportFile, $expectedFile, $outFile] = $argv + [null, null, null, null];
if (!$reportFile || !$expectedFile || !$outFile) {
    fwrite(STDERR, "Usage: php validate.php <report.json> <expected.json.gz> <out.md>\n");
    exit(2);
}
$report = json_decode((string) file_get_contents($reportFile), true);
$expected = json_decode((string) gzdecode((string) file_get_contents($expectedFile)), true);
$codes = $report['codes'] ?? [];

$lines = [];
$failed = false;
foreach (['en' => 'syn_en', 'ar' => 'syn_ar'] as $lang => $storeCode) {
    $storeId = array_search($storeCode, $codes, true);
    $store = $storeId !== false ? ($report['stores'][(string) $storeId] ?? null) : null;
    $lines[] = "### Synthetic catalog, store view $storeCode";
    $lines[] = '';
    if ($store === null) {
        $lines[] = "Store view $storeCode not in the report.";
        $failed = true;
        continue;
    }
    $actual = [];
    foreach ($store['items'] as $item) {
        $actual[$item['sku']] = $item['statuses'];
    }
    $want = array_filter($expected['items'], static fn ($sku) => strpos((string) $sku, $lang . '-') === 0, ARRAY_FILTER_USE_KEY);
    $rules = array_keys(reset($want) ?: []);
    $lines[] = '| Rule | Expected | Actual | Match |';
    $lines[] = '|---|---|---|---|';
    $mismatches = [];
    $total = 0;
    $ok = 0;
    foreach ($rules as $rule) {
        $e = [];
        $a = [];
        $matches = 0;
        foreach ($want as $sku => $statuses) {
            $w = $statuses[$rule];
            $g = $actual[$sku][$rule] ?? 'missing';
            $e[$w] = ($e[$w] ?? 0) + 1;
            $a[$g] = ($a[$g] ?? 0) + 1;
            if ($w === $g) {
                ++$matches;
            } elseif (count($mismatches) < 40) {
                $mismatches[] = "$rule $sku: expected $w, got $g";
            }
        }
        $total += count($want);
        $ok += $matches;
        $fmt = static function (array $c): string {
            $out = [];
            foreach (['pass', 'attention', 'fail', 'unknown', 'na', 'missing'] as $s) {
                if (!empty($c[$s])) {
                    $out[] = "$s {$c[$s]}";
                }
            }
            return implode(', ', $out);
        };
        $cell = $matches === count($want) ? "$matches/" . count($want) : "**$matches/" . count($want) . '**';
        $lines[] = "| $rule | {$fmt($e)} | {$fmt($a)} | $cell |";
    }
    $extra = array_diff(array_keys($actual), array_keys($want));
    $score = $store['summary']['score'];
    $wantScore = $expected['scores'][$lang] ?? null;
    $lines[] = '';
    $lines[] = "$storeCode: $ok/$total statuses match. Catalog score: expected $wantScore, actual $score.";
    if ($extra !== []) {
        $lines[] = 'Not expected: ' . implode(', ', array_slice(array_values($extra), 0, 20));
    }
    if ($mismatches !== []) {
        $lines[] = '';
        $lines[] = 'Differences (first 40):';
        foreach ($mismatches as $m) {
            $lines[] = "- $m";
        }
    }
    $lines[] = '';
    if ($ok !== $total || $extra !== [] || $score !== $wantScore) {
        $failed = true;
    }
}
file_put_contents($outFile, implode("\n", $lines) . "\n");
echo implode("\n", $lines), "\n";
exit($failed ? 1 : 0);
