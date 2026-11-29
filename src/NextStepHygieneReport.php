<?php
declare(strict_types=1);

namespace OneGTMLab\NextStepHygieneReport;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Classifies each deal by its next step, against a "today" date you pass in.
 *
 * Input rows: deal_id, owner, next_step (free text, may be empty), next_step_date (yyyy-mm-dd, may be empty).
 * States, checked in this order:
 *   no next step  the text is empty (any date is ignored)
 *   no date       there is text but no date
 *   overdue       the date is before today
 *   due today     the date is today
 *   scheduled     the date is after today
 * "Needs attention" means no next step, no date or overdue. The tool never reads the clock.
 * Percentages are rounded to 1 decimal.
 */
final class NextStepHygieneReport
{
    public const COLUMNS = ['deal_id', 'owner', 'next_step', 'next_step_date'];
    public const STATES = ['no next step', 'no date', 'overdue', 'due today', 'scheduled'];
    public const ATTENTION = ['no next step', 'no date', 'overdue'];
    public const NO_OWNER = '(no owner)';

    /**
     * @return list<array{row:int,deal_id:string,owner:string,next_step:string,date:?string}>
     */
    public static function parseCsv(string $text): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        $fh = fopen('php://memory', 'r+');
        fwrite($fh, $text);
        rewind($fh);

        $header = null;
        $rows = [];
        $seen = [];
        $n = 0;
        while (($cells = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if ($cells === [null] || self::allBlank($cells)) {
                continue;
            }
            $cells = array_map(static fn($c) => trim((string) $c), $cells);
            if ($header === null) {
                $header = array_map('strtolower', $cells);
                $missing = array_values(array_diff(self::COLUMNS, $header));
                if ($missing) {
                    fclose($fh);
                    throw new InvalidArgumentException('missing column(s): ' . implode(', ', $missing));
                }
                continue;
            }
            $n++;
            $r = [];
            try {
                if (count($cells) !== count($header)) {
                    throw new InvalidArgumentException('expected ' . count($header) . ' cells, found ' . count($cells));
                }
                $r = array_combine($header, $cells);
                if ($r['deal_id'] === '') {
                    throw new InvalidArgumentException('deal_id is empty');
                }
                if ($r['next_step_date'] !== '' && !self::validDate($r['next_step_date'])) {
                    throw new InvalidArgumentException("bad next_step_date '" . $r['next_step_date'] . "', use yyyy-mm-dd");
                }
                if (isset($seen[$r['deal_id']])) {
                    throw new InvalidArgumentException('deal_id appears twice (first at row ' . $seen[$r['deal_id']] . ')');
                }
                $seen[$r['deal_id']] = $n;
            } catch (InvalidArgumentException $e) {
                fclose($fh);
                $who = isset($r['deal_id']) && $r['deal_id'] !== '' ? ' (deal ' . $r['deal_id'] . ')' : '';
                throw new InvalidArgumentException("row $n$who: " . $e->getMessage());
            }
            $rows[] = [
                'row' => $n,
                'deal_id' => $r['deal_id'],
                'owner' => $r['owner'] === '' ? self::NO_OWNER : $r['owner'],
                'next_step' => $r['next_step'],
                'date' => $r['next_step_date'] === '' ? null : $r['next_step_date'],
            ];
        }
        fclose($fh);
        if ($header === null) {
            throw new InvalidArgumentException('the file is empty');
        }
        if (!$rows) {
            throw new InvalidArgumentException('the file has a header but no rows');
        }
        return $rows;
    }

    /** Parses the --today value: a real date written yyyy-mm-dd. */
    public static function parseToday(string $v): string
    {
        if (!self::validDate($v)) {
            throw new InvalidArgumentException("bad --today '$v', use yyyy-mm-dd");
        }
        return $v;
    }

    /**
     * @param list<array{row:int,deal_id:string,owner:string,next_step:string,date:?string}> $rows
     * @return array<string,mixed>
     */
    public static function analyze(array $rows, string $today): array
    {
        $todayDt = self::dt($today);
        $counts = array_fill_keys(self::STATES, 0);
        $owners = [];
        $attention = [];
        $overdueDays = [];
        foreach ($rows as $r) {
            if ($r['next_step'] === '') {
                $state = 'no next step';
            } elseif ($r['date'] === null) {
                $state = 'no date';
            } elseif ($r['date'] < $today) {
                $state = 'overdue';
                $overdueDays[] = (int) $todayDt->diff(self::dt($r['date']))->days;
            } elseif ($r['date'] === $today) {
                $state = 'due today';
            } else {
                $state = 'scheduled';
            }
            $counts[$state]++;
            $owners[$r['owner']] ??= ['owner' => $r['owner'], 'deals' => 0, 'attention' => 0];
            $owners[$r['owner']]['deals']++;
            if (in_array($state, self::ATTENTION, true)) {
                $owners[$r['owner']]['attention']++;
                $attention[] = ['deal_id' => $r['deal_id'], 'owner' => $r['owner'], 'state' => $state];
            }
        }
        $total = count($rows);
        $list = array_values($owners);
        foreach ($list as &$o) {
            $o['share'] = 100.0 * $o['attention'] / $o['deals'];
        }
        unset($o);
        usort($list, static fn($a, $b) => [$b['attention'], $a['owner']] <=> [$a['attention'], $b['owner']]);
        return [
            'today' => $today,
            'deals' => $total,
            'counts' => $counts,
            'shares' => array_map(static fn($c) => 100.0 * $c / $total, $counts),
            'owners' => $list,
            'attention_total' => count($attention),
            'attention_share' => 100.0 * count($attention) / $total,
            'overdue_avg' => $overdueDays ? array_sum($overdueDays) / count($overdueDays) : null,
            'overdue_max' => $overdueDays ? max($overdueDays) : null,
            'attention_list' => array_slice($attention, 0, 10),
        ];
    }

    public static function pct(float $v): string
    {
        return sprintf('%.1f%%', $v);
    }

    /** @param array<string,mixed> $res */
    public static function render(array $res): string
    {
        $o = 'deals: ' . $res['deals'] . ', today: ' . $res['today'] . " (from --today)\n";
        foreach (self::STATES as $s) {
            $o .= sprintf("%s: %d (%s)\n", $s, $res['counts'][$s], self::pct($res['shares'][$s]));
        }
        $o .= 'needing attention (no next step, no date or overdue): ' . $res['attention_total'] . ' (' . self::pct($res['attention_share']) . ")\n";
        if ($res['overdue_avg'] !== null) {
            $o .= sprintf("days overdue: average %.1f, maximum %.1f\n", $res['overdue_avg'], (float) $res['overdue_max']);
        } else {
            $o .= "days overdue: none overdue\n";
        }
        $o .= "by owner:\n";
        foreach ($res['owners'] as $w) {
            $o .= sprintf("  %s: deals %d, need attention %d (%s)\n", $w['owner'], $w['deals'], $w['attention'], self::pct($w['share']));
        }
        if ($res['attention_list']) {
            $o .= 'first ' . count($res['attention_list']) . " deals needing attention:\n";
            foreach ($res['attention_list'] as $d) {
                $o .= sprintf("  %s, %s, %s\n", $d['deal_id'], $d['owner'], $d['state']);
            }
        }
        return $o;
    }

    private static function dt(string $s): DateTimeImmutable
    {
        return DateTimeImmutable::createFromFormat('!Y-m-d', $s, new DateTimeZone('UTC'));
    }

    private static function validDate(string $s): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
            return false;
        }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s, new DateTimeZone('UTC'));
        return $d !== false && $d->format('Y-m-d') === $s;
    }

    /** @param list<string|null> $cells */
    private static function allBlank(array $cells): bool
    {
        foreach ($cells as $c) {
            if (trim((string) $c) !== '') {
                return false;
            }
        }
        return true;
    }
}
