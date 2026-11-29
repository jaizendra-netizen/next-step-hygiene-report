<?php
declare(strict_types=1);
require __DIR__ . '/../src/NextStepHygieneReport.php';
use OneGTMLab\NextStepHygieneReport\NextStepHygieneReport as R;

$fail = 0;
function check(string $name, bool $ok): void { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) { $fail++; } }
function parseError(string $csv): string { try { R::parseCsv($csv); } catch (InvalidArgumentException $e) { return $e->getMessage(); } return ''; }
$H = "deal_id,owner,next_step,next_step_date\n";

// The sample file with --today 2026-01-15, hand-checked (10 deals):
//  D01 overdue (2026-01-10, 5 days), D02 due today, D03 no next step, D04 scheduled (01-20),
//  D05 no date, D06 overdue (2026-01-01, 14 days), D07 scheduled (02-01), D08 overdue (01-13, 2 days),
//  D09 no date, D10 no next step (the date 2026-01-18 is ignored because the text is empty).
//  Counts: no next step 2, no date 2, overdue 3, due today 1, scheduled 2 = 10; shares 20.0, 20.0, 30.0, 10.0, 20.0
//  Needing attention: D01 D03 D05 D06 D08 D09 D10 = 7 of 10 = 70.0
//  Days overdue: (5 + 14 + 2) / 3 = 7.0, maximum 14
//  Owners: Gamma 3 deals, 3 attention (100.0); Alpha 3 deals, 2 (66.7); Beta 4 deals, 2 (50.0)
$res = R::analyze(R::parseCsv((string) file_get_contents(__DIR__ . '/../sample.csv')), '2026-01-15');
check('sample: 10 deals', $res['deals'] === 10);
check('sample: state counts 2, 2, 3, 1, 2', array_values($res['counts']) === [2, 2, 3, 1, 2]);
check('sample: shares 20.0, 20.0, 30.0, 10.0, 20.0', array_map([R::class, 'pct'], array_values($res['shares'])) === ['20.0%', '20.0%', '30.0%', '10.0%', '20.0%']);
check('sample: 7 of 10 need attention, 70.0%', $res['attention_total'] === 7 && R::pct($res['attention_share']) === '70.0%');
check('sample: average days overdue 7.0, maximum 14', sprintf('%.1f', $res['overdue_avg']) === '7.0' && $res['overdue_max'] === 14);
check('sample: owners sorted by attention desc then name', array_column($res['owners'], 'owner') === ['Gamma', 'Alpha', 'Beta']);
check('sample: owner shares 100.0, 66.7, 50.0', array_map(static fn($o) => R::pct($o['share']), $res['owners']) === ['100.0%', '66.7%', '50.0%']);
check('sample: attention list in file order', array_column($res['attention_list'], 'deal_id') === ['D01', 'D03', 'D05', 'D06', 'D08', 'D09', 'D10']);
check('sample: D10 is "no next step" although it has a date', $res['attention_list'][6]['state'] === 'no next step');
check('sample: D01 is overdue', $res['attention_list'][0]['state'] === 'overdue');

// A different today moves the deals between states.
$moved = R::analyze(R::parseCsv((string) file_get_contents(__DIR__ . '/../sample.csv')), '2026-01-10');
check('today 2026-01-10: D01 is due today, D06 overdue by 9, D08 scheduled', $moved['counts']['due today'] === 1 && $moved['counts']['overdue'] === 1 && $moved['overdue_max'] === 9);
$none = R::analyze(R::parseCsv($H . "A,Zed,Call,2099-01-01\n"), '2026-01-15');
check('nothing overdue: averages are null and the text says so', $none['overdue_avg'] === null && str_contains(R::render($none), 'days overdue: none overdue'));
check('only the first 10 attention deals are listed', count(R::analyze(R::parseCsv($H . implode('', array_map(static fn($i) => "D$i,Zed,,\n", range(1, 12)))), '2026-01-15')['attention_list']) === 10);
check('empty owner is grouped as (no owner)', R::analyze(R::parseCsv($H . "A,,,\n"), '2026-01-15')['owners'][0]['owner'] === '(no owner)');
check('date across a month and year end: 2025-12-31 is 15 days before 2026-01-15', R::analyze(R::parseCsv($H . "A,Zed,Call,2025-12-31\n"), '2026-01-15')['overdue_max'] === 15);
check('leap day counts: 2024-02-28 to 2024-03-01 is 2 days', R::analyze(R::parseCsv($H . "A,Zed,Call,2024-02-28\n"), '2024-03-01')['overdue_max'] === 2);
check('render shows the summary lines', str_contains(R::render($res), "needing attention (no next step, no date or overdue): 7 (70.0%)\ndays overdue: average 7.0, maximum 14.0\n"));

// Errors name the row.
check('bad date names the row', parseError($H . "A,Zed,Call,2026-01-10\nB,Zed,Call,2026-13-40\n") === "row 2 (deal B): bad next_step_date '2026-13-40', use yyyy-mm-dd");
check('bad date format', str_contains(parseError($H . "A,Zed,Call,tomorrow\n"), "bad next_step_date 'tomorrow'"));
check('a bad date is also caught when the text is empty', str_contains(parseError($H . "A,Zed,,31/12/2026\n"), "bad next_step_date '31/12/2026'"));
check('duplicate deal_id', parseError($H . "A,Zed,Call,\nA,Zed,Call,\n") === 'row 2 (deal A): deal_id appears twice (first at row 1)');
check('empty deal_id', parseError($H . ",Zed,Call,\n") === 'row 1: deal_id is empty');
check('missing columns listed', parseError("deal_id,owner\nA,Zed\n") === 'missing column(s): next_step, next_step_date');
check('wrong cell count', parseError($H . "A,Zed,Call\n") === 'row 1: expected 4 cells, found 3');
check('wrong cell count on a later row does not name the previous deal', parseError($H . "A,Zed,Call,\nB,Zed,Call\n") === 'row 2: expected 4 cells, found 3');
check('empty file', parseError('') === 'the file is empty');
check('header only', parseError($H) === 'the file has a header but no rows');
check('header order, case and BOM are free', count(R::parseCsv("\xEF\xBB\xBFNext_Step_Date,Next_Step,Owner,Deal_ID\n,Call,Zed,A\n")) === 1);

// --today values.
check('today 2026-01-15 ok, leap day ok', R::parseToday('2026-01-15') === '2026-01-15' && R::parseToday('2024-02-29') === '2024-02-29');
foreach (['2026-02-30', '2026-1-5', 'today', '', '15/01/2026', '2025-02-29'] as $bad) {
    $msg = '';
    try { R::parseToday($bad); } catch (InvalidArgumentException $e) { $msg = $e->getMessage(); }
    check("bad --today '$bad' rejected", $msg === "bad --today '$bad', use yyyy-mm-dd");
}

// CLI.
$bin = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/next-step-hygiene-report');
$sample = escapeshellarg(__DIR__ . '/../sample.csv');
exec($bin . ' ' . $sample . ' --today 2026-01-15 2>&1', $out, $code);
check('CLI exits 0 on the sample', $code === 0 && $out[0] === 'deals: 10, today: 2026-01-15 (from --today)' && $out[3] === 'overdue: 3 (30.0%)');
exec($bin . ' --today=2026-01-15 ' . $sample . ' 2>&1', $outB, $codeB);
check('CLI accepts --today=DATE before the file', $codeB === 0 && $outB === $out);
exec($bin . ' ' . $sample . ' 2>&1', $out2, $code2);
check('CLI exits 2 when --today is missing', $code2 === 2 && $out2 === ['error: --today yyyy-mm-dd is required']);
exec($bin . ' ' . $sample . ' --today 2026-02-30 2>&1', $out3, $code3);
check('CLI exits 1 on a bad --today', $code3 === 1 && $out3 === ["error: bad --today '2026-02-30', use yyyy-mm-dd"]);
$tmp = tempnam(sys_get_temp_dir(), 'nsh');
file_put_contents($tmp, $H . "A,Zed,Call,2026-99-99\n");
exec($bin . ' ' . escapeshellarg($tmp) . ' --today 2026-01-15 2>&1', $out4, $code4);
check('CLI exits 1 on a bad date and names the row', $code4 === 1 && $out4 === ["error: row 1 (deal A): bad next_step_date '2026-99-99', use yyyy-mm-dd"]);
unlink($tmp);
exec($bin . ' /no/such/file.csv --today 2026-01-15 2>&1', $out5, $code5);
check('CLI exits 2 on a missing file', $code5 === 2 && $out5 === ['error: cannot read /no/such/file.csv']);
exec($bin . ' 2>&1', $out6, $code6);
check('CLI exits 2 with usage when nothing is given', $code6 === 2 && str_starts_with($out6[0], 'usage:'));
exec($bin . ' ' . $sample . ' --today 2026-01-15 --bogus 2>&1', $out7, $code7);
check('CLI exits 2 on an unknown option', $code7 === 2 && $out7 === ['error: unknown option --bogus']);
exit($fail ? 1 : 0);
