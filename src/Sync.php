<?php
/**
 * SHEET TAB SYNC
 * APPLICANTS is the master list (one row per person). This keeps the working tabs in line with it:
 *   every stage   -> RECRUITMENT (people stay there; other tabs get a copy)
 *   active stages -> ONBOARDING
 *   DEPLOYED      -> DIRECT EMPLOYEES 2026 + COMPLETE REQUIREMENTS
 *   exits         -> WITHDRAW            (change in Config::TAB_RULES)
 * Rules: a person is found by APPLICANT ID (or OTHER IDS; a row with no ID is claimed by
 * name + hiring date). One row per tab. A stage change MOVES rows. IDs never change.
 * Removing: RECRUITMENT / DIRECT EMPLOYEES rows are cleared (column A CUT OFF is merged),
 * ONBOARDING / COMPLETE REQUIREMENTS / WITHDRAW rows are deleted.
 */
final class Sync
{
    private SheetBackend $sb;
    public bool $dry;
    /** Move rows that sit under the wrong cut-off label (off: the arrange step sorts the tab instead). */
    /** Tests can switch tabs on; null = Config::SYNC_TABS. */
    public static ?array $syncTabs = null;
    /** Tests can lift the write limits; null = Config::TAB_WRITE_ONLY. */
    public static ?array $writeOnly = null;

    public static function writeOnly(string $tab): ?array
    {
        $w = self::$writeOnly ?? Config::TAB_WRITE_ONLY;
        return $w[$tab] ?? null;
    }

    public bool $regroup = false;
    private array $tabs = [];

    public function __construct(SheetBackend $sb, bool $dry = false)
    {
        $this->sb = $sb;
        $this->dry = $dry;
    }

    /** Columns found from each tab's own header row (tab name => [col => field]). */
    private static array $headerFields = [];
    /** Column where each tab's header row says APPLICANT ID (found when the tab is loaded). */
    private static array $headerIds = [];

    /** Header text (any spelling) => APPLICANTS field, for the RECRUITMENT / DIRECT EMPLOYEES layout. */
    private const HEADER_ALIASES = [
        'CUTOFF' => 'CUT OFF', 'HIRINGDATE' => 'HIRING DATE', 'DATEHIRED' => 'HIRING DATE', 'EMPLOYMENTSTATUS' => 'EMPLOYMENT STATUS',
        'FULLNAME' => 'FULL NAME', 'NAME' => 'FULL NAME', 'EMPLOYEENAME' => 'FULL NAME', 'POSITION' => 'POSITION',
        'DEPARTMENT' => 'DEPARTMENT', 'DEPT' => 'DEPARTMENT', 'CONTACTNO' => 'CONTACT NO.', 'CONTACTNUMBER' => 'CONTACT NO.',
        'CONTACT' => 'CONTACT NO.', 'MOBILENO' => 'CONTACT NO.', 'EMAILADDRESS' => 'EMAIL ADDRESS', 'EMAIL' => 'EMAIL ADDRESS',
        'APPLICATIONSTATUS' => 'STAGE', 'STATUS' => 'STAGE', 'BASICSALARY' => 'BASIC SALARY', 'SALARY' => 'BASIC SALARY',
        'ALLOWANCES' => 'ALLOWANCES', 'ALLOWANCE' => 'ALLOWANCES', 'DEMINIMIS' => 'ALLOWANCES', 'DATEENCODED' => 'DATE ENCODED',
        'ENCODEDBY' => 'ENCODED BY', 'SUPERVISOR' => 'SUPERVISOR APPROVAL', 'SUPERVISORAPPROVAL' => 'SUPERVISOR APPROVAL',
        'MSJAM' => 'MS. JAM APPROVAL', 'MSJAMAPPROVAL' => 'MS. JAM APPROVAL', 'CONTRACTSTATUS' => 'CONTRACT STATUS',
        'REQUIREMENTSSTATUS' => 'REQUIREMENTS STATUS', 'VERIFIEDBY' => 'VERIFIED BY', 'DATEVERIFIED' => 'DATE VERIFIED',
    ];

    /**
     * Reads which column holds which field from the tab's header row, so the app follows the sheet even when
     * its columns are in a different order. Returns null (keep the built-in layout) if the header is not recognised.
     */
    public static function fieldsFromHeader(array $spec, array $header): ?array
    {
        if (($spec['map'] ?? '') !== 'recruitment') return null;
        $found = [];
        foreach ($header as $c0 => $h) {
            $c = $c0 + 1;
            if ($c === $spec['idCol']) continue;
            $k = preg_replace('/[^A-Z]/', '', strtoupper(preg_replace('/\(.*?\)/', '', (string) $h)));
            if ($k === '') continue;
            $f = self::HEADER_ALIASES[$k] ?? null;
            if ($f === null) foreach (['ALLOWANCE' => 'ALLOWANCES', 'FULLNAME' => 'FULL NAME', 'SUPERVISOR' => 'SUPERVISOR APPROVAL', 'MSJAM' => 'MS. JAM APPROVAL'] as $pre => $ff) {
                if (str_starts_with($k, $pre)) { $f = $ff; break; }
            }
            if ($f !== null && !in_array($f, $found, true)) $found[$c] = $f;
        }
        // Must recognise the key columns, otherwise trust the built-in layout.
        foreach (['FULL NAME', 'HIRING DATE', 'STAGE', 'DEPARTMENT'] as $must) if (!in_array($must, $found, true)) return null;
        if (count($found) < 8) return null;
        // Fields the header does not show keep their usual column, if that column is not a recognised one.
        foreach ($spec['fields'] as $c => $f) {
            if (!in_array($f, $found, true) && !isset($found[$c]) && trim((string) ($header[$c - 1] ?? '')) === '') $found[$c] = $f;
        }
        ksort($found);
        return $found;
    }

    private static function withFields(array $s, array $fields): array
    {
        $s['fields'] = $fields;
        $s['nameCol'] = array_search('FULL NAME', $fields, true) ?: $s['nameCol'];
        $s['dateCol'] = array_search('HIRING DATE', $fields, true) ?: $s['dateCol'];
        if ($s['cutoffCol']) $s['cutoffCol'] = array_search('CUT OFF', $fields, true) ?: $s['cutoffCol'];
        return $s;
    }

    public static function specs(): array
    {
        $rec = [
            1 => 'CUT OFF', 2 => 'HIRING DATE', 3 => 'EMPLOYMENT STATUS', 4 => 'FULL NAME', 5 => 'POSITION', 6 => 'DEPARTMENT',
            7 => 'CONTACT NO.', 8 => 'EMAIL ADDRESS', 9 => 'STAGE', 10 => 'BASIC SALARY', 11 => 'ALLOWANCES', 12 => 'DATE ENCODED',
            13 => 'ENCODED BY', 14 => 'SUPERVISOR APPROVAL', 15 => 'MS. JAM APPROVAL', 16 => 'CONTRACT STATUS',
            18 => 'REQUIREMENTS STATUS', 19 => 'VERIFIED BY', 20 => 'DATE VERIFIED',
        ];
        $onb = [
            1 => 'DATE ENCODED', 2 => 'ENCODED BY', 3 => 'HIRING DATE', 4 => 'CONTRACT STATUS', 7 => 'FULL NAME', 8 => 'POSITION',
            9 => 'DEPARTMENT', 10 => 'EMPLOYMENT STATUS', 11 => 'BASIC SALARY', 12 => 'ALLOWANCES', 13 => 'CONTACT NO.',
            14 => 'EMAIL ADDRESS', 15 => 'ASSIGNED TO', 16 => 'STAGE', 17 => 'REQUIREMENTS STATUS', 18 => 'MISSING REQUIREMENTS',
            38 => 'LAST SUBMISSION RECEIVED', 39 => 'LAST FOLLOW-UP SENT', 40 => 'FOLLOW-UP COUNT',
        ];
        foreach (Config::REQUIREMENTS as $i => $q) $onb[19 + $i] = $q;   // S .. AK
        $wd = [
            1 => 'CUT OFF', 2 => 'HIRING DATE', 3 => 'EMPLOYMENT STATUS', 4 => 'FULL NAME', 5 => 'POSITION', 6 => 'DEPARTMENT',
            7 => 'STAGE', 8 => 'BASIC SALARY', 9 => 'ALLOWANCES', 10 => 'DATE ENCODED', 11 => 'ENCODED BY',
            14 => 'CONTRACT STATUS', 15 => 'EXIT REASON',
        ];
        $r = Config::TAB_RULES;
        $all = [
            // APPLICANT ID is in column V (person's change, 2026-12-11); the header row decides if it moves again.
            ['name' => 'RECRUITMENT', 'headerRow' => 4, 'first' => 5, 'width' => 22, 'idCol' => 22, 'scan' => 26, 'nameCol' => 4, 'dateCol' => 2,
                'fields' => $rec, 'cutoffCol' => 1, 'remove' => 'clear', 'map' => 'recruitment', 'formulaCols' => []],
            ['name' => 'ONBOARDING', 'headerRow' => 1, 'first' => 2, 'width' => 43, 'idCol' => 6, 'nameCol' => 7, 'dateCol' => 3,
                'fields' => $onb, 'cutoffCol' => 0, 'remove' => 'delete', 'map' => 'onboarding', 'formulaCols' => [5]],
            ['name' => 'COMPLETE REQUIREMENTS', 'headerRow' => 1, 'first' => 2, 'width' => 43, 'idCol' => 6, 'nameCol' => 7, 'dateCol' => 3,
                'fields' => $onb, 'cutoffCol' => 0, 'remove' => 'delete', 'map' => 'onboarding', 'formulaCols' => [5]],
            ['name' => 'DIRECT EMPLOYEES 2026', 'headerRow' => 4, 'first' => 5, 'width' => 21, 'idCol' => 21, 'nameCol' => 4, 'dateCol' => 2,
                'fields' => $rec, 'cutoffCol' => 1, 'remove' => 'clear', 'map' => 'recruitment', 'defaultStage' => 'DEPLOYED', 'formulaCols' => []],
            ['name' => 'WITHDRAW', 'headerRow' => 2, 'first' => 3, 'width' => 16, 'idCol' => 16, 'nameCol' => 4, 'dateCol' => 2,
                'fields' => $wd, 'cutoffCol' => 1, 'remove' => 'delete', 'map' => 'withdraw', 'defaultStage' => 'WITHDRAWN', 'formulaCols' => []],
        ];
        $out = [];
        $on = self::$syncTabs ?? Config::SYNC_TABS;
        foreach ($all as $s) {
            if (!isset($r[$s['name']]) || !in_array($s['name'], $on, true)) continue;
            $s['stages'] = $r[$s['name']];
            if (isset(self::$headerIds[$s['name']])) $s['idCol'] = self::$headerIds[$s['name']];
            if (isset(self::$headerFields[$s['name']])) $s = self::withFields($s, self::$headerFields[$s['name']]);
            if (isset(self::$headerIds[$s['name']])) $s['width'] = max([$s['idCol'], ...array_keys($s['fields'])]);
            $out[] = $s;
        }
        return $out;
    }

    // ===== Loading tab contents (cached for one run) ========================

    /** Loads every tab in three API calls. */
    public function loadAll(): void
    {
        $meta = $this->sb->meta();
        $specs = array_values(array_filter(self::specs(), fn($s) => isset($meta[$s['name']]) && !array_key_exists($s['name'], $this->tabs)));
        foreach (self::specs() as $s) if (!isset($meta[$s['name']])) $this->tabs[$s['name']] = null;
        if (!$specs) return;
        $reqs = [];
        foreach ($specs as $s) {
            $reqs[] = [$s['name'], $s['headerRow'], $s['headerRow'], $s['scan'] ?? $s['width']];
            $reqs[] = [$s['name'], $s['first'], null, $s['scan'] ?? $s['width']];
        }
        $fmt = $this->sb->read($reqs, 'FORMATTED_VALUE');
        $rawReqs = [];
        foreach ($specs as $s) $rawReqs[] = [$s['name'], $s['first'], null, $s['scan'] ?? $s['width']];
        $raw = $this->sb->read($rawReqs, 'UNFORMATTED_VALUE');
        $formReqs = [];
        foreach ($specs as $s) foreach ($s['formulaCols'] as $c) $formReqs[] = [$s['name'], $s['first'], $s['first'], $c];
        $forms = $formReqs ? $this->sb->read($formReqs, 'FORMULA') : [];
        $fi = 0;
        foreach ($specs as $k => $s) {
            $head = $fmt[$k * 2][0] ?? [];
            foreach ($head as $c0 => $h) {
                if (preg_replace('/[^A-Z]/', '', strtoupper((string) $h)) === 'APPLICANTID') {
                    self::$headerIds[$s['name']] = $c0 + 1; $s['idCol'] = $c0 + 1;
                    break;
                }
            }
            $hf = self::fieldsFromHeader($s, $head);
            if ($hf !== null) { self::$headerFields[$s['name']] = $hf; $s = self::withFields($s, $hf); }
            elseif (self::writeOnly($s['name']) !== null) {
                // Never guess columns in a tab the encoders type in: a wrong guess would write into the wrong column.
                throw new RuntimeException($s['name'] . ': the header row (row ' . $s['headerRow'] . ') could not be read, so nothing was written. Check that the column titles are in row ' . $s['headerRow'] . '.');
            }
            if (isset(self::$headerIds[$s['name']])) $s['width'] = max([$s['idCol'], ...array_keys($s['fields'])]);
            $header = trim((string) ($fmt[$k * 2][0][$s['idCol'] - 1] ?? ''));
            if ($header !== 'APPLICANT ID') {
                if ($header !== '') throw new RuntimeException($s['name'] . ': column ' . W::colLetter($s['idCol']) . ' should be APPLICANT ID but is "' . $header . '".');
                if (!$this->dry) $this->sb->write($s['name'], $s['headerRow'], $s['idCol'], ['APPLICANT ID']);
            }
            $dateCols = [];
            foreach ($s['fields'] as $c => $f) if (in_array($f, Config::DATE_FIELDS, true)) $dateCols[$c] = true;
            $rows = $fmt[$k * 2 + 1];
            $rawRows = $raw[$k];
            $values = [];
            foreach ($rows as $i => $row) {
                $v = [];
                foreach ($row as $c0 => $cell) {
                    $v[] = isset($dateCols[$c0 + 1]) ? W::dateIn($rawRows[$i][$c0] ?? $cell) : W::text($cell);
                }
                $values[] = $v;
            }
            // A merged CUT OFF cell only holds its label in the top row: give every row in the group that label.
            if ($s['cutoffCol']) {
                foreach ($meta[$s['name']]['merges'] ?? [] as [$top, $bottom, $left, $right]) {
                    if ($left > $s['cutoffCol'] || $right < $s['cutoffCol'] || $bottom <= $top) continue;
                    $ti = $top - $s['first'];
                    $label = ($ti >= 0 && isset($values[$ti])) ? $values[$ti][$s['cutoffCol'] - 1] : '';
                    if ($label === '') continue;
                    for ($r = max($top, $s['first']); $r <= $bottom; $r++) {
                        $i = $r - $s['first'];
                        if (isset($values[$i]) && $values[$i][$s['cutoffCol'] - 1] === '') $values[$i][$s['cutoffCol'] - 1] = $label;
                    }
                }
            }
            $hasFormula = [];
            foreach ($s['formulaCols'] as $c) {
                $f = (string) ($forms[$fi++][0][$c - 1] ?? '');
                $hasFormula[$c] = str_starts_with($f, '=');
            }
            $this->tabs[$s['name']] = ['spec' => $s, 'values' => $values, 'lastLoaded' => $s['first'] + count($values) - 1,
                'merges' => null, 'hasFormula' => $hasFormula];
        }
    }

    private function &state(array $spec)
    {
        if (!array_key_exists($spec['name'], $this->tabs)) $this->loadAll();
        return $this->tabs[$spec['name']];
    }

    /** Data rows of a grouped tab: [values, index of last used row]. */
    private function usedRows(array $spec, array $vals): int
    {
        $col = $spec['cutoffCol'];
        $last = -1;
        foreach ($vals as $i => $v) {
            foreach ($v as $c0 => $x) {
                if ($c0 + 1 === $col || in_array($c0 + 1, $spec['formulaCols'], true)) continue;
                if (!W::blank($x) && !str_starts_with((string) $x, "\0")) { $last = $i; break; }
            }
        }
        return $last;
    }

    private static function rowBlank(array $spec, array $v): bool
    {
        foreach ($v as $c0 => $x) {
            if ($c0 + 1 === $spec['cutoffCol'] || in_array($c0 + 1, $spec['formulaCols'], true)) continue;
            if (!W::blank($x)) return false;
        }
        return true;
    }

    /** The cut-off a tab row belongs to: from its hiring date, else the label it already shows. */
    private static function rowCutOff(array $spec, array $v): string
    {
        $d = (string) ($v[$spec['dateCol'] - 1] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return W::cutOffFor($d);
        $l = trim((string) ($v[$spec['cutoffCol'] - 1] ?? ''));
        return W::cutOffLabel($l) ?: $l;
    }

    /** True when a grouped tab is out of order: rows not sorted by hiring date, gaps, or wrong / missing labels. */
    public function needsArrange(string $name): bool
    {
        foreach (self::specs() as $spec) {
            if ($spec['name'] !== $name || !$spec['cutoffCol']) continue;
            $st = &$this->state($spec);
            if (!$st) return false;
            $vals = $st['values'];
            $last = $this->usedRows($spec, $vals);
            $prev = '';
            for ($i = 0; $i <= $last; $i++) {
                $v = $vals[$i];
                if (self::rowBlank($spec, $v)) return true;                                    // a gap
                $d = (string) ($v[$spec['dateCol'] - 1] ?? '');
                if ($d !== '' && $d < $prev) return true;                                    // not in date order
                if ($d !== '') $prev = $d;
                $want = self::rowCutOff($spec, $v);
                $have = trim((string) ($v[$spec['cutoffCol'] - 1] ?? ''));
                if ($want !== '' && (W::cutOffLabel($have) ?: $have) !== $want) return true; // wrong or missing label
            }
            return false;
        }
        return false;
    }

    /**
     * Puts a grouped tab (RECRUITMENT) in order: rows sorted by hiring date (then name), blank rows to the bottom,
     * one merged CUT OFF cell per cut-off with the tab's usual label format, normal row heights, real dates.
     * Formats, colours and dropdowns move with their rows. Returns a short summary.
     */
    public function arrange(string $name): array
    {
        $spec = null;
        foreach (self::specs() as $s) if ($s['name'] === $name) $spec = $s;
        if (!$spec || !$spec['cutoffCol'] || $this->dry) return ['skipped' => true];
        $col = $spec['cutoffCol'];
        $this->sb->flush();
        $this->tabs = [];
        $st = &$this->state($spec);
        if (!$st) return ['skipped' => true];
        $vals = $st['values'];
        unset($st);
        $last = $this->usedRows($spec, $vals);
        if ($last < 0) return ['rows' => 0];
        $first = $spec['first'];
        $lastRow = $first + $last;
        // Format to copy for the labels: the top cell of the biggest existing group.
        $source = null; $best = 0;
        foreach ($this->sb->meta(true)[$name]['merges'] ?? [] as [$t, $b, $l, $r]) {
            if ($l <= $col && $r >= $col && $t >= $first && $b - $t + 1 > $best) { $best = $b - $t + 1; $source = $t; }
        }
        // Dates typed as text become real dates (so they sort and show like the others).
        foreach ($spec['fields'] as $c => $f) {
            if (!in_array($f, Config::DATE_FIELDS, true)) continue;
            for ($i = 0; $i <= $last; $i++) {
                $d = (string) ($vals[$i][$c - 1] ?? '');
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) $this->sb->write($name, $first + $i, $c, [$d]);
            }
        }
        $dateCols = [];
        foreach ($spec['fields'] as $c => $f) if (in_array($f, Config::DATE_FIELDS, true)) $dateCols[] = $c;
        $this->sb->sortRows($name, $first, $lastRow, $col + 1, $spec['width'], $col, [$spec['dateCol'], $spec['nameCol']], $dateCols);
        // Re-read in the new order, then build one group per cut-off.
        $this->tabs = [];
        $st = &$this->state($spec);
        $vals = $st['values'];
        unset($st);
        $last = $this->usedRows($spec, $vals);
        $groups = []; $labels = array_fill(0, max(0, $lastRow - $first + 1), '');
        for ($i = 0; $i <= $last; $i++) {
            $k = self::rowCutOff($spec, $vals[$i]);
            $g = count($groups) - 1;
            if ($g >= 0 && $groups[$g]['label'] === $k) $groups[$g]['bottom'] = $first + $i;
            else $groups[] = ['label' => $k, 'top' => $first + $i, 'bottom' => $first + $i];
        }
        foreach ($groups as $g) $labels[$g['top'] - $first] = $g['label'];
        foreach ($labels as $i => $x) $this->sb->write($name, $first + $i, $col, [$x]);
        $this->sb->flush();
        $this->sb->cutOffColumnRebuild($name, $col, $first, $lastRow, array_map(fn($g) => [$g['top'], $g['bottom']], $groups), $source);
        $this->tabs = [];
        return ['rows' => $last + 1, 'groups' => count($groups)];
    }

    /** Every tab: data rows that are much taller than normal get a normal height. Returns [tab => rows fixed]. */
    public function normalizeRowHeights(): array
    {
        $out = [];
        $this->sb->flush();
        foreach (self::specs() as $spec) {
            $st = &$this->state($spec);
            if (!$st) { unset($st); continue; }
            $last = $spec['first'] + count($st['values']) - 1;
            unset($st);
            try { $out[$spec['name']] = $this->sb->normalizeRowHeights($spec['name'], $spec['first'], $last); }
            catch (Throwable $e) { $out[$spec['name']] = 'skipped: ' . $e->getMessage(); }
        }
        return $out;
    }

    /**
     * Deletes empty rows between people in the RECRUITMENT / DIRECT EMPLOYEES tabs (rows left blank when someone
     * moved on). Cut-off groups keep their label. Returns [tab => rows deleted]; a protected tab is skipped.
     */
    public function removeEmptyRows(bool $preview = false): array
    {
        $out = [];
        $this->sb->flush();
        $meta = $this->sb->meta(true);
        foreach (self::specs() as $spec) {
            $col = $spec['cutoffCol'];
            if ($spec['remove'] !== 'clear' || !isset($meta[$spec['name']])) continue;
            $this->tabs = [];
            $st = &$this->state($spec);
            if (!$st) { unset($st); continue; }
            $vals = $st['values'];
            unset($st);
            $isBlank = function ($v) use ($spec, $col) {
                foreach ($v as $i => $x) {
                    if ($i + 1 === $col || in_array($i + 1, $spec['formulaCols'], true)) continue;
                    if (!W::blank($x)) return false;
                }
                return true;
            };
            $lastUsed = -1;
            foreach ($vals as $i => $v) if (!$isBlank($v)) $lastUsed = $i;
            $del = []; $keepLabels = [];
            for ($i = 0; $i <= $lastUsed; $i++) {
                if ($isBlank($vals[$i])) $del[] = $spec['first'] + $i;
                else $keepLabels[] = $col ? trim((string) ($vals[$i][$col - 1] ?? '')) : '';
            }
            $out[$spec['name']] = count($del);
            if (!$del || $preview || $this->dry) continue;
            try {
                $this->sb->deleteRows($spec['name'], $del);
            } catch (Throwable $e) {
                $out[$spec['name']] = 'skipped: ' . (stripos($e->getMessage(), 'protected') !== false ? 'tab is protected' : $e->getMessage());
                continue;
            }
            // A merged cut-off keeps its text only in its top cell: write each group's label back to its (new) top cell.
            if ($col) {
                $m2 = $this->sb->meta(true)[$spec['name']]['merges'] ?? [];
                foreach ($m2 as [$top, $bottom, $left, $right]) {
                    if ($left > $col || $right < $col || $bottom < $top) continue;
                    $k = $top - $spec['first'];
                    if ($k < 0 || $k >= count($keepLabels) || $keepLabels[$k] === '') continue;
                    $this->sb->write($spec['name'], $top, $col, [$keepLabels[$k]]);
                }
                $this->sb->flush();
            }
        }
        $this->tabs = [];
        return $out;
    }

    /**
     * Tidies the merged CUT OFF column: consecutive rows with the same cut-off become one merged cell, and rows that
     * were added on their own (tall, with a sideways label each) get a normal height. Returns how many groups changed.
     */
    public function fixCutOffLayout(): int
    {
        if ($this->dry) return 0;
        $changed = 0;
        $this->sb->flush();
        $meta = $this->sb->meta(true);
        foreach (self::specs() as $spec) {
            $col = $spec['cutoffCol'];
            if (!$col || $spec['remove'] !== 'clear' || !isset($meta[$spec['name']])) continue;
            $this->tabs = [];                          // re-read: rows may have moved
            $st = &$this->state($spec);
            if (!$st) { unset($st); continue; }
            $merges = [];
            foreach ($meta[$spec['name']]['merges'] ?? [] as $m) if ($m[2] <= $col && $m[3] >= $col) $merges[] = $m;
            $mergeAt = function (int $row) use ($merges) { foreach ($merges as $m) if ($row >= $m[0] && $row <= $m[1]) return $m; return null; };
            $vals = $st['values'];
            $n = count($vals);
            $blocks = []; $cur = null;
            for ($i = 0; $i < $n; $i++) {
                $row = $spec['first'] + $i;
                $label = trim((string) ($vals[$i][$col - 1] ?? ''));
                $key = W::cutOffLabel($label) ?: W::norm($label);
                if ($key === '') { $cur = null; continue; }
                if ($cur !== null && $blocks[$cur]['key'] === $key && $blocks[$cur]['bottom'] === $row - 1) $blocks[$cur]['bottom'] = $row;
                else { $blocks[] = ['key' => $key, 'label' => $label, 'top' => $row, 'bottom' => $row]; $cur = count($blocks) - 1; }
            }
            $unmerge = []; $merge = []; $heights = []; $flat = [];
            foreach ($blocks as $b) {
                if (($e = $mergeAt($b['bottom'])) && $e[1] > $b['bottom']) $b['bottom'] = $e[1];   // never cut a merge in half
                if (($e = $mergeAt($b['top'])) && $e[0] < $b['top']) $b['top'] = $e[0];
                $m = $mergeAt($b['top']);
                if ($m && $m[0] === $b['top'] && $m[1] === $b['bottom']) continue;          // already one merged cell
                $wide = false; $loose = [];
                for ($r = $b['top']; $r <= $b['bottom']; $r++) {
                    $mm = $mergeAt($r);
                    if ($mm && $mm[3] > $col) $wide = true;
                    if (!$mm) $loose[] = $r;
                }
                if ($wide) continue;                                                         // a merge across columns: leave it
                if ($b['top'] === $b['bottom'] && !$loose) continue;
                $unmerge[] = [$b['top'], $b['bottom']];
                $merge[] = [$b['top'], $b['bottom']];
                foreach ($loose as $r) $heights[] = [$r, $r];
                if ($b['bottom'] - $b['top'] + 1 < 6) $flat[] = [$b['top'], $b['bottom']];
                if ($b['bottom'] > $b['top']) { $this->sb->write($spec['name'], $b['top'], $col, [$b['label']]); $changed++; }
            }
            if ($merge) $this->sb->cutOffLayout($spec['name'], $col, $unmerge, $merge, $heights, $flat);
            unset($st);
        }
        $this->tabs = [];
        return $changed;
    }

    /** Values of a tab, for the importer. */
    public function tabValues(string $name): ?array
    {
        foreach (self::specs() as $s) {
            if ($s['name'] === $name) { $st = &$this->state($s); return $st ? $st['values'] : null; }
        }
        return null;
    }

    private function merges(array &$st): array
    {
        if ($st['merges'] === null) {
            $c = $st['spec']['cutoffCol'];
            $st['merges'] = [];
            if ($c) {
                foreach ($this->sb->meta(true)[$st['spec']['name']]['merges'] ?? [] as [$top, $bottom, $left, $right]) {
                    if ($left <= $c && $c <= $right && $bottom > $top) $st['merges'][] = [$top, $bottom];
                }
            }
        }
        return $st['merges'];
    }

    /** The label of the merged CUT OFF group a row is in, or null if the row is not in one. */
    private function groupLabel(array &$st, int $row): ?string
    {
        foreach ($this->merges($st) as [$t, $b]) {
            if ($row < $t || $row > $b) continue;
            $i = $t - $st['spec']['first'];
            return ($i >= 0 && isset($st['values'][$i])) ? (string) $st['values'][$i][$st['spec']['cutoffCol'] - 1] : '';
        }
        return null;
    }

    private function inMerge(array &$st, int $row): bool
    {
        foreach ($this->merges($st) as [$t, $b]) if ($row >= $t && $row <= $b) return true;
        return false;
    }

    // ===== Projection: APPLICANTS record -> tabs ============================

    /** Makes the tabs match one record. allowBlank: fields that may be cleared in the tabs. */
    public function project(array $rec, ?array $allowBlank = null): array
    {
        $ids = [$rec['APPLICANT ID'] => true];
        foreach (W::otherIds($rec) as $x) $ids[$x] = true;
        $res = ['added' => [], 'updated' => [], 'removed' => [], 'moved' => [], 'duplicatesRemoved' => 0];
        foreach (self::specs() as $spec) {
            $st = &$this->state($spec);
            if (!$st) { unset($st); continue; }
            $rows = $this->findRows($st, $rec, $ids);
            $wanted = self::belongs($spec, $rec['STAGE'] ?? '');
            // RECRUITMENT keeps everyone who has been there (they are never taken out). People who only ever
            // existed in the other tabs (e.g. older direct hires) are not added to it.
            if ($spec['name'] === 'RECRUITMENT' && !$rows && !self::recruitmentPerson($rec)) $wanted = false;
            if (Config::COPY_ONLY && $rows) $wanted = true;          // already there: keep the row and keep it up to date
            if ($wanted) {
                // In tabs grouped by a merged CUT OFF label, a person under the wrong label is moved to the right group.
                if ($this->regroup && $rows && $spec['cutoffCol'] && $spec['remove'] === 'clear' && ($want = W::cutOffLabel($rec['CUT OFF'] ?? '')) !== '') {
                    $label = $this->groupLabel($st, $spec['first'] + $rows[0]);
                    if ($label !== null && W::cutOffLabel($label) !== $want) {
                        foreach (array_reverse($rows) as $i) $this->removeRow($st, $i);
                        $rows = [];
                        $res['moved'][] = $spec['name'];
                    }
                }
                if ($rows) {
                    if ($this->writeRow($st, $rows[0], $rec, false, $allowBlank)) $res['updated'][] = $spec['name'];
                    // copy only: never delete, even duplicates, but keep every copy the same so one stale row can't undo an edit
                    if (Config::COPY_ONLY) foreach (array_slice($rows, 1) as $i) $this->writeRow($st, $i, $rec, false, $allowBlank);
                    $extras = Config::COPY_ONLY ? [] : array_slice($rows, 1);
                    rsort($extras);
                    foreach ($extras as $i) $this->removeRow($st, $i);
                    $res['duplicatesRemoved'] += count($extras);
                } elseif (self::writeOnly($spec['name']) !== null) {
                    // Encoders add the rows in this tab; the app never adds one.
                } else {
                    $idx = $this->newRowIndex($st, $rec);
                    $this->writeRow($st, $idx, $rec, true, $allowBlank);
                    $res['added'][] = $spec['name'];
                }
            } elseif ($rows) {
                rsort($rows);
                foreach ($rows as $i) $this->removeRow($st, $i);
                $res['removed'][] = $spec['name'];
            }
            unset($st);
        }
        if (!$this->dry) $this->sb->flush();
        return $res;
    }

    /** Was this person in RECRUITMENT (imported from it, or added in the app / typed in the tab)? */
    public static function recruitmentPerson(array $rec): bool
    {
        $from = (string) ($rec['IMPORTED FROM'] ?? '');
        return $from === '' || str_contains($from, 'RECRUITMENT') || !preg_match('/ONBOARDING|DIRECT|COMPLETE|WITHDRAW/', $from);
    }

    public static function belongs(array $spec, string $stage): bool
    {
        if (!in_array($stage, Config::STAGES, true)) return in_array(Config::STAGES[0], $spec['stages'], true);
        return in_array($stage, $spec['stages'], true);
    }

    private function findRows(array &$st, array $rec, array $ids): array
    {
        $spec = $st['spec'];
        $out = [];
        $needName = self::writeOnly($spec['name']) !== null;
        foreach ($st['values'] as $i => $v) {
            $id = trim((string) ($v[$spec['idCol'] - 1] ?? ''));
            // A row whose name was deleted is no longer that person's row: never write into it.
            if ($needName && trim((string) ($v[$spec['nameCol'] - 1] ?? '')) === '') continue;
            if ($id !== '' && isset($ids[$id])) $out[] = $i;
        }
        if (trim((string) ($rec['FULL NAME'] ?? '')) !== '') {
            $key = W::nameKey($rec['FULL NAME'], $rec['HIRING DATE'] ?? '');
            foreach ($st['values'] as $i => $v) {
                if (trim((string) ($v[$spec['idCol'] - 1] ?? '')) !== '') continue;
                $nm = (string) ($v[$spec['nameCol'] - 1] ?? '');
                if (trim($nm) === '' || str_starts_with($nm, "\0")) continue;
                if (W::nameKey($nm, $v[$spec['dateCol'] - 1] ?? '') === $key) $out[] = $i;
            }
        }
        sort($out);
        return array_values(array_unique($out));
    }

    private static function tabValue(array $spec, string $field, array $rec): string
    {
        $v = (string) ($rec[$field] ?? '');
        if ($field === 'STAGE' && $spec['name'] === 'WITHDRAW' && $v === 'WITHDRAWN') $v = 'WITHDRAW';
        if (in_array($field, Config::DATE_FIELDS, true) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return $v;
        if ($field === 'FOLLOW-UP COUNT' && preg_match('/^\d+$/', $v)) return $v;
        return W::cellText($v);
    }

    public static function same(string $want, $have): bool
    {
        $w = trim(preg_replace("/^'/", '', $want));
        $h = trim((string) ($have ?? ''));
        if ($w === $h) return true;
        if (strcasecmp($w, $h) === 0) return true;
        // Numbers shown with separators or a currency (Php 20,000.00 vs 20000), phone numbers that lost a leading 0
        $clean = fn($x) => preg_replace('/^(php|₱|p)\.?/i', '', str_replace([',', ' '], '', $x));
        $nw = $clean($w); $nh = $clean($h);
        if (is_numeric($nw) && is_numeric($nh) && (float) $nw == (float) $nh) return true;
        return false;
    }

    private function writeRow(array &$st, int $idx, array $rec, bool $isNew, ?array $allowBlank): bool
    {
        $spec = $st['spec'];
        $row = $spec['first'] + $idx;
        while (count($st['values']) <= $idx) $st['values'][] = array_fill(0, $spec['width'], '');
        $cur = $st['values'][$idx];
        $target = [];
        foreach ($spec['fields'] as $c => $f) $target[$c] = self::tabValue($spec, $f, $rec);
        $target[$spec['idCol']] = (string) $rec['APPLICANT ID'];
        $only = self::writeOnly($spec['name']);
        if ($only !== null) {
            foreach ($target as $c => $_) {
                if ($c === $spec['idCol']) { if (trim((string) ($cur[$c - 1] ?? '')) !== '') unset($target[$c]); continue; }   // fill a missing ID only
                if (!in_array($spec['fields'][$c] ?? '', $only, true)) unset($target[$c]);
            }
        }
        ksort($target);
        $changes = [];
        foreach ($target as $c => $v) {
            $field = $spec['fields'][$c] ?? 'APPLICANT ID';
            if ($v === '' && !($allowBlank[$field] ?? false)) {
                // Blank in APPLICANTS: leave the cell, unless what is there clearly belongs to another column.
                if ($isNew || W::fitsField($field, $cur[$c - 1] ?? '')) continue;
            }
            if (!$isNew && self::same($v, $cur[$c - 1] ?? '')) continue;
            if ($isNew && $v === '' ) continue;
            // The CUT OFF column of grouped tabs is managed by arrange() (merged labels), never row by row.
            if ($c === $spec['cutoffCol'] && ($spec['remove'] === 'clear' || $this->inMerge($st, $row))) continue;
            $changes[] = [$c, $v];
        }
        if (!$changes) return false;
        if (!$this->dry) {
            if ($isNew) $this->prepareNewRow($st, $row);
            $i = 0;
            $n = count($changes);
            while ($i < $n) {
                $j = $i;
                while ($j + 1 < $n && $changes[$j + 1][0] === $changes[$j][0] + 1) $j++;
                $run = array_slice($changes, $i, $j - $i + 1);
                $this->sb->write($spec['name'], $row, $run[0][0], array_column($run, 1));
                $i = $j + 1;
            }
        }
        foreach ($changes as [$c, $v]) $st['values'][$idx][$c - 1] = preg_replace("/^'/", '', $v);
        return true;
    }

    /** New rows below the old data get the formats, dropdowns and formulas of the first data row. */
    private function prepareNewRow(array &$st, int $row): void
    {
        $spec = $st['spec'];
        $this->sb->ensureRows($spec['name'], $row);
        if ($row <= $st['lastLoaded'] || $row === $spec['first']) return;
        $this->sb->copyRowFormat($spec['name'], $spec['first'], $row, $spec['width']);
        foreach ($spec['formulaCols'] as $c) {
            if (!empty($st['hasFormula'][$c])) $this->sb->copyFormula($spec['name'], $spec['first'], $c, $row);
        }
        $st['lastLoaded'] = $row;
    }

    private function newRowIndex(array &$st, array $rec): int
    {
        $spec = $st['spec'];
        $skip = fn($c) => $c === $spec['cutoffCol'] || in_array($c, $spec['formulaCols'], true);
        $blank = function ($v) use ($skip) {
            foreach ($v as $i => $x) if (!$skip($i + 1) && !W::blank($x)) return false;
            return true;
        };
        if ($spec['cutoffCol'] && $spec['remove'] === 'clear') {
            $cut = W::cutOffLabel($rec['CUT OFF'] ?? '') ?: W::norm($rec['CUT OFF'] ?? '');
            if ($cut !== '') {
                foreach ($this->merges($st) as [$top, $bottom]) {
                    $li = $top - $spec['first'];
                    $label = ($li >= 0 && $li < count($st['values'])) ? ($st['values'][$li][$spec['cutoffCol'] - 1] ?? '') : '';
                    if ((W::cutOffLabel($label) ?: W::norm($label)) !== $cut) continue;
                    for ($r = max($top, $spec['first']); $r <= $bottom; $r++) {
                        $i = $r - $spec['first'];
                        if ($i >= count($st['values']) || $blank($st['values'][$i])) return $this->reserve($st, $i);
                    }
                }
            }
            $lastUsed = -1;
            foreach ($st['values'] as $i => $v) if (!$blank($v)) $lastUsed = $i;
            $row = $spec['first'] + $lastUsed + 1;
            do {
                $moved = false;
                foreach ($this->merges($st) as [$t, $b]) if ($row >= $t && $row <= $b) { $row = $b + 1; $moved = true; }
            } while ($moved);
            return $this->reserve($st, $row - $spec['first']);
        }
        foreach ($st['values'] as $i => $v) if ($blank($v)) return $this->reserve($st, $i);
        return $this->reserve($st, count($st['values']));
    }

    private function reserve(array &$st, int $idx): int
    {
        while (count($st['values']) <= $idx) $st['values'][] = array_fill(0, $st['spec']['width'], '');
        $st['values'][$idx][$st['spec']['nameCol'] - 1] = "\0reserved";   // a second new person in this run gets another row
        return $idx;
    }

    private function removeRow(array &$st, int $idx): void
    {
        $spec = $st['spec'];
        $row = $spec['first'] + $idx;
        $clear = function () use (&$st, $idx, $row, $spec, &$clear) {
            if (!$this->dry) $this->sb->write($spec['name'], $row, 2, array_fill(0, $spec['width'] - 1, ''));
            foreach ($st['values'][$idx] as $i => $v) if ($i > 0) $st['values'][$idx][$i] = '';
        };
        if ($spec['remove'] === 'clear') { $clear(); return; }
        if (!$this->dry) {
            try {
                $this->sb->deleteRow($spec['name'], $row);
            } catch (Throwable $e) {                 // e.g. the only row left in the tab
                if (!$this->dry) $this->sb->write($spec['name'], $row, 1, array_fill(0, $spec['width'], ''));
                $st['values'][$idx] = array_fill(0, $spec['width'], '');
                return;
            }
            $st['lastLoaded']--;
            $st['merges'] = null;
        }
        array_splice($st['values'], $idx, 1);
    }

    public static function summary(array $res): string
    {
        $parts = [];
        if (!empty($res['moved'])) $parts[] = 'moved to the right cut-off group in ' . implode(' and ', array_unique($res['moved']));
        if ($res['added']) $parts[] = 'added to ' . implode(' and ', array_diff($res['added'], $res['moved'] ?? []) ?: $res['added']);
        if ($res['removed']) $parts[] = 'removed from ' . implode(' and ', $res['removed']);
        if ($res['updated'] && !$res['added'] && !$res['removed']) $parts[] = 'updated in ' . implode(', ', $res['updated']);
        if ($res['duplicatesRemoved']) $parts[] = $res['duplicatesRemoved'] . ' duplicate row(s) removed';
        return $parts ? 'Sheet tabs: ' . implode('; ', $parts) . '.' : '';
    }

    /** Tab rows whose ID belongs to nobody in APPLICANTS (left untouched). */
    public function orphans(array $records): array
    {
        $known = [];
        foreach ($records as $r) {
            $known[$r['APPLICANT ID']] = true;
            foreach (W::otherIds($r) as $x) $known[$x] = true;
        }
        $out = [];
        foreach (self::specs() as $spec) {
            $st = &$this->state($spec);
            if ($st) {
                foreach ($st['values'] as $i => $v) {
                    $nm = (string) ($v[$spec['nameCol'] - 1] ?? '');
                    if (trim($nm) === '' || str_starts_with($nm, "\0")) continue;
                    $id = trim((string) ($v[$spec['idCol'] - 1] ?? ''));
                    if ($id === '' || !isset($known[$id])) $out[] = $spec['name'] . ' row ' . ($spec['first'] + $i) . ': ' . $nm;
                }
            }
            unset($st);
        }
        return $out;
    }
}
