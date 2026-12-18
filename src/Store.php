<?php
/**
 * APPLICANTS (master list) and HISTORY (change log), plus the save, import and tidy-up actions.
 * Same tab layout as the earlier Apps Script version, so both can work on the same sheet.
 */
final class Store
{
    public SheetBackend $sb;
    private $lockHandle = null;

    public function __construct(SheetBackend $sb) { $this->sb = $sb; }

    // ===== Locking: one save at a time ======================================

    public function lock(): void
    {
        $f = sys_get_temp_dir() . '/obt_' . md5(Config::spreadsheetId()) . '.lock';
        $this->lockHandle = fopen($f, 'c');
        $deadline = microtime(true) + 25;
        while (!flock($this->lockHandle, LOCK_EX | LOCK_NB)) {
            if (microtime(true) > $deadline) throw new RuntimeException('The sheet is busy. Please try again in a few seconds.');
            usleep(200000);
        }
    }

    public function unlock(): void
    {
        if ($this->lockHandle) { flock($this->lockHandle, LOCK_UN); fclose($this->lockHandle); $this->lockHandle = null; }
    }

    // ===== APPLICANTS =======================================================

    public function hasMaster(): bool { return isset($this->sb->meta()[Config::MASTER]); }

    /** ['headers'=>[], 'records'=>[], 'rowNumbers'=>[]] with every value a string; dates as YYYY-MM-DD. */
    public function readAll(): array
    {
        $meta = $this->sb->meta();
        if (!isset($meta[Config::MASTER])) throw new RuntimeException('The APPLICANTS tab does not exist yet. Open /setup.php to create it.');
        $width = max(1, $meta[Config::MASTER]['cols']);
        [$head, $rows] = $this->sb->read([[Config::MASTER, 1, 1, $width], [Config::MASTER, 2, null, $width]], 'FORMATTED_VALUE');
        $headers = array_map(fn($h) => trim((string) $h), $head[0] ?? []);
        while ($headers && end($headers) === '') array_pop($headers);
        $hasDates = (bool) array_intersect($headers, Config::DATE_FIELDS);
        $raw = $hasDates && $rows ? $this->sb->read([[Config::MASTER, 2, null, $width]], 'UNFORMATTED_VALUE')[0] : [];
        $records = [];
        $rowNumbers = [];
        foreach ($rows as $i => $row) {
            $rec = [];
            foreach ($headers as $c => $h) {
                if ($h === '') continue;
                $rec[$h] = in_array($h, Config::DATE_FIELDS, true) ? W::dateIn($raw[$i][$c] ?? ($row[$c] ?? '')) : W::text($row[$c] ?? '');
            }
            if (($rec['APPLICANT ID'] ?? '') === '' && ($rec['FULL NAME'] ?? '') === '') continue;
            $records[] = $rec;
            $rowNumbers[] = $i + 2;
        }
        return ['headers' => $headers, 'records' => $records, 'rowNumbers' => $rowNumbers];
    }

    /** Writes a record. rowNumber null = new row after the last one. Columns the app does not know are kept. */
    public function writeRecord(array $data, array $rec, ?int $rowNumber): int
    {
        $headers = $data['headers'];
        if (!$rowNumber) {
            $rowNumber = ($data['rowNumbers'] ? max($data['rowNumbers']) : 1) + 1;
            $this->sb->ensureRows(Config::MASTER, $rowNumber);
        }
        // Dates are typed (so they become dates); everything else is stored as plain text.
        $this->writeRecordNoFlush($headers, $rec, $rowNumber);
        $this->sb->flush();
        return $rowNumber;
    }

    public static function blankRecord(): array
    {
        return array_fill_keys(Config::columns(), '');
    }

    /** Sets REQUIREMENTS STATUS and MISSING REQUIREMENTS from the checklist. */
    /** CUT OFF always follows the hiring date (8-22 / 23-7 periods). Blank or unreadable dates leave it as it is. */
    public static function computeCutOff(array &$rec): void
    {
        $c = W::cutOffFor((string) ($rec['HIRING DATE'] ?? ''));
        if ($c !== '') $rec['CUT OFF'] = $c;
    }

    public static function computeRequirements(array &$rec, bool $keepImportedStatus = false): void
    {
        self::computeCutOff($rec);
        $missing = [];
        $any = false;
        foreach (Config::REQUIREMENTS as $q) {
            $v = $rec[$q] ?? '';
            if ($v !== '') $any = true;
            if ($v !== 'COMPLETE' && $v !== 'N/A') $missing[] = $q;
        }
        if ($keepImportedStatus && !$any) { $rec['MISSING REQUIREMENTS'] = ''; return; }
        $rec['REQUIREMENTS STATUS'] = $missing ? 'INCOMPLETE' : 'COMPLETE';
        $rec['MISSING REQUIREMENTS'] = implode(', ', $missing);
    }

    private static function cleanPatch(array $patch): array
    {
        $out = [];
        $editable = Config::editable();
        foreach ($patch as $k => $v) {
            if (!in_array($k, $editable, true)) continue;
            $v = trim(is_scalar($v) ? (string) $v : '');
            if (mb_strlen($v) > 2000) $v = mb_substr($v, 0, 2000);
            if ($k === 'STAGE' && $v !== '' && !in_array($v, Config::STAGES, true)) throw new RuntimeException('Unknown stage: ' . $v);
            if (in_array($k, Config::REQUIREMENTS, true) && $v !== '' && !in_array($v, Config::REQUIREMENT_VALUES, true)) throw new RuntimeException('Bad value for ' . $k);
            if (in_array($k, Config::DATE_FIELDS, true) && $v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) throw new RuntimeException('Bad date for ' . $k);
            $out[$k] = $v;
        }
        return $out;
    }

    /**
     * The same person already in the system? Name in any order ("Bojos, Ma. Doella" = "Ma. Doella Bojos") and
     * (same hiring date, or a hiring date missing on either side, or the existing person is still in progress),
     * or the same email with a matching or missing hiring date.
     */
    private static function findDuplicate(array $records, string $name, string $hiringDate, string $email = ''): ?array
    {
        $i = self::matchIndex($records, $name, $hiringDate, $email, false);
        return $i === null ? null : $records[$i];
    }

    /** Index of the matching person (see findDuplicate). unique: null when more than one person fits. */
    public static function matchIndex(array $records, string $name, string $hiringDate, string $email, bool $unique): ?int
    {
        $key = W::looseKey($name, '');
        $email = strtolower(trim($email));
        $tiers = [[], [], []];
        foreach ($records as $i => $r) {
            $d = (string) ($r['HIRING DATE'] ?? '');
            $dateOk = $hiringDate === '' || $d === '' || $d === $hiringDate;
            if ($key !== '|' && W::looseKey($r['FULL NAME'] ?? '', '') === $key) {
                if ($hiringDate !== '' && $d === $hiringDate) $tiers[0][] = $i;
                elseif ($dateOk || !in_array($r['STAGE'] ?? '', array_merge(['DEPLOYED'], Config::EXIT_STAGES), true)) $tiers[1][] = $i;
            } elseif (str_contains($email, '@') && strtolower(trim((string) ($r['EMAIL ADDRESS'] ?? ''))) === $email && $dateOk) {
                $tiers[2][] = $i;
            }
        }
        foreach ($tiers as $t) {
            if (!$t) continue;
            if ($unique && count($t) > 1) return null;
            return $t[0];
        }
        return null;
    }

    /** Why a RECRUITMENT row can't be read safely, or null when it is fine. */
    public static function rowProblem(array $m): ?string
    {
        $stage = trim((string) ($m['STAGE'] ?? ''));
        $email = trim((string) ($m['EMAIL ADDRESS'] ?? ''));
        $phone = trim((string) ($m['CONTACT NO.'] ?? ''));
        $dept = trim((string) ($m['DEPARTMENT'] ?? ''));
        $isPhone = fn($v) => (bool) preg_match('/^[\d\s+().\/-]{7,}$/', $v);
        $isStage = fn($v) => W::normalizeStage($v) !== '' && in_array(W::normalizeStage($v), Config::STAGES, true);
        if ($stage !== '' && (str_contains($stage, '@') || $isPhone($stage) || !$isStage($stage))) return 'APPLICATION STATUS has "' . $stage . '"';
        if ($email !== '' && !str_contains($email, '@') && ($isPhone($email) || $isStage($email))) return 'EMAIL ADDRESS has "' . $email . '"';
        if ($phone !== '' && (str_contains($phone, '@') || preg_match('/[A-Za-z]{4,}/', $phone))) return 'CONTACT NO. has "' . $phone . '"';
        if ($dept !== '' && (str_contains($dept, '@') || $isPhone($dept) || preg_match('/^(FOR |DEPLOYED$|WITHDRAWN$)/i', $dept))) return 'DEPARTMENT has "' . $dept . '"';
        return null;
    }

    /**
     * Create (no id) or update (with id) an applicant. If someone else saved in between
     * (UPDATED AT differs), nothing is written and the fresh record comes back as a conflict.
     */
    public function save(?string $id, array $patch, ?string $expectedUpdatedAt, string $actor): array
    {
        $this->lock();
        try {
            $data = $this->readAll();
            $user = trim(substr(preg_replace("/[^\\w .,@'-]/u", '', $actor), 0, 60)) ?: 'Web app';
            $now = new DateTimeImmutable('now');
            $clean = self::cleanPatch($patch);
            $rowNumber = null;
            if ($id) {
                $idx = array_search($id, array_column($data['records'], 'APPLICANT ID'), true);
                if ($idx === false) throw new RuntimeException('Applicant not found. It may have been deleted from the sheet.');
                $rec = $data['records'][$idx];
                $rowNumber = $data['rowNumbers'][$idx];
                if ($expectedUpdatedAt && ($rec['UPDATED AT'] ?? '') !== '' && $rec['UPDATED AT'] !== $expectedUpdatedAt) {
                    return ['ok' => false, 'conflict' => true, 'record' => $rec,
                        'message' => 'Someone else (' . ($rec['UPDATED BY'] ?: 'another user') . ') changed this applicant. Your screen has been refreshed; please redo your change.'];
                }
                $before = $rec;
            } else {
                if (($clean['FULL NAME'] ?? '') === '') throw new RuntimeException('Full name is required.');
                $dup = self::findDuplicate($data['records'], $clean['FULL NAME'], $clean['HIRING DATE'] ?? '', $clean['EMAIL ADDRESS'] ?? '');
                if ($dup && empty($patch['__allowDuplicate'])) {
                    return ['ok' => false, 'duplicate' => true, 'record' => $dup,
                        'message' => $dup['FULL NAME'] . ' already exists (stage: ' . ($dup['STAGE'] ?: 'none') . '). Open the existing record instead, or save again to add anyway.'];
                }
                $rec = self::blankRecord();
                $rec['APPLICANT ID'] = W::uuid();
                $rec['STAGE'] = Config::STAGES[0];
                $rec['CREATED AT'] = W::iso($now);
                $rec['DATE ENCODED'] = W::today();
                foreach (Config::REQUIREMENTS as $q) $rec[$q] = 'PENDING';
                $before = [];
            }
            foreach ($clean as $k => $v) $rec[$k] = $v;
            if (in_array($rec['STAGE'], Config::EXIT_STAGES, true) && trim((string) ($rec['EXIT REASON'] ?? '')) === '') {
                throw new RuntimeException('Please enter a reason for ' . $rec['STAGE'] . '.');
            }
            self::computeRequirements($rec);
            $rec['UPDATED AT'] = W::iso($now);
            $rec['UPDATED BY'] = $user;

            $this->writeRecord($data, $rec, $rowNumber);
            $this->logChanges($rec['APPLICANT ID'], $rec['FULL NAME'], $before, $rec, $user, $now, $id ? 'UPDATE' : 'CREATE');

            // Put the person in the right sheet tabs (RECRUITMENT, ONBOARDING, ...).
            $notice = '';
            try {
                $allow = [];
                foreach ($clean as $k => $v) if ($v === '') $allow[$k] = true;
                $sx = new Sync($this->sb);
                $res = $sx->project($rec, $allow);
                $notice = Sync::summary($res) . $this->protectedNote();
                if ($notice) $this->logNote($rec, $user, $now, $notice);
            } catch (Throwable $e) {
                $notice = 'Saved, but the sheet tabs could not be updated: ' . $e->getMessage() . ' (run "Tidy up tabs" on the setup page to fix).';
                $this->logNote($rec, $user, $now, $notice);
            }
            return ['ok' => true, 'record' => $rec, 'notice' => $notice];
        } finally {
            $this->unlock();
        }
    }

    /**
     * Batch upload: creates many applicants at once (one read of APPLICANTS, then each person is added to the tabs).
     * $rows: list of field => value (FULL NAME required; dates as YYYY-MM-DD). People already in the system
     * (same name and hiring date) are skipped unless $allowDuplicates. Returns one result per row, in order.
     */
    public function batchCreate(array $rows, string $actor, bool $allowDuplicates = false): array
    {
        $this->lock();
        try {
            $data = $this->readAll();
            $user = trim(substr(preg_replace("/[^\\w .,@'-]/u", '', $actor), 0, 60)) ?: 'Web app';
            $user .= ' (batch upload)';
            $now = new DateTimeImmutable('now');
            $sync = new Sync($this->sb);
            $results = []; $needLayout = false;
            foreach (array_slice($rows, 0, 50) as $i => $row) {
                try {
                    if (!is_array($row)) throw new RuntimeException('Bad row.');
                    if (isset($row['STAGE'])) $row['STAGE'] = W::normalizeStage($row['STAGE']);
                    if (isset($row['STAGE']) && !in_array($row['STAGE'], Config::STAGES, true)) $row['STAGE'] = '';
                    $clean = self::cleanPatch(array_intersect_key($row, array_flip(Config::BATCH_FIELDS)));
                    $clean = array_filter($clean, fn($v) => $v !== '');
                    if (($clean['FULL NAME'] ?? '') === '') throw new RuntimeException('Full name is missing.');
                    $dup = self::findDuplicate($data['records'], $clean['FULL NAME'], $clean['HIRING DATE'] ?? '', $clean['EMAIL ADDRESS'] ?? '');
                    if ($dup && !$allowDuplicates) {
                        $results[] = ['ok' => false, 'status' => 'duplicate', 'id' => $dup['APPLICANT ID'],
                            'message' => 'Already in the system (' . ($dup['STAGE'] ?: 'no stage') . ').'];
                        continue;
                    }
                    $rec = self::blankRecord();
                    $rec['APPLICANT ID'] = W::uuid();
                    $rec['STAGE'] = Config::STAGES[0];
                    $rec['CREATED AT'] = W::iso($now);
                    $rec['DATE ENCODED'] = W::today();
                    foreach (Config::REQUIREMENTS as $q) $rec[$q] = 'PENDING';
                    foreach ($clean as $k => $v) $rec[$k] = $v;
                    if (in_array($rec['STAGE'], Config::EXIT_STAGES, true)) $rec['EXIT REASON'] = 'Added by batch upload';
                    $rec['IMPORTED FROM'] = 'batch upload';
                    self::computeRequirements($rec);
                    $rec['UPDATED AT'] = W::iso($now);
                    $rec['UPDATED BY'] = $user;
                    $rn = $this->writeRecord($data, $rec, null);
                    $data['records'][] = $rec;
                    $data['rowNumbers'][] = $rn;
                    $this->logChanges($rec['APPLICANT ID'], $rec['FULL NAME'], [], $rec, $user, $now, 'CREATE');
                    $note = '';
                    try {
                        $res = $sync->project($rec, []);
                        if (array_intersect($res['added'], ['RECRUITMENT', 'DIRECT EMPLOYEES 2026'])) $needLayout = true;
                        $note = Sync::summary($res);
                        if ($note) $this->logNote($rec, $user, $now, $note);
                    } catch (Throwable $e) {
                        $note = 'Saved, but the sheet tabs could not be updated: ' . $e->getMessage();
                    }
                    $results[] = ['ok' => true, 'status' => 'added', 'id' => $rec['APPLICANT ID'], 'message' => $note];
                } catch (Throwable $e) {
                    $results[] = ['ok' => false, 'status' => 'error', 'message' => $e->getMessage()];
                }
            }
            return ['ok' => true, 'results' => $results, 'notice' => $this->protectedNote()];
        } finally {
            $this->unlock();
        }
    }

    /** Mentions cells the sheet's protection stopped us from writing (and forgets them). */
    public function protectedNote(): string
    {
        if (!($this->sb instanceof GoogleSheets) || !$this->sb->skipped) return '';
        $list = array_unique($this->sb->skipped);
        $this->sb->skipped = [];
        $tabs = [];
        foreach ($list as $r) if (preg_match("/^'(.+?)'!/", $r, $m)) $tabs[$m[1]] = true;
        $lead = $tabs ? ' NOT COMPLETE: the ' . implode(' and ', array_keys($tabs)) . ' tab' . (count($tabs) > 1 ? 's are' : ' is') .
            ' protected, so this person\'s row there could not be filled in.' : '';
        return $lead . ' Skipped protected cells: ' . implode(', ', array_slice($list, 0, 6)) . (count($list) > 6 ? ' and ' . (count($list) - 6) . ' more' : '') .
            '. Give the app\'s service account edit rights in Data > Protect sheets and ranges.';
    }

    // ===== Edits typed into the RECRUITMENT tab ===========================

    /**
     * Brings what encoders typed in RECRUITMENT into APPLICANTS:
     *  - a new row (name filled, no known Applicant ID) becomes a new applicant; the ID is written back to column U;
     *  - a changed cell in a known person's row updates that person (blank cells never wipe anything);
     * then the person's rows in the other tabs are updated as usual. Runs at most every $minGap seconds.
     */
    /** False when a tab row's values are clearly under the wrong headers (e.g. an email under APPLICATION STATUS). */
    public static function rowLooksRight(array $m): bool
    {
        return self::rowProblem($m) === null;
    }

    public function sheetStateFile(): string
    {
        $k = Config::spreadsheetId() . ($this->sb instanceof FakeSheets ? '|' . $this->sb->file() : '');
        return sys_get_temp_dir() . '/obt_sheet_' . md5($k) . '.json';
    }

    /** What the last pull saw in RECRUITMENT: which people have a row there (id => row), and rows it couldn't read. */
    public function sheetState(): array
    {
        $f = $this->sheetStateFile();
        $j = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
        return is_array($j) ? $j : ['linked' => [], 'problems' => [], 'waiting' => []];
    }

    public function pullRecruitment(int $minGap = 20, int $max = 60): array
    {
        $stamp = sys_get_temp_dir() . '/obt_pull_' . md5(Config::spreadsheetId());
        if ($minGap > 0 && is_file($stamp) && time() - filemtime($stamp) < $minGap) return ['skipped' => true];
        @touch($stamp);
        $spec = null;
        foreach (Sync::specs() as $sp) if ($sp['name'] === 'RECRUITMENT') $spec = $sp;
        if (!$spec || !$this->hasMaster() || !isset($this->sb->meta()['RECRUITMENT'])) return ['skipped' => true];

        $this->lock();
        try {
            $data = $this->readAll();
            $sync = new Sync($this->sb);
            $badRows = 0; $needLayout = false;
            $byId = [];
            foreach ($data['records'] as $i => $r) {
                $byId[$r['APPLICANT ID']] = $i;
                foreach (W::otherIds($r) as $x) $byId[$x] = $i;
            }
            $skipFields = ['CUT OFF', 'REQUIREMENTS STATUS', 'MISSING REQUIREMENTS'];
            $now = new DateTimeImmutable('now');
            $created = 0; $updated = 0; $notes = []; $recRows = [];
            $orig = $data['records'];
            $problems = []; $waiting = []; $linked = []; $rowOf = [];
            // RECRUITMENT: new rows become applicants. ONBOARDING: edits to people already in the system (e.g. ASSIGNED TO,
            // requirements) are brought in too; it never creates anyone.
            foreach ([['RECRUITMENT', true], ['ONBOARDING', false]] as [$tabName, $canCreate]) {
            if (!isset($this->sb->meta()[$tabName])) continue;
            $rows = $sync->tabValues($tabName) ?? [];
            $spec = null;
            foreach (Sync::specs() as $sp) if ($sp['name'] === $tabName) $spec = $sp;   // columns as the tab's header shows them
            if (!$spec) continue;
            if ($tabName === 'RECRUITMENT') $recRows = $rows;
            $who = 'sheet edit (' . $tabName . ')';
            $idNames = [];   // ID -> name seen in this pull (a row copied with its ID belongs to someone else)
            foreach ($rows as $ri => $row) {
                if ($created + $updated >= $max) break;
                $name = trim((string) ($row[$spec['nameCol'] - 1] ?? ''));
                if ($name === '' || str_starts_with($name, "\0")) continue;
                $sheetRow = $spec['first'] + $ri;
                $m = self::mapRow($spec, $row);
                if (($why = self::rowProblem($m)) !== null) {   // values in the wrong columns: never copy them
                    $badRows++;
                    if ($tabName === 'RECRUITMENT') $problems[] = ['row' => $sheetRow, 'name' => $name, 'reason' => $why];
                    continue;
                }
                $rowId = $m['APPLICANT ID'];
                $forceId = false;
                if ($rowId !== '' && isset($idNames[$rowId]) && $idNames[$rowId] !== W::looseKey($name, '')) {
                    $rowId = ''; $forceId = true;   // same ID on two different people: this row gets its own
                }
                $idx = ($rowId !== '' && isset($byId[$rowId])) ? $byId[$rowId] : null;
                if ($idx === null) {
                    $idx = self::matchIndex($data['records'], $name, (string) ($m['HIRING DATE'] ?? ''), (string) ($m['EMAIL ADDRESS'] ?? ''), true);
                    if ($idx !== null && $rowId !== '') {
                        // A row whose ID the system doesn't know, but the person is known: remember that ID too.
                        $kr = $data['records'][$idx];
                        $o = W::otherIds($kr);
                        if (!in_array($rowId, $o, true) && $rowId !== $kr['APPLICANT ID']) {
                            $o[] = $rowId; $kr['OTHER IDS'] = implode(',', $o);
                            $this->writeRecord($data, $kr, $data['rowNumbers'][$idx]);
                            $data['records'][$idx] = $kr; $orig[$idx]['OTHER IDS'] = $kr['OTHER IDS'];
                            $byId[$rowId] = $idx;
                        }
                    }
                }
                if ($rowId !== '') $idNames[$rowId] = W::looseKey($name, '');
                if ($idx === null && $canCreate && ($m['HIRING DATE'] ?? '') === '') {
                    // Not added until the row has a hiring date, so a half-typed row can't create a second record later.
                    if ($tabName === 'RECRUITMENT') $waiting[] = ['row' => $sheetRow, 'name' => $name, 'reason' => 'no HIRING DATE yet'];
                    continue;
                }
                if ($idx === null && !$canCreate) continue;
                if ($idx !== null && isset($rowOf[$tabName][$idx])) {
                    // The same person on two rows: only the first row is read, so the two can't keep overwriting each other.
                    if ($tabName === 'RECRUITMENT') $problems[] = ['row' => $sheetRow, 'name' => $name, 'reason' => 'same person as row ' . $rowOf[$tabName][$idx] . ' (delete one of the two rows)'];
                    continue;
                }
                if ($idx !== null) $rowOf[$tabName][$idx] = $sheetRow;
                if ($idx !== null && ($m['APPLICANT ID'] === '' || $forceId)) {
                    // Link the row to its person: write the ID into the row (the only non-status cell the app fills in).
                    $this->sb->write($tabName, $sheetRow, $spec['idCol'], [$data['records'][$idx]['APPLICANT ID']]);
                    $idNames[$data['records'][$idx]['APPLICANT ID']] = W::looseKey($name, '');
                }
                if ($idx !== null && $tabName === 'RECRUITMENT') $linked[$data['records'][$idx]['APPLICANT ID']] = $sheetRow;
                if ($idx !== null) {
                    $rec = $data['records'][$idx];
                    $before = $rec;
                    $changed = false;
                    foreach ($spec['fields'] as $f) {
                        if (in_array($f, $skipFields, true)) continue;
                        if ($f === 'FULL NAME' && $rowId === '') continue;   // matched by name/email: keep the name already in the system
                        $v = (string) ($m[$f] ?? '');
                        if ($v === '') continue;
                        if ($f === 'STAGE' && !in_array($v, Config::STAGES, true)) continue;
                        if (in_array($f, Config::DATE_FIELDS, true) && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) continue;
                        if (in_array($f, Config::REQUIREMENTS, true) && !in_array($v, Config::REQUIREMENT_VALUES, true)) continue;
                        if (Sync::same($v, $rec[$f] ?? '')) continue;
                        // Only cells that were changed in the sheet count. A row still showing the value the system had
                        // before this pull (another copy of the person, or the other tab) must not undo a fresh edit.
                        if (isset($orig[$idx]) && Sync::same($v, $orig[$idx][$f] ?? '')) continue;
                        $rec[$f] = $v;
                        $changed = true;
                    }
                    if (!$changed && $rowId !== '') continue;
                    if (in_array($rec['STAGE'], Config::EXIT_STAGES, true) && trim((string) ($rec['EXIT REASON'] ?? '')) === '') $rec['EXIT REASON'] = 'Set in ' . $tabName . ' tab';
                    self::computeRequirements($rec, true);
                    if ($changed) {
                        $rec['UPDATED AT'] = W::iso($now);
                        $rec['UPDATED BY'] = $who;
                        $this->writeRecord($data, $rec, $data['rowNumbers'][$idx]);
                        $this->logChanges($rec['APPLICANT ID'], $rec['FULL NAME'], $before, $rec, $who, $now, 'UPDATE');
                        $data['records'][$idx] = $rec;
                        $updated++;
                    }
                    $res = $sync->project($rec, []);
                    if (array_intersect($res['added'], ['RECRUITMENT', 'DIRECT EMPLOYEES 2026'])) $needLayout = true;
                    $note = Sync::summary($res);
                    if ($changed && $note && ($res['added'] || $res['removed'] || $res['moved'])) $this->logNote($rec, $who, $now, $note);
                } else {
                    $rec = self::blankRecord();
                    foreach ($m as $k => $v) if (array_key_exists($k, $rec) && $v !== '') $rec[$k] = $v;
                    $rec['APPLICANT ID'] = $rowId !== '' ? $rowId : W::uuid();
                    if (!in_array($rec['STAGE'], Config::STAGES, true)) $rec['STAGE'] = Config::STAGES[0];
                    if (in_array($rec['STAGE'], Config::EXIT_STAGES, true) && $rec['EXIT REASON'] === '') $rec['EXIT REASON'] = 'Set in RECRUITMENT tab';
                    if ($rec['DATE ENCODED'] === '') $rec['DATE ENCODED'] = W::today();
                    foreach (Config::REQUIREMENTS as $q) $rec[$q] = 'PENDING';
                    $rec['CREATED AT'] = W::iso($now);
                    $rec['UPDATED AT'] = W::iso($now);
                    $rec['UPDATED BY'] = $who;
                    $rec['IMPORTED FROM'] = 'typed in RECRUITMENT';
                    self::computeRequirements($rec);
                    if ($forceId) $this->sb->write($tabName, $sheetRow, $spec['idCol'], [$rec['APPLICANT ID']]);
                    if ($tabName === 'RECRUITMENT') $linked[$rec['APPLICANT ID']] = $sheetRow;
                    $idNames[$rec['APPLICANT ID']] = W::looseKey($name, '');
                    $rowOf[$tabName][count($data['records'])] = $sheetRow;
                    $rn = $this->writeRecord($data, $rec, null);
                    $data['records'][] = $rec;
                    $data['rowNumbers'][] = $rn;
                    $i = count($data['records']) - 1;
                    $byId[$rec['APPLICANT ID']] = $i;
                    $this->logChanges($rec['APPLICANT ID'], $rec['FULL NAME'], [], $rec, $who, $now, 'CREATE');
                    $res = $sync->project($rec, []);
                    if (array_intersect($res['added'], ['RECRUITMENT', 'DIRECT EMPLOYEES 2026'])) $needLayout = true;
                    $note = Sync::summary($res);
                    if ($note) $this->logNote($rec, $who, $now, $note);
                    $created++;
                }
            }
            }
            $this->sb->flush();
            $cleaned = [];
            try { $cleaned = $this->cleanEmptyRows(false, true, $recRows)['rows']; } catch (Throwable $e) {}
            $hash = md5(json_encode($recRows));
            $needs = false;
            try { $needs = $sync->needsArrange('RECRUITMENT'); } catch (Throwable $e) {}
            $sheet = ['at' => W::iso($now), 'linked' => $linked, 'problems' => $problems, 'waiting' => $waiting];
            @file_put_contents($this->sheetStateFile(), json_encode($sheet));
            return ['created' => $created, 'updated' => $updated, 'skippedRows' => $badRows, 'hash' => $hash, 'needsArrange' => $needs,
                'problems' => $problems, 'waiting' => $waiting, 'cleanedRows' => $cleaned];
        } finally {
            $this->unlock();
        }
    }

    // ===== HISTORY ==========================================================

    private function histRow(DateTimeImmutable $when, string $user, string $id, string $name, string $action, string $field, string $change): array
    {
        return [W::localStamp($when), W::cellText($user), $id, W::cellText($name), $action, $field, W::cellText($change)];
    }

    public function logChanges(string $id, string $name, array $before, array $after, string $user, DateTimeImmutable $when, string $action): void
    {
        if (!isset($this->sb->meta()[Config::HISTORY])) return;
        $rows = [];
        if ($action === 'CREATE') {
            $rows[] = $this->histRow($when, $user, $id, $name, 'CREATE', '', 'Added applicant (stage: ' . $after['STAGE'] . ')');
        } else {
            foreach (array_merge(Config::editable(), ['REQUIREMENTS STATUS']) as $k) {
                $a = (string) ($before[$k] ?? '');
                $b = (string) ($after[$k] ?? '');
                if ($a !== $b) $rows[] = $this->histRow($when, $user, $id, $name, $k === 'STAGE' ? 'STAGE' : 'UPDATE', $k, ($a ?: '(blank)') . ' → ' . ($b ?: '(blank)'));
            }
        }
        $this->sb->append(Config::HISTORY, $rows);
    }

    public function logNote(array $rec, string $user, DateTimeImmutable $when, string $text): void
    {
        if (!isset($this->sb->meta()[Config::HISTORY])) return;
        $this->sb->append(Config::HISTORY, [$this->histRow($when, $user, $rec['APPLICANT ID'], $rec['FULL NAME'] ?? '', 'SYNC', '', $text)]);
    }

    /** All HISTORY rows, oldest first, as [whenIso, user, id, name, action, field, change]. */
    private function historyRows(): array
    {
        if (!isset($this->sb->meta()[Config::HISTORY])) return [];
        $rows = $this->sb->read([[Config::HISTORY, 2, null, 7]], 'UNFORMATTED_VALUE')[0];
        $out = [];
        foreach ($rows as $r) {
            $w = $r[0];
            if (is_int($w) || is_float($w)) $when = W::iso(W::serialToDate((float) $w));
            else { $t = strtotime((string) $w); $when = $t ? W::iso(new DateTimeImmutable('@' . $t)) : (string) $w; }
            $out[] = [$when, W::text($r[1]), W::text($r[2]), W::text($r[3]), W::text($r[4]), W::text($r[5]), W::text($r[6])];
        }
        return $out;
    }

    public function history(string $id): array
    {
        $items = [];
        foreach (array_reverse($this->historyRows()) as $r) {
            if ($r[2] !== $id) continue;
            $items[] = ['when' => $r[0], 'user' => $r[1], 'action' => $r[4], 'field' => $r[5], 'change' => $r[6]];
            if (count($items) >= 200) break;
        }
        return $items;
    }

    public function recentActivity(int $limit = 25): array
    {
        $out = [];
        $seen = [];
        foreach (array_slice(array_reverse($this->historyRows()), 0, 300) as $r) {
            if (count($out) >= $limit) break;
            if ($r[4] === 'IMPORT' || $r[2] === '') continue;
            $key = $r[2] . '|' . $r[0] . '|' . $r[4];
            if (isset($seen[$key]) && $r[4] !== 'STAGE') continue;
            $seen[$key] = true;
            $out[] = ['when' => $r[0], 'user' => $r[1], 'id' => $r[2], 'name' => $r[3], 'action' => $r[4], 'field' => $r[5], 'change' => $r[6]];
        }
        return $out;
    }

    // ===== Setup, import and tidy-up ========================================

    /** Creates APPLICANTS and HISTORY if missing, and adds missing columns. Never deletes anything. */
    public function setup(): string
    {
        $meta = $this->sb->meta();
        $cols = Config::columns();
        $done = [];
        if (!isset($meta[Config::MASTER])) {
            $text = []; $dates = [];
            foreach ($cols as $i => $c) { if (in_array($c, Config::DATE_FIELDS, true)) $dates[] = $i + 1; else $text[] = $i + 1; }
            $this->sb->addSheet(Config::MASTER, $cols, $text, $dates);
            $done[] = 'created APPLICANTS';
        } else {
            $head = $this->sb->read([[Config::MASTER, 1, 1, max(1, $meta[Config::MASTER]['cols'])]], 'FORMATTED_VALUE')[0][0] ?? [];
            $headers = array_map(fn($h) => trim((string) $h), $head);
            while ($headers && end($headers) === '') array_pop($headers);
            $missing = array_values(array_diff($cols, $headers));
            if ($missing) {
                $this->sb->ensureRows(Config::MASTER, 2);
                $this->sb->ensureCols(Config::MASTER, count($headers) + count($missing));
                $this->sb->write(Config::MASTER, 1, count($headers) + 1, $missing, true);
                $this->sb->flush();
                $done[] = 'added ' . count($missing) . ' column(s) to APPLICANTS';
            }
        }
        if (!isset($this->sb->meta(true)[Config::HISTORY])) {
            $this->sb->addSheet(Config::HISTORY, Config::HISTORY_HEADERS, [2, 3, 4, 5, 6, 7], []);
            $done[] = 'created HISTORY';
        }
        $this->sb->meta(true);
        return $done ? ucfirst(implode(', ', $done)) . '.' : 'APPLICANTS and HISTORY are ready.';
    }

    /**
     * Copies everyone from the tabs into APPLICANTS, one row per person (the tabs are only read).
     * People already in APPLICANTS (same ID, or same name + hiring date) are skipped. Safe to run again.
     * preview=true: counts only, writes nothing.
     */
    public function import(bool $preview): array
    {
        if (!$preview) $this->setup();
        $existing = $this->hasMaster() ? $this->readAll() : ['headers' => Config::columns(), 'records' => [], 'rowNumbers' => []];
        $seenIds = []; $seenNames = [];
        foreach ($existing['records'] as $r) {
            if ($r['APPLICANT ID'] ?? '') $seenIds[$r['APPLICANT ID']] = true;
            foreach (W::otherIds($r) as $x) $seenIds[$x] = true;
            $seenNames[W::nameKey($r['FULL NAME'] ?? '', $r['HIRING DATE'] ?? '')] = true;
            $seenNames[W::looseKey($r['FULL NAME'] ?? '', $r['HIRING DATE'] ?? '')] = true;
        }
        $stats = ['read' => 0, 'merged' => 0, 'alreadyThere' => 0, 'added' => 0];
        $byKey = []; $order = [];
        $reader = new Sync($this->sb, true);
        $ranks = ['RECRUITMENT' => 1, 'ONBOARDING' => 2, 'COMPLETE REQUIREMENTS' => 3, 'DIRECT EMPLOYEES 2026' => 4, 'WITHDRAW' => 5];
        $specs = []; $tabValues = [];
        foreach (Sync::specs() as $s) $tabValues[$s['name']] = $reader->tabValues($s['name']) ?? [];
        // Specs AFTER loading: columns as each tab's header row shows them (a new column, e.g. EMPLOYEE NO., shifts them).
        foreach (Sync::specs() as $s) $specs[$s['name']] = $s;
        foreach ($ranks as $name => $rank) {
            if (!isset($specs[$name])) continue;
            $values = $tabValues[$name] ?? [];
            foreach ($values as $row) {
                $r = self::mapRow($specs[$name], $row);
                if (($r['FULL NAME'] ?? '') === '') continue;
                if (self::rowProblem($r) !== null) continue;   // values under the wrong headers: never import them
                $stats['read']++;
                if ($name === 'DIRECT EMPLOYEES 2026') $r['STAGE'] = 'DEPLOYED';
                $r['__rank'] = $rank;
                $r['IMPORTED FROM'] = $name;
                if ((($r['APPLICANT ID'] ?? '') !== '' && isset($seenIds[$r['APPLICANT ID']])) || isset($seenNames[W::nameKey($r['FULL NAME'], $r['HIRING DATE'] ?? '')]) || isset($seenNames[W::looseKey($r['FULL NAME'], $r['HIRING DATE'] ?? '')])) {
                    $stats['alreadyThere']++;
                    continue;
                }
                $nameKey = 'N:' . W::nameKey($r['FULL NAME'], $r['HIRING DATE'] ?? '');
                $idKey = ($r['APPLICANT ID'] ?? '') !== '' ? 'I:' . $r['APPLICANT ID'] : '';
                $t = ($idKey && isset($byKey[$idKey])) ? $byKey[$idKey] : ($byKey[$nameKey] ?? null);
                if ($t !== null) {
                    $target = &$order[$t];
                    if (($r['APPLICANT ID'] ?? '') !== '' && ($target['APPLICANT ID'] ?? '') !== '' && $r['APPLICANT ID'] !== $target['APPLICANT ID']) {
                        $others = W::otherIds($target);
                        if (!in_array($r['APPLICANT ID'], $others, true)) $others[] = $r['APPLICANT ID'];
                        $target['OTHER IDS'] = implode(',', $others);
                    }
                    self::mergeInto($target, $r);
                    unset($target);
                    $stats['merged']++;
                } else {
                    $order[] = $r;
                    $t = count($order) - 1;
                }
                if ($idKey) $byKey[$idKey] = $t;
                $byKey[$nameKey] = $t;
            }
        }
        $now = new DateTimeImmutable('now');
        $recs = [];
        foreach ($order as $r) {
            $rec = self::blankRecord();
            foreach ($rec as $k => $_) if (isset($r[$k])) $rec[$k] = $r[$k];
            if ($rec['APPLICANT ID'] === '') $rec['APPLICANT ID'] = W::uuid();
            $st = $rec['STAGE'] !== '' ? W::normalizeStage($rec['STAGE']) : '';
            $rec['STAGE'] = in_array($st, Config::STAGES, true) ? $st : ($st ?: Config::STAGES[0]);
            self::computeRequirements($rec, true);
            $rec['CREATED AT'] = W::iso($now);
            $rec['UPDATED AT'] = W::iso($now);
            $rec['UPDATED BY'] = 'import';
            $recs[] = $rec;
        }
        $stats['added'] = count($recs);
        if (!$preview && $recs) {
            $data = $this->readAll();
            $next = ($data['rowNumbers'] ? max($data['rowNumbers']) : 1) + 1;
            $this->sb->ensureRows(Config::MASTER, $next + count($recs));
            foreach ($recs as $i => $rec) $this->writeRecordNoFlush($data['headers'], $rec, $next + $i);
            $this->sb->flush();
            $hist = array_map(fn($rec) => $this->histRow($now, 'import', $rec['APPLICANT ID'], $rec['FULL NAME'], 'IMPORT', '', 'Imported from ' . $rec['IMPORTED FROM']), $recs);
            foreach (array_chunk($hist, 500) as $chunk) $this->sb->append(Config::HISTORY, $chunk);
        }
        $msg = 'Rows read from the tabs: ' . $stats['read'] . '. Merged duplicates: ' . $stats['merged'] .
            '. Already in APPLICANTS: ' . $stats['alreadyThere'] . '. ' . ($preview ? 'Would add: ' : 'New applicants added: ') . $stats['added'] . '.';
        return ['ok' => true, 'message' => $msg, 'stats' => $stats];
    }

    private function writeRecordNoFlush(array $headers, array $rec, int $row): void
    {
        $runs = [];
        foreach ($headers as $c => $h) {
            if ($h === '' || !array_key_exists($h, $rec)) continue;
            $isDate = in_array($h, Config::DATE_FIELDS, true) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $rec[$h]);
            $last = count($runs) - 1;
            if ($last >= 0 && $runs[$last]['end'] === $c - 1 && $runs[$last]['date'] === (bool) $isDate) {
                $runs[$last]['vals'][] = (string) $rec[$h]; $runs[$last]['end'] = $c;
            } else {
                $runs[] = ['start' => $c, 'end' => $c, 'date' => (bool) $isDate, 'vals' => [(string) $rec[$h]]];
            }
        }
        foreach ($runs as $r) $this->sb->write(Config::MASTER, $row, $r['start'] + 1, $r['vals'], !$r['date']);
    }

    /** One tab row -> APPLICANTS fields. */
    public static function mapRow(array $spec, array $v): array
    {
        $g = fn($c) => W::text($v[$c - 1] ?? '');
        $r = [];
        foreach ($spec['fields'] as $c => $f) $r[$f] = $g($c);
        $r['APPLICANT ID'] = $g($spec['idCol']);
        if ($spec['map'] === 'withdraw') {
            $status = strtoupper($g(7));
            $r['STAGE'] = str_contains($status, 'RESIGN') ? 'RESIGNED' : (str_contains($status, 'CANCEL') ? 'CANCELLED' : 'WITHDRAWN');
            $r['EXIT REASON'] = $g(15) ?: 'Imported from WITHDRAW tab';
            $r['NOTES'] = 'Status before exit: ' . ($status ?: 'n/a') . '. Approvals (old columns L/M): ' . ($g(12) ?: '-') . ' / ' . ($g(13) ?: '-');
            return $r;
        }
        $r['STAGE'] = W::normalizeStage($r['STAGE'] ?? '');
        if ($spec['map'] === 'onboarding') {
            foreach (Config::REQUIREMENTS as $q) $r[$q] = strtoupper($r[$q] ?? '');
            $missing = $r['MISSING REQUIREMENTS'] ?? '';
            unset($r['MISSING REQUIREMENTS']);
            if (strlen($missing) > 2) $r['NOTES'] = 'Missing (old sheet): ' . $missing;
        }
        return $r;
    }

    private static function mergeInto(array &$target, array $r): void
    {
        foreach ($r as $k => $val) {
            if (in_array($k, ['__rank', 'STAGE', 'IMPORTED FROM', 'OTHER IDS', 'APPLICANT ID'], true)) continue;
            if ($val === '' || $val === null) continue;
            if (in_array($k, Config::REQUIREMENTS, true)) {
                if (($target[$k] ?? '') !== 'COMPLETE') $target[$k] = $val;
            } elseif ($k === 'NOTES' && ($target[$k] ?? '') !== '' && $target[$k] !== $val) {
                $target[$k] .= ' | ' . $val;
            } elseif (($target[$k] ?? '') === '' || $r['__rank'] >= $target['__rank']) {
                $target[$k] = $val;
            }
        }
        if ($r['__rank'] >= $target['__rank'] && ($r['STAGE'] ?? '') !== '') {
            $target['STAGE'] = $r['STAGE'];
            $target['__rank'] = $r['__rank'];
        }
        if (!str_contains((string) $target['IMPORTED FROM'], $r['IMPORTED FROM'])) $target['IMPORTED FROM'] .= ', ' . $r['IMPORTED FROM'];
    }

    /**
     * Data clean-up in APPLICANTS (run Tidy up afterwards to copy it to the tabs):
     *  - CUT OFF set from the hiring date (8-22 / 23-7 periods);
     *  - a STAGE that is not a real stage (e.g. a department typed in the status column) becomes
     *    the stage it names, or FOR REQUIREMENTS if it names none.
     * preview=true: counts only.
     */
    public function fixData(bool $preview): array
    {
        $this->lock();
        try {
            $data = $this->readAll();
            $cols = ['CUT OFF' => array_search('CUT OFF', $data['headers'], true), 'STAGE' => array_search('STAGE', $data['headers'], true)];
            foreach ($cols as $k => $c) if ($c === false) throw new RuntimeException('APPLICANTS has no ' . $k . ' column.');
            $changes = []; $noDate = 0; $ex = ['CUT OFF' => [], 'STAGE' => []]; $count = ['CUT OFF' => 0, 'STAGE' => 0];
            foreach ($data['records'] as $i => $rec) {
                $want = W::cutOffFor((string) ($rec['HIRING DATE'] ?? ''));
                if ($want === '') { if (($rec['CUT OFF'] ?? '') === '') $noDate++; }
                elseif (($rec['CUT OFF'] ?? '') !== $want) $changes[] = [$i, 'CUT OFF', $rec['CUT OFF'] ?? '', $want];
                $st = (string) ($rec['STAGE'] ?? '');
                if (!in_array($st, Config::STAGES, true)) {
                    $n = W::normalizeStage($st);
                    $changes[] = [$i, 'STAGE', $st, in_array($n, Config::STAGES, true) ? $n : Config::STAGES[0]];
                }
            }
            foreach ($changes as [$i, $f, $old, $new]) {
                $count[$f]++;
                if (count($ex[$f]) < 4) $ex[$f][] = $data['records'][$i]['FULL NAME'] . ': ' . ($old ?: '(blank)') . ' → ' . $new;
            }
            if (!$preview && $changes) {
                $now = new DateTimeImmutable('now');
                $hist = [];
                foreach ($changes as [$i, $f, $old, $new]) {
                    $rec = $data['records'][$i];
                    $this->sb->write(Config::MASTER, $data['rowNumbers'][$i], $cols[$f] + 1, [$new], true);
                    $hist[] = $this->histRow($now, 'data fix', $rec['APPLICANT ID'], $rec['FULL NAME'], $f === 'STAGE' ? 'STAGE' : 'UPDATE', $f, ($old ?: '(blank)') . ' → ' . $new);
                }
                $this->sb->flush();
                if (isset($this->sb->meta()[Config::HISTORY])) foreach (array_chunk($hist, 500) as $chunk) $this->sb->append(Config::HISTORY, $chunk);
            }
            return ['ok' => true, 'cutoffs' => $count['CUT OFF'], 'stages' => $count['STAGE'], 'noHiringDate' => $noDate,
                'examples' => array_merge($ex['CUT OFF'], $ex['STAGE'])];
        } finally {
            $this->unlock();
        }
    }

    /**
     * Makes the tabs match APPLICANTS for records [offset, offset+limit).
     * preview=true goes through everyone and changes nothing.
     */
    private static function arrangeStamp(): string
    {
        return sys_get_temp_dir() . '/obt_arranged_' . md5(Config::spreadsheetId());
    }

    /**
     * Tidies RECRUITMENT (sort by hiring date, merged CUT OFF groups) only when nobody has typed in it for
     * $quietMinutes, so rows never jump while someone is encoding. $pull is pullRecruitment()'s result.
     */
    /**
     * Same person saved twice (same name in any order + same hiring date). Keeps the older record, fills its blanks
     * from the newer one, remembers the newer ID under OTHER IDS (so tab rows that carry it still find the person)
     * and deletes the newer row from APPLICANTS. Tab rows are not deleted.
     */
    public function mergeDuplicates(bool $preview): array
    {
        $this->lock();
        try {
            $data = $this->readAll();
            // Same name in any order, and the same hiring date, or a missing hiring date, or both still in progress.
            $byName = [];
            foreach ($data['records'] as $i => $r) {
                if (trim((string) ($r['FULL NAME'] ?? '')) === '') continue;
                $byName[W::looseKey($r['FULL NAME'], '')][] = $i;
            }
            $done = ['DEPLOYED', ...Config::EXIT_STAGES];
            $groups = [];
            foreach ($byName as $list) {
                if (count($list) < 2) continue;
                usort($list, fn($a, $b) => strcmp((string) ($data['records'][$a]['CREATED AT'] ?? ''), (string) ($data['records'][$b]['CREATED AT'] ?? '')) ?: $a <=> $b);
                $clusters = [];
                foreach ($list as $i) {
                    $r = $data['records'][$i];
                    $placed = false;
                    foreach ($clusters as &$c) {
                        $k = $data['records'][$c[0]];
                        $d1 = (string) ($k['HIRING DATE'] ?? ''); $d2 = (string) ($r['HIRING DATE'] ?? '');
                        $bothOpen = !in_array($k['STAGE'] ?? '', $done, true) && !in_array($r['STAGE'] ?? '', $done, true);
                        if ($d1 === $d2 || $d1 === '' || $d2 === '' || $bothOpen) { $c[] = $i; $placed = true; break; }
                    }
                    unset($c);
                    if (!$placed) $clusters[] = [$i];
                }
                foreach ($clusters as $c) if (count($c) > 1) $groups[] = $c;
            }
            $now = new DateTimeImmutable('now');
            $merged = []; $deleteRows = [];
            foreach ($groups as $g) {
                if (count($g) < 2) continue;
                usort($g, fn($a, $b) => strcmp((string) ($data['records'][$a]['CREATED AT'] ?? ''), (string) ($data['records'][$b]['CREATED AT'] ?? '')) ?: $a <=> $b);
                $keep = array_shift($g);
                $rec = $data['records'][$keep];
                $before = $rec;
                $others = W::otherIds($rec);
                foreach ($g as $j) {
                    $dup = $data['records'][$j];
                    foreach ($dup as $k => $v) {
                        if (in_array($k, ['APPLICANT ID', 'OTHER IDS', 'CREATED AT', 'IMPORTED FROM'], true)) continue;
                        if (trim((string) ($rec[$k] ?? '')) === '' && trim((string) $v) !== '') $rec[$k] = $v;
                    }
                    $others[] = $dup['APPLICANT ID'];
                    foreach (W::otherIds($dup) as $x) $others[] = $x;
                    $deleteRows[] = $data['rowNumbers'][$j];
                    $merged[] = $dup['FULL NAME'] . ' -> ' . $rec['FULL NAME'] . ' (' . $rec['HIRING DATE'] . ')';
                }
                $rec['OTHER IDS'] = implode(',', array_values(array_unique(array_filter($others))));
                if ($preview) continue;
                self::computeRequirements($rec, true);
                $rec['UPDATED AT'] = W::iso($now);
                $rec['UPDATED BY'] = 'merge duplicates';
                $this->writeRecord($data, $rec, $data['rowNumbers'][$keep]);
                $this->logChanges($rec['APPLICANT ID'], $rec['FULL NAME'], $before, $rec, 'merge duplicates', $now, 'UPDATE');
            }
            if (!$preview && $deleteRows) { $this->sb->deleteRows(Config::MASTER, $deleteRows); $this->sb->flush(); }
            return ['ok' => true, 'count' => count($merged), 'merged' => $merged];
        } finally {
            $this->unlock();
        }
    }

    /**
     * RECRUITMENT rows with no name and nothing typed except the app's own cells (status columns, Applicant ID):
     * left behind when a person's details were deleted. Clears those cells so the row is truly empty.
     * withIdOnly: only rows that still carry an Applicant ID (certainly the app's leftovers; safe while people type).
     */
    public function cleanEmptyRows(bool $preview, bool $withIdOnly, ?array $rows = null): array
    {
        $only = Sync::writeOnly('RECRUITMENT');
        if ($only === null || !isset($this->sb->meta()['RECRUITMENT'])) return ['ok' => true, 'rows' => []];
        if ($rows === null) { $sync = new Sync($this->sb, true); $rows = $sync->tabValues('RECRUITMENT') ?? []; }
        $spec = null;
        foreach (Sync::specs() as $sp) if ($sp['name'] === 'RECRUITMENT') $spec = $sp;   // after loading: columns from the header
        if (!$spec) return ['ok' => true, 'rows' => []];
        $appCols = [$spec['idCol']];
        foreach ($spec['fields'] as $c => $f) if (in_array($f, $only, true)) $appCols[] = $c;
        $found = [];
        foreach ($rows as $i => $v) {
            if (trim((string) ($v[$spec['nameCol'] - 1] ?? '')) !== '') continue;
            $hasId = trim((string) ($v[$spec['idCol'] - 1] ?? '')) !== '';
            if ($withIdOnly && !$hasId) continue;
            $appFilled = false; $other = false;
            foreach ($v as $ci => $x) {
                $c = $ci + 1;
                if (trim((string) $x) === '' || str_starts_with((string) $x, "\0") || $c === $spec['cutoffCol']) continue;
                if (in_array($c, $appCols, true)) $appFilled = true; else { $other = true; break; }
            }
            if ($appFilled && !$other) $found[] = $spec['first'] + $i;
        }
        if (!$preview && $found) {
            foreach ($found as $r) foreach ($appCols as $c) $this->sb->write('RECRUITMENT', $r, $c, ['']);
            $this->sb->flush();
        }
        return ['ok' => true, 'rows' => $found];
    }

    /**
     * One-time repair (person's request, 2026-12-04): RECRUITMENT rows whose EMAIL ADDRESS holds a status
     * ("FOR REQUIREMENTS"...) instead of an email. Looks the person up in the other tabs and APPLICANTS (read only)
     * and puts the real email back when exactly one is found; otherwise empties the cell. If APPLICATION STATUS is
     * blank, the status found in the email cell is moved there.
     */
    public function repairEmails(bool $preview): array
    {
        $saved = Sync::$syncTabs;
        Sync::$syncTabs = array_keys(Config::TAB_RULES);   // read the other tabs too (nothing is written to them)
        try {
            $reader = new Sync($this->sb, true);
            $meta = $this->sb->meta();
            $specs = [];
            foreach (['RECRUITMENT', 'ONBOARDING', 'COMPLETE REQUIREMENTS', 'DIRECT EMPLOYEES 2026', 'WITHDRAW'] as $t) {
                if (!isset($meta[$t])) continue;
                $vals = $reader->tabValues($t) ?? [];
                foreach (Sync::specs() as $sp) if ($sp['name'] === $t) $specs[$t] = [$sp, $vals];
            }
        } finally {
            Sync::$syncTabs = $saved;
        }
        if (!isset($specs['RECRUITMENT'])) return ['ok' => true, 'rows' => []];
        $emails = [];
        $add = function ($name, $email) use (&$emails) {
            $e = strtolower(trim((string) $email));
            if (!preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $e) || trim((string) $name) === '') return;
            $emails[W::looseKey($name, '')][$e] = true;
        };
        foreach ($this->readAll()['records'] as $r) $add($r['FULL NAME'] ?? '', $r['EMAIL ADDRESS'] ?? '');
        foreach ($specs as $t => [$sp, $vals]) {
            $ec = array_search('EMAIL ADDRESS', $sp['fields'], true);
            if (!$ec) continue;
            foreach ($vals as $v) $add($v[$sp['nameCol'] - 1] ?? '', $v[$ec - 1] ?? '');
        }
        [$sp, $vals] = $specs['RECRUITMENT'];
        $ec = array_search('EMAIL ADDRESS', $sp['fields'], true);
        $sc = array_search('STAGE', $sp['fields'], true);
        $out = [];
        foreach ($vals as $i => $v) {
            $name = trim((string) ($v[$sp['nameCol'] - 1] ?? ''));
            $cur = trim((string) ($v[$ec - 1] ?? ''));
            if ($name === '' || $cur === '' || str_contains($cur, '@')) continue;
            $st = W::normalizeStage($cur);
            if ($st === '' || !in_array($st, Config::STAGES, true)) continue;   // only status words in the email cell
            $cands = array_keys($emails[W::looseKey($name, '')] ?? []);
            $new = count($cands) === 1 ? $cands[0] : '';
            $row = $sp['first'] + $i;
            $moveStage = $sc && trim((string) ($v[$sc - 1] ?? '')) === '';
            $out[] = ['row' => $row, 'name' => $name, 'was' => $cur, 'email' => $new, 'found' => count($cands), 'stageMoved' => $moveStage ? $st : ''];
            if (!$preview) {
                $this->sb->write('RECRUITMENT', $row, $ec, [$new]);
                if ($moveStage) $this->sb->write('RECRUITMENT', $row, $sc, [$st]);
            }
        }
        if (!$preview && $out) $this->sb->flush();
        return ['ok' => true, 'rows' => $out];
    }

    /**
     * Records made when a column (EMPLOYEE NO.) was added and the import read the tab one column off: the FULL NAME
     * holds an employee number and POSITION holds the real person's name. Removes them from APPLICANTS; anything that
     * was filled in on them in the app (assigned to, requirements, notes...) is copied to the real person when blank there.
     */
    public function removeShifted(bool $preview): array
    {
        $this->lock();
        try {
            $data = $this->readAll();
            $byName = [];
            foreach ($data['records'] as $i => $r) $byName[W::looseKey($r['FULL NAME'] ?? '', '')][] = $i;
            $sheetFields = array_merge(array_values(Sync::specs()[0]['fields'] ?? []), ['FULL NAME', 'POSITION', 'DEPARTMENT', 'EMPLOYMENT STATUS',
                'HIRING DATE', 'CUT OFF', 'BASIC SALARY', 'ALLOWANCES', 'CONTACT NO.', 'EMAIL ADDRESS', 'DATE ENCODED', 'ENCODED BY', 'STAGE']);
            $skip = array_merge($sheetFields, ['APPLICANT ID', 'OTHER IDS', 'CREATED AT', 'UPDATED AT', 'UPDATED BY', 'IMPORTED FROM', 'REQUIREMENTS STATUS', 'MISSING REQUIREMENTS']);
            $now = new DateTimeImmutable('now');
            $out = []; $del = []; $writes = [];
            foreach ($data['records'] as $i => $r) {
                $name = trim((string) ($r['FULL NAME'] ?? ''));
                if (!preg_match('/^[A-Z]{0,3}\d{2}-?\d{2,}$/i', $name) && !preg_match('/^\d+$/', $name)) continue;   // an employee number, not a name
                $real = $byName[W::looseKey($r['POSITION'] ?? '', '')] ?? [];
                $real = array_values(array_filter($real, fn($j) => $j !== $i));
                $row = ['bad' => $name . ' / ' . ($r['POSITION'] ?? ''), 'real' => $real ? $data['records'][$real[0]]['FULL NAME'] : ''];
                $out[] = $row;
                if (!$real) continue;   // no matching person: left alone, listed so it can be checked by hand
                $del[] = $data['rowNumbers'][$i];
                $k = $real[0];
                $rec = $writes[$k] ?? $data['records'][$k];
                foreach ($r as $f => $v) {
                    if (in_array($f, $skip, true) || trim((string) $v) === '') continue;
                    $cur = trim((string) ($rec[$f] ?? ''));
                    if ($cur === '' || (in_array($f, Config::REQUIREMENTS, true) && $cur === 'PENDING' && $v !== 'PENDING')) $rec[$f] = $v;
                }
                $o = W::otherIds($rec); $o[] = $r['APPLICANT ID']; $rec['OTHER IDS'] = implode(',', array_values(array_unique(array_filter($o))));
                $writes[$k] = $rec;
            }
            if (!$preview) {
                foreach ($writes as $k => $rec) {
                    $before = $data['records'][$k];
                    self::computeRequirements($rec, true);
                    $rec['UPDATED AT'] = W::iso($now); $rec['UPDATED BY'] = 'fix shifted import';
                    $this->writeRecord($data, $rec, $data['rowNumbers'][$k]);
                    $this->logChanges($rec['APPLICANT ID'], $rec['FULL NAME'], $before, $rec, 'fix shifted import', $now, 'UPDATE');
                }
                if ($del) { $this->sb->deleteRows(Config::MASTER, $del); $this->sb->flush(); }
            }
            return ['ok' => true, 'rows' => $out, 'removed' => count($del)];
        } finally {
            $this->unlock();
        }
    }

    public function maybeArrange(array $pull, int $quietMinutes = 10): array
    {
        if (!Config::AUTO_ARRANGE) return ['arranged' => false];
        if (empty($pull['hash'])) return ['arranged' => false];
        $f = sys_get_temp_dir() . '/obt_quiet_' . md5(Config::spreadsheetId());
        $prev = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
        if (!is_array($prev) || ($prev['hash'] ?? '') !== $pull['hash']) {
            @file_put_contents($f, json_encode(['hash' => $pull['hash'], 'since' => time()]));
            return ['arranged' => false, 'waiting' => 'RECRUITMENT just changed'];
        }
        if (empty($pull['needsArrange'])) return ['arranged' => false];
        if (time() - (int) $prev['since'] < $quietMinutes * 60) return ['arranged' => false, 'waiting' => 'until RECRUITMENT is quiet'];
        $res = $this->fixLayout();
        @unlink($f);
        return ['arranged' => true, 'result' => $res];
    }

    /** Puts RECRUITMENT (and DIRECT EMPLOYEES 2026 if it can) in order, with one merged CUT OFF cell per cut-off. */
    public function fixLayout(): array
    {
        $this->lock();
        try {
            $sync = new Sync($this->sb);
            $out = ['ok' => true];
            foreach (['RECRUITMENT'] as $tab) {
                try { $out[$tab] = $sync->arrange($tab); }
                catch (Throwable $e) { $out[$tab] = 'skipped: ' . (stripos($e->getMessage(), 'protected') !== false ? 'tab is protected' : $e->getMessage()); }
            }
            $out['tallRowsFixed'] = $sync->normalizeRowHeights();
            @touch(self::arrangeStamp());
            return $out;
        } finally { $this->unlock(); }
    }

    public function tidy(bool $preview, int $offset = 0, int $limit = 1000000): array
    {
        $this->lock();
        try {
            $data = $this->readAll();
            $sync = new Sync($this->sb, $preview);
            $per = [];
            foreach (Sync::specs() as $s) $per[$s['name']] = ['added' => 0, 'updated' => 0, 'removed' => 0, 'moved' => 0];
            $dup = 0;
            // Oldest hiring date first, so rows added at the bottom of a tab come out in cut-off order.
            $ordered = $data['records'];
            usort($ordered, fn($a, $b) => [($a['HIRING DATE'] ?? '') ?: '9999', (string) $a['FULL NAME'], (string) $a['APPLICANT ID']]
                <=> [($b['HIRING DATE'] ?? '') ?: '9999', (string) $b['FULL NAME'], (string) $b['APPLICANT ID']]);
            $slice = array_slice($ordered, $offset, $limit);
            foreach ($slice as $rec) {
                $res = $sync->project($rec, null);
                foreach (['added', 'updated', 'removed', 'moved'] as $k) foreach ($res[$k] as $t) $per[$t][$k]++;
                $dup += $res['duplicatesRemoved'];
            }
            $orphans = $preview ? $sync->orphans($data['records']) : [];
            $last = $offset + count($slice) >= count($data['records']);
            $emptyRows = [];
            $layout = 0;
            if (!$preview && $last) { try { $sync->normalizeRowHeights(); } catch (Throwable $e) {} }
            $skipped = ($this->sb instanceof GoogleSheets) ? array_values(array_unique($this->sb->skipped)) : [];
            return ['ok' => true, 'skipped' => $skipped, 'total' => count($data['records']), 'done' => $offset + count($slice),
                'perTab' => $per, 'duplicates' => $dup, 'layoutFixed' => $layout, 'emptyRows' => $emptyRows, 'orphans' => array_slice($orphans, 0, 20), 'orphanCount' => count($orphans)];
        } finally {
            $this->unlock();
        }
    }
}
