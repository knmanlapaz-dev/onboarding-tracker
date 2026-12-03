<?php
/**
 * What the app needs from a spreadsheet. GoogleSheets talks to the real sheet;
 * FakeSheets keeps a local JSON copy for demos and tests.
 * Rows and columns are 1-based. Value writes are queued and sent together;
 * any structural change (delete row, add rows, copy formats) sends the queue first.
 */
interface SheetBackend
{
    /** title => ['sheetId'=>int, 'rows'=>int, 'cols'=>int, 'merges'=>[[top,bottom,left,right], ...]] */
    public function meta(bool $refresh = false): array;

    /**
     * Reads several blocks at once. $reqs: list of [title, firstRow, lastRow|null, width].
     * Returns one list of rows per request (trailing empty rows dropped, each row padded to width).
     * mode FORMATTED_VALUE: the text shown in the cell; UNFORMATTED_VALUE: raw values (dates as serial numbers); FORMULA.
     */
    public function read(array $reqs, string $mode = 'FORMATTED_VALUE'): array;

    /** Queues a write of one row of cells starting at (row, col). raw=false: parsed like typed input; raw=true: stored as plain text. */
    public function write(string $title, int $row, int $col, array $values, bool $raw = false): void;

    /** Sends queued writes. */
    public function flush(): void;

    public function deleteRow(string $title, int $row): void;

    /** Deletes several rows in one go (1-based row numbers, any order). */
    public function deleteRows(string $title, array $rows): void;

    /** Makes the grid have at least $rows rows. */
    public function ensureRows(string $title, int $rows): void;

    /** Makes the grid have at least $cols columns. */
    public function ensureCols(string $title, int $cols): void;

    /** Copies formats and dropdowns of row $from to row $to (columns 1..width). */
    public function copyRowFormat(string $title, int $from, int $to, int $width): void;

    /** Copies a formula cell (relative references adjust). */
    public function copyFormula(string $title, int $fromRow, int $col, int $toRow): void;

    /** Creates a tab with a header row. $textCols/$dateCols: 1-based columns to format as plain text / date. */
    public function addSheet(string $title, array $headers, array $textCols = [], array $dateCols = []): void;

    /** Appends rows after the last row with content. */
    public function append(string $title, array $rows): void;

    public function url(?string $tab = null): string;

    /**
     * Cut-off column layout: unmerges $unmerge ([top,bottom] row ranges in column $col), merges each $merge range,
     * and gives rows $heightRows ([top,bottom]) a normal height. $flat ranges get horizontal, wrapped text.
     */
    /**
     * Unmerges column $cutCol over the rows, then sorts rows $first..$last, columns $c1..$c2, by $byCols (ascending;
     * blanks last). Cells in $dateCols get a date format first.
     */
    public function sortRows(string $title, int $first, int $last, int $c1, int $c2, int $cutCol, array $byCols, array $dateCols): void;

    /** Column $col rows $first..$last: one merged cell per group, label format copied from row $sourceRow, normal heights. */
    public function cutOffColumnRebuild(string $title, int $col, int $first, int $last, array $groups, ?int $sourceRow): void;

    /** Rows between $first and $last taller than $max pixels get a normal height. Returns how many. */
    public function normalizeRowHeights(string $title, int $first, int $last, int $max = 30): int;

    public function cutOffLayout(string $title, int $col, array $unmerge, array $merge, array $heightRows, array $flat): void;
}
