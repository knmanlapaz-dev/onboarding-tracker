<?php
/**
 * A pretend spreadsheet stored in a local JSON file. Used for demo mode
 * (no Google key set) and for the automated tests. It behaves like the real
 * one where it matters: dates typed as 2026-12-03 become date serial numbers,
 * a leading apostrophe keeps text as text, rows shift when one is deleted.
 */
final class FakeSheets implements SheetBackend
{
    private string $file;
    private array $db;

    public function __construct(string $file)
    {
        $this->file = $file;
        $this->db = is_readable($file) ? (json_decode((string) file_get_contents($file), true) ?: ['sheets' => []]) : ['sheets' => []];
    }

    public function file(): string { return $this->file; }

    public function save(): void
    {
        file_put_contents($this->file, json_encode($this->db), LOCK_EX);
    }

    public function &sheet(string $title): array
    {
        if (!isset($this->db['sheets'][$title])) throw new RuntimeException('Tab not found: ' . $title);
        return $this->db['sheets'][$title];
    }

    /** Test helper: create a tab with raw cell values (row 1 first). */
    public function setTab(string $title, array $cells, array $merges = [], int $rows = 200, array $formulas = []): void
    {
        $this->db['sheets'][$title] = ['rows' => max($rows, count($cells)), 'merges' => $merges, 'cells' => $cells, 'formulas' => $formulas];
    }

    public function meta(bool $refresh = false): array
    {
        $out = [];
        $i = 0;
        foreach ($this->db['sheets'] as $t => $s) {
            $out[$t] = ['sheetId' => $i++, 'rows' => $s['rows'], 'cols' => 60, 'merges' => $s['merges']];
        }
        return $out;
    }

    private static function display($v): string
    {
        if (is_int($v) || is_float($v)) {
            if ($v > 20000 && $v < 80000) {           // looks like a date serial
                $d = W::serialToDate((float) $v);
                return $d->format(fmod((float) $v, 1.0) ? 'n/j/Y G:i:s' : 'j-M-Y');
            }
            return (string) $v;
        }
        return (string) $v;
    }

    public function read(array $reqs, string $mode = 'FORMATTED_VALUE'): array
    {
        $out = [];
        foreach ($reqs as [$title, $first, $last, $width]) {
            $s = $this->sheet($title);
            $last = $last ?? $s['rows'];
            $rows = [];
            for ($r = $first; $r <= $last; $r++) {
                $row = [];
                for ($c = 1; $c <= $width; $c++) {
                    $v = $s['cells'][$r - 1][$c - 1] ?? '';
                    $row[] = $mode === 'FORMATTED_VALUE' ? self::display($v) : $v;
                }
                $rows[] = $row;
            }
            while ($rows && !array_filter(end($rows), fn($v) => $v !== '' && $v !== null)) array_pop($rows);
            $out[] = $rows;
        }
        return $out;
    }

    private static function parse($v)
    {
        if ($v === null) return '';
        if (is_int($v) || is_float($v)) return $v;
        $s = (string) $v;
        if ($s !== '' && $s[0] === "'") return substr($s, 1);
        if (preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $s)) return W::dateToSerial($s);
        return $s;
    }

    public function write(string $title, int $row, int $col, array $values, bool $raw = false): void
    {
        $s = &$this->sheet($title);
        foreach (array_values($values) as $i => $v) {
            for ($r = count($s['cells']); $r < $row; $r++) $s['cells'][] = [];
            $s['cells'][$row - 1] = array_pad($s['cells'][$row - 1] ?? [], $col + $i, '');
            $s['cells'][$row - 1][$col - 1 + $i] = $raw ? (string) ($v ?? '') : self::parse($v);
        }
        $s['rows'] = max($s['rows'], $row);
    }

    public function flush(): void { $this->save(); }

    public function deleteRow(string $title, int $row): void
    {
        $s = &$this->sheet($title);
        if ($s['rows'] <= 1) throw new RuntimeException('Cannot delete the only row');
        array_splice($s['cells'], $row - 1, 1);
        unset($s['formulas'][$row]);
        $s['rows']--;
        foreach ($s['merges'] as &$m) {
            if ($m[0] > $row) { $m[0]--; $m[1]--; } elseif ($m[1] >= $row) { $m[1]--; }
        }
        unset($m);
        $s['merges'] = array_values(array_filter($s['merges'], fn($m) => $m[1] >= $m[0]));   // fully deleted merges vanish
    }

    public function deleteRows(string $title, array $rows): void
    {
        rsort($rows);
        foreach ($rows as $r) $this->deleteRow($title, $r);
        $this->save();
    }

    public function ensureRows(string $title, int $rows): void
    {
        $s = &$this->sheet($title);
        $s['rows'] = max($s['rows'], $rows);
    }

    public function ensureCols(string $title, int $cols): void {}

    public function copyRowFormat(string $title, int $from, int $to, int $width): void
    {
        $s = &$this->sheet($title);
        $s['formatted'][$to] = true;
    }

    public function sortRows(string $title, int $first, int $last, int $c1, int $c2, int $cutCol, array $byCols, array $dateCols): void
    {
        $sh = &$this->sheet($title);
        $sh['merges'] = array_values(array_filter($sh['merges'], fn($m) => !($m[2] <= $cutCol && $m[3] >= $cutCol && $m[0] <= $last && $m[1] >= $first)));
        $rows = [];
        for ($r = $first; $r <= $last; $r++) $rows[] = array_pad($sh['cells'][$r - 1] ?? [], $c2, '');
        $part = array_map(fn($row) => array_slice($row, $c1 - 1, $c2 - $c1 + 1), $rows);
        $key = function ($p) use ($byCols, $c1) {
            $k = [];
            foreach ($byCols as $c) { $v = $p[$c - $c1] ?? ''; $k[] = ($v === '' || $v === null) ? [1, ''] : [0, is_numeric($v) ? sprintf('%012.4f', $v) : strtoupper((string) $v)]; }
            return $k;
        };
        usort($part, fn($a, $b) => $key($a) <=> $key($b));
        foreach ($part as $i => $p) {
            $r = $first + $i;
            $row = array_pad($sh['cells'][$r - 1] ?? [], $c2, '');
            array_splice($row, $c1 - 1, $c2 - $c1 + 1, $p);
            $sh['cells'][$r - 1] = $row;
        }
        $this->save();
    }

    public function cutOffColumnRebuild(string $title, int $col, int $first, int $last, array $groups, ?int $sourceRow): void
    {
        $sh = &$this->sheet($title);
        $sh['merges'] = array_values(array_filter($sh['merges'], fn($m) => !($m[2] <= $col && $m[3] >= $col && $m[0] <= $last && $m[1] >= $first)));
        foreach ($groups as [$t, $b]) if ($b > $t) $sh['merges'][] = [$t, $b, $col, $col];
        $this->save();
    }

    public function normalizeRowHeights(string $title, int $first, int $last, int $max = 30): int { return 0; }

    public function cutOffLayout(string $title, int $col, array $unmerge, array $merge, array $heightRows, array $flat): void
    {
        $sh = &$this->sheet($title);
        foreach ($unmerge as [$t, $b]) {
            $sh['merges'] = array_values(array_filter($sh['merges'], fn($m) => !($m[2] <= $col && $m[3] >= $col && $m[0] <= $b && $m[1] >= $t)));
        }
        foreach ($merge as [$t, $b]) {
            if ($b <= $t) continue;
            $sh['merges'][] = [$t, $b, $col, $col];
            for ($r = $t + 1; $r <= $b; $r++) if (isset($sh['cells'][$r - 1][$col - 1])) $sh['cells'][$r - 1][$col - 1] = '';
        }
        $sh['layoutCalls'] = ($sh['layoutCalls'] ?? 0) + 1;
        $this->save();
    }

    public function copyFormula(string $title, int $fromRow, int $col, int $toRow): void
    {
        $s = &$this->sheet($title);
        $s['formulas'][$toRow][$col] = 'copied from row ' . $fromRow;
    }

    public function addSheet(string $title, array $headers, array $textCols = [], array $dateCols = []): void
    {
        $this->db['sheets'][$title] = ['rows' => 1000, 'merges' => [], 'cells' => [$headers], 'formulas' => []];
    }

    public function append(string $title, array $rows): void
    {
        $s = &$this->sheet($title);
        $last = count($s['cells']);
        while ($last > 0 && !array_filter($s['cells'][$last - 1], fn($v) => $v !== '' && $v !== null)) $last--;
        foreach ($rows as $i => $r) $this->write($title, $last + 1 + $i, 1, $r);
    }

    public function url(?string $tab = null): string { return '#demo-sheet'; }
}
