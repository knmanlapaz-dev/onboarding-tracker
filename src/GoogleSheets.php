<?php
/**
 * Google Sheets API v4 over plain HTTPS, signed in as a service account.
 * No libraries needed: PHP's curl and openssl are enough.
 */
final class GoogleSheets implements SheetBackend
{
    private string $id;
    private array $key;
    private ?string $token = null;
    private int $tokenExp = 0;
    private ?array $meta = null;
    private array $queue = [];
    /** Ranges not written because the sheet protects them. */
    public array $skipped = [];
    private string $api = 'https://sheets.googleapis.com/v4/spreadsheets/';
    private string $tokenUrl = 'https://oauth2.googleapis.com/token';

    public function __construct(string $spreadsheetId, array $serviceAccountKey)
    {
        if (empty($serviceAccountKey['client_email']) || empty($serviceAccountKey['private_key'])) {
            throw new RuntimeException('The Google service account key is missing client_email or private_key.');
        }
        $this->id = $spreadsheetId;
        $this->key = $serviceAccountKey;
        if (Config::env('OBT_TEST_API')) { $this->api = Config::env('OBT_TEST_API') . '/v4/spreadsheets/'; $this->tokenUrl = Config::env('OBT_TEST_API') . '/token'; }
    }

    /** Loads the key from GOOGLE_SERVICE_ACCOUNT_JSON (JSON or base64 JSON) or GOOGLE_APPLICATION_CREDENTIALS (file path). */
    public static function keyFromEnv(): ?array
    {
        $raw = Config::env('GOOGLE_SERVICE_ACCOUNT_JSON');
        if ($raw === '') {
            $path = Config::env('GOOGLE_APPLICATION_CREDENTIALS');
            foreach (array_filter([$path, '/etc/secrets/service-account.json', __DIR__ . '/../service-account.json']) as $p) {
                if (is_readable($p)) { $raw = (string) file_get_contents($p); break; }
            }
        }
        if ($raw === '') return null;
        $raw = trim($raw);
        if ($raw[0] !== '{') $raw = (string) base64_decode($raw, true);
        $key = json_decode($raw, true);
        if (!is_array($key)) throw new RuntimeException('GOOGLE_SERVICE_ACCOUNT_JSON is not valid JSON.');
        return $key;
    }

    public function serviceAccountEmail(): string { return (string) $this->key['client_email']; }

    private function token(): string
    {
        if ($this->token && time() < $this->tokenExp - 60) return $this->token;
        $cache = sys_get_temp_dir() . '/obt_token_' . md5($this->key['client_email']) . '.json';
        if (is_readable($cache)) {
            $c = json_decode((string) @file_get_contents($cache), true);
            if (is_array($c) && ($c['exp'] ?? 0) > time() + 120) {
                $this->token = $c['token']; $this->tokenExp = $c['exp'];
                return $this->token;
            }
        }
        $b64 = fn($s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $now = time();
        $head = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claim = $b64(json_encode([
            'iss' => $this->key['client_email'],
            'scope' => 'https://www.googleapis.com/auth/spreadsheets',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now, 'exp' => $now + 3600,
        ]));
        $sig = '';
        if (!openssl_sign("$head.$claim", $sig, $this->key['private_key'], 'sha256WithRSAEncryption')) {
            throw new RuntimeException('Could not sign with the service account key (is private_key complete?).');
        }
        $res = $this->http('POST', $this->tokenUrl, http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => "$head.$claim." . $b64($sig),
        ]), 'application/x-www-form-urlencoded', false);
        $this->token = $res['access_token'];
        $this->tokenExp = $now + (int) ($res['expires_in'] ?? 3600);
        @file_put_contents($cache, json_encode(['token' => $this->token, 'exp' => $this->tokenExp]), LOCK_EX);
        @chmod($cache, 0600);
        return $this->token;
    }

    private function http(string $method, string $url, $body = null, string $type = 'application/json', bool $auth = true): array
    {
        for ($attempt = 0; ; $attempt++) {
            $ch = curl_init($url);
            $headers = ['Content-Type: ' . $type];
            if ($auth) $headers[] = 'Authorization: Bearer ' . $this->token();
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_CONNECTTIMEOUT => 15,
            ]);
            if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body));
            $out = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($out === false) {
                if ($attempt < 2) { usleep(500000 * ($attempt + 1)); continue; }
                throw new RuntimeException('Could not reach Google: ' . $err);
            }
            $json = json_decode((string) $out, true);
            if ($code >= 200 && $code < 300) return is_array($json) ? $json : [];
            // 429 = Google's per-minute limit: wait it out (up to about a minute and a half).
            if ($code === 429 && $attempt < 6) { sleep([2, 5, 10, 20, 30, 30][$attempt]); continue; }
            if ($code >= 500 && $attempt < 3) { sleep(1 + $attempt * 2); continue; }
            $msg = $json['error']['message'] ?? ($json['error_description'] ?? substr((string) $out, 0, 300));
            if ($code === 403 || $code === 404) {
                $msg .= ' (Check that the spreadsheet is shared with ' . $this->key['client_email'] . ' as Editor, and that the Google Sheets API is enabled.)';
            }
            throw new RuntimeException('Google Sheets error ' . $code . ': ' . $msg);
        }
    }

    private function batchUpdate(array $requests, bool $tolerant = false): void
    {
        if (!$requests) return;
        if (!$tolerant) { $this->http('POST', $this->api . $this->id . ':batchUpdate', ['requests' => $requests]); return; }
        try {
            $this->http('POST', $this->api . $this->id . ':batchUpdate', ['requests' => $requests]);
        } catch (RuntimeException $e) {
            if (stripos($e->getMessage(), 'protected') === false) throw $e;
            // Formatting/merging a protected area: skip it (values are still written where allowed) and report it.
            $this->skipped[] = 'formatting in a protected range (' . (array_key_first($requests[0]) ?? 'change') . ')';
        }
    }

    public function meta(bool $refresh = false): array
    {
        if ($this->meta !== null && !$refresh) return $this->meta;
        $res = $this->http('GET', $this->api . $this->id . '?fields=' .
            rawurlencode('sheets(properties(sheetId,title,gridProperties(rowCount,columnCount)),merges)'));
        $out = [];
        foreach ($res['sheets'] ?? [] as $s) {
            $p = $s['properties'];
            $merges = [];
            foreach ($s['merges'] ?? [] as $m) {
                $merges[] = [($m['startRowIndex'] ?? 0) + 1, $m['endRowIndex'] ?? 0, ($m['startColumnIndex'] ?? 0) + 1, $m['endColumnIndex'] ?? 0];
            }
            $out[$p['title']] = ['sheetId' => $p['sheetId'], 'rows' => $p['gridProperties']['rowCount'] ?? 1000,
                'cols' => $p['gridProperties']['columnCount'] ?? 26, 'merges' => $merges];
        }
        return $this->meta = $out;
    }

    /** Protected ranges and sheets, for the setup page: [['tab','range','warningOnly','editors','description'], ...] */
    public function protections(): array
    {
        $res = $this->http('GET', $this->api . $this->id . '?fields=' .
            rawurlencode('sheets(properties(title),protectedRanges(description,warningOnly,range,namedRangeId,editors(users,domainUsersCanEdit)))'));
        $out = [];
        foreach ($res['sheets'] ?? [] as $s) {
            foreach ($s['protectedRanges'] ?? [] as $p) {
                $r = $p['range'] ?? [];
                $whole = !isset($r['startRowIndex']) && !isset($r['startColumnIndex']) && !isset($r['endRowIndex']) && !isset($r['endColumnIndex']);
                $a1 = $whole ? 'whole tab' : (isset($r['startColumnIndex']) ? W::colLetter($r['startColumnIndex'] + 1) : 'A') .
                    (isset($r['startRowIndex']) ? $r['startRowIndex'] + 1 : '') . ':' .
                    (isset($r['endColumnIndex']) ? W::colLetter($r['endColumnIndex']) : '') . ($r['endRowIndex'] ?? '');
                if (isset($p['namedRangeId'])) $a1 = 'named range';
                $out[] = ['tab' => $s['properties']['title'], 'range' => $a1, 'warningOnly' => !empty($p['warningOnly']),
                    'appCanEdit' => in_array($this->key['client_email'], $p['editors']['users'] ?? [], true),
                    'description' => $p['description'] ?? ''];
            }
        }
        return $out;
    }

    private function sheetId(string $title): int
    {
        $m = $this->meta();
        if (!isset($m[$title])) throw new RuntimeException('Tab not found: ' . $title);
        return $m[$title]['sheetId'];
    }

    public static function a1(string $title, int $row, int $col, ?int $row2 = null, ?int $col2 = null): string
    {
        $t = "'" . str_replace("'", "''", $title) . "'!";
        $r = W::colLetter($col) . $row;
        if ($col2 !== null) $r .= ':' . W::colLetter($col2) . ($row2 ?? '');
        return $t . $r;
    }

    public function read(array $reqs, string $mode = 'FORMATTED_VALUE'): array
    {
        if (!$reqs) return [];
        $this->flush();
        $q = ['valueRenderOption=' . $mode, 'dateTimeRenderOption=SERIAL_NUMBER', 'majorDimension=ROWS'];
        $meta = $this->meta();
        foreach ($reqs as [$title, $first, $last, $width]) {
            $last = $last ?? max($first, $meta[$title]['rows'] ?? $first);
            $q[] = 'ranges=' . rawurlencode(self::a1($title, $first, 1, $last, $width));
        }
        $res = $this->http('GET', $this->api . $this->id . '/values:batchGet?' . implode('&', $q));
        $out = [];
        foreach ($reqs as $i => $r) {
            $rows = $res['valueRanges'][$i]['values'] ?? [];
            $out[] = array_map(function ($row) use ($r) {
                $row = array_slice(array_pad($row, $r[3], ''), 0, $r[3]);
                return array_map(fn($v) => is_bool($v) ? ($v ? 'TRUE' : 'FALSE') : $v, $row);
            }, $rows);
        }
        return $out;
    }

    public function write(string $title, int $row, int $col, array $values, bool $raw = false): void
    {
        $this->queue[$raw ? 'RAW' : 'USER_ENTERED'][] = ['range' => self::a1($title, $row, $col, $row, $col + count($values) - 1),
            'values' => [array_map(fn($v) => $v === null ? '' : $v, array_values($values))]];
    }

    public function flush(): void
    {
        if (!$this->queue) return;
        $all = $this->queue;
        $this->queue = [];
        foreach ($all as $option => $data) {
            foreach (array_chunk($data, 400) as $chunk) {
                try {
                    $this->http('POST', $this->api . $this->id . '/values:batchUpdate',
                        ['valueInputOption' => $option, 'data' => $chunk]);
                } catch (RuntimeException $e) {
                    if (stripos($e->getMessage(), 'protected') === false) throw $e;
                    // Some cells are protected: write the rest one range at a time and note what was skipped.
                    foreach ($chunk as $item) {
                        try {
                            $this->http('POST', $this->api . $this->id . '/values:batchUpdate',
                                ['valueInputOption' => $option, 'data' => [$item]]);
                        } catch (RuntimeException $e2) {
                            if (stripos($e2->getMessage(), 'protected') === false) throw $e2;
                            $this->skipped[] = $item['range'];
                        }
                    }
                }
            }
        }
    }

    public function deleteRow(string $title, int $row): void
    {
        $this->flush();
        $this->batchUpdate([['deleteDimension' => ['range' => ['sheetId' => $this->sheetId($title),
            'dimension' => 'ROWS', 'startIndex' => $row - 1, 'endIndex' => $row]]]]);
        $this->meta = null;
    }

    public function deleteRows(string $title, array $rows): void
    {
        if (!$rows) return;
        $this->flush();
        $sid = $this->sheetId($title);
        rsort($rows);
        $req = []; $runs = [];
        foreach ($rows as $r) {                        // bottom-up, joining neighbours into one range
            $k = count($runs) - 1;
            if ($k >= 0 && $runs[$k][0] === $r + 1) $runs[$k][0] = $r; else $runs[] = [$r, $r];
        }
        foreach ($runs as [$t, $b]) $req[] = ['deleteDimension' => ['range' => ['sheetId' => $sid, 'dimension' => 'ROWS', 'startIndex' => $t - 1, 'endIndex' => $b]]];
        foreach (array_chunk($req, 300) as $chunk) $this->batchUpdate($chunk);
        $this->meta = null;
    }

    public function ensureRows(string $title, int $rows): void
    {
        $m = $this->meta();
        $have = $m[$title]['rows'] ?? 0;
        if ($rows <= $have) return;
        $this->flush();
        $this->batchUpdate([['appendDimension' => ['sheetId' => $this->sheetId($title), 'dimension' => 'ROWS', 'length' => $rows - $have]]]);
        $this->meta[$title]['rows'] = $rows;
    }

    public function ensureCols(string $title, int $cols): void
    {
        $m = $this->meta();
        $have = $m[$title]['cols'] ?? 0;
        if ($cols <= $have) return;
        $this->flush();
        $this->batchUpdate([['appendDimension' => ['sheetId' => $this->sheetId($title), 'dimension' => 'COLUMNS', 'length' => $cols - $have]]]);
        $this->meta[$title]['cols'] = $cols;
    }

    public function copyRowFormat(string $title, int $from, int $to, int $width): void
    {
        $this->flush();
        $sid = $this->sheetId($title);
        $src = ['sheetId' => $sid, 'startRowIndex' => $from - 1, 'endRowIndex' => $from, 'startColumnIndex' => 0, 'endColumnIndex' => $width];
        $dst = ['sheetId' => $sid, 'startRowIndex' => $to - 1, 'endRowIndex' => $to, 'startColumnIndex' => 0, 'endColumnIndex' => $width];
        $this->batchUpdate([
            ['copyPaste' => ['source' => $src, 'destination' => $dst, 'pasteType' => 'PASTE_FORMAT']],
            ['copyPaste' => ['source' => $src, 'destination' => $dst, 'pasteType' => 'PASTE_DATA_VALIDATION']],
            // Normal height, and no wrapping in the (narrow, often hidden) Applicant ID column, so the row is not tall.
            ['updateDimensionProperties' => ['range' => ['sheetId' => $sid, 'dimension' => 'ROWS', 'startIndex' => $to - 1, 'endIndex' => $to],
                'properties' => ['pixelSize' => 21], 'fields' => 'pixelSize']],
        ], true);
    }

    public function sortRows(string $title, int $first, int $last, int $c1, int $c2, int $cutCol, array $byCols, array $dateCols): void
    {
        $this->flush();
        $sid = $this->sheetId($title);
        $req = [['unmergeCells' => ['range' => ['sheetId' => $sid, 'startRowIndex' => $first - 1, 'endRowIndex' => $last,
            'startColumnIndex' => $cutCol - 1, 'endColumnIndex' => $cutCol]]]];
        foreach ($dateCols as $c) $req[] = ['repeatCell' => ['range' => ['sheetId' => $sid, 'startRowIndex' => $first - 1, 'endRowIndex' => $last,
            'startColumnIndex' => $c - 1, 'endColumnIndex' => $c],
            'cell' => ['userEnteredFormat' => ['numberFormat' => ['type' => 'DATE', 'pattern' => 'd-mmm-yyyy']]], 'fields' => 'userEnteredFormat.numberFormat']];
        $req[] = ['sortRange' => ['range' => ['sheetId' => $sid, 'startRowIndex' => $first - 1, 'endRowIndex' => $last,
            'startColumnIndex' => $c1 - 1, 'endColumnIndex' => $c2],
            'sortSpecs' => array_map(fn($c) => ['dimensionIndex' => $c - 1, 'sortOrder' => 'ASCENDING'], $byCols)]];
        $this->batchUpdate($req);
        $this->meta = null;
    }

    public function cutOffColumnRebuild(string $title, int $col, int $first, int $last, array $groups, ?int $sourceRow): void
    {
        $this->flush();
        $sid = $this->sheetId($title);
        $rng = fn($t, $b) => ['sheetId' => $sid, 'startRowIndex' => $t - 1, 'endRowIndex' => $b, 'startColumnIndex' => $col - 1, 'endColumnIndex' => $col];
        $dataLast = $groups ? max(array_column($groups, 1)) : $first - 1;
        $req = [['unmergeCells' => ['range' => $rng($first, $last)]]];
        // Empty rows below the last person: plain cells, no label style.
        if ($last > $dataLast) $req[] = ['repeatCell' => ['range' => $rng($dataLast + 1, $last), 'cell' => ['userEnteredFormat' => new stdClass()], 'fields' => 'userEnteredFormat']];
        if ($sourceRow && $dataLast >= $first) $req[] = ['copyPaste' => ['source' => $rng($sourceRow, $sourceRow), 'destination' => $rng($first, $dataLast), 'pasteType' => 'PASTE_FORMAT']];
        foreach ($groups as [$t, $b]) {
            if ($b > $t) $req[] = ['mergeCells' => ['range' => $rng($t, $b), 'mergeType' => 'MERGE_ALL']];
            // Same style everywhere; the label stays inside its own cell, centred. Short groups get a smaller font.
            $fmt = ['wrapStrategy' => 'CLIP', 'verticalAlignment' => 'MIDDLE', 'horizontalAlignment' => 'CENTER'];
            $fields = 'userEnteredFormat(wrapStrategy,verticalAlignment,horizontalAlignment)';
            $n = $b - $t + 1;
            if ($n < 8) { $fmt['textFormat'] = ['fontSize' => $n <= 2 ? 6 : ($n <= 4 ? 7 : 9)]; $fields = 'userEnteredFormat(wrapStrategy,verticalAlignment,horizontalAlignment,textFormat.fontSize)'; }
            $req[] = ['repeatCell' => ['range' => $rng($t, $b), 'cell' => ['userEnteredFormat' => $fmt], 'fields' => $fields]];
        }
        $req[] = ['updateDimensionProperties' => ['range' => ['sheetId' => $sid, 'dimension' => 'ROWS', 'startIndex' => $first - 1, 'endIndex' => $last],
            'properties' => ['pixelSize' => 21], 'fields' => 'pixelSize']];
        $this->batchUpdate($req);
        $this->meta = null;
    }

    public function normalizeRowHeights(string $title, int $first, int $last, int $max = 30): int
    {
        if ($last < $first) return 0;
        $this->flush();
        $res = $this->http('GET', $this->api . $this->id . '?ranges=' . rawurlencode(self::a1($title, $first, 1, $last, 1)) .
            '&fields=' . rawurlencode('sheets(data(startRow,rowMetadata(pixelSize,hiddenByUser)))'));
        $data = $res['sheets'][0]['data'][0] ?? [];
        $start = ($data['startRow'] ?? ($first - 1)) + 1;
        $tall = [];
        foreach ($data['rowMetadata'] ?? [] as $i => $m) {
            if (!empty($m['hiddenByUser'])) continue;
            if (($m['pixelSize'] ?? 21) > $max) $tall[] = $start + $i;
        }
        if (!$tall) return 0;
        $sid = $this->sheetId($title);
        $req = []; $runs = [];
        foreach ($tall as $r) { $k = count($runs) - 1; if ($k >= 0 && $runs[$k][1] === $r - 1) $runs[$k][1] = $r; else $runs[] = [$r, $r]; }
        foreach ($runs as [$t, $b]) $req[] = ['updateDimensionProperties' => ['range' => ['sheetId' => $sid, 'dimension' => 'ROWS', 'startIndex' => $t - 1, 'endIndex' => $b],
            'properties' => ['pixelSize' => 21], 'fields' => 'pixelSize']];
        foreach (array_chunk($req, 300) as $chunk) $this->batchUpdate($chunk, true);
        return count($tall);
    }

    public function cutOffLayout(string $title, int $col, array $unmerge, array $merge, array $heightRows, array $flat): void
    {
        $this->flush();
        $sid = $this->sheetId($title);
        $rng = fn($t, $b) => ['sheetId' => $sid, 'startRowIndex' => $t - 1, 'endRowIndex' => $b, 'startColumnIndex' => $col - 1, 'endColumnIndex' => $col];
        $req = [];
        foreach ($unmerge as [$t, $b]) $req[] = ['unmergeCells' => ['range' => $rng($t, $b)]];
        foreach ($merge as [$t, $b]) if ($b > $t) $req[] = ['mergeCells' => ['range' => $rng($t, $b), 'mergeType' => 'MERGE_ALL']];
        foreach ($flat as [$t, $b]) $req[] = ['repeatCell' => ['range' => $rng($t, $b),
            'cell' => ['userEnteredFormat' => ['textRotation' => ['angle' => 0], 'wrapStrategy' => 'WRAP', 'verticalAlignment' => 'MIDDLE', 'horizontalAlignment' => 'CENTER']],
            'fields' => 'userEnteredFormat(textRotation,wrapStrategy,verticalAlignment,horizontalAlignment)']];
        foreach ($heightRows as [$t, $b]) $req[] = ['updateDimensionProperties' => [
            'range' => ['sheetId' => $sid, 'dimension' => 'ROWS', 'startIndex' => $t - 1, 'endIndex' => $b],
            'properties' => ['pixelSize' => 21], 'fields' => 'pixelSize']];
        foreach (array_chunk($req, 200) as $chunk) $this->batchUpdate($chunk, true);
        $this->meta = null;
    }

    public function copyFormula(string $title, int $fromRow, int $col, int $toRow): void
    {
        $this->flush();
        $sid = $this->sheetId($title);
        $this->batchUpdate([['copyPaste' => [
            'source' => ['sheetId' => $sid, 'startRowIndex' => $fromRow - 1, 'endRowIndex' => $fromRow, 'startColumnIndex' => $col - 1, 'endColumnIndex' => $col],
            'destination' => ['sheetId' => $sid, 'startRowIndex' => $toRow - 1, 'endRowIndex' => $toRow, 'startColumnIndex' => $col - 1, 'endColumnIndex' => $col],
            'pasteType' => 'PASTE_FORMULA']]], true);
    }

    public function addSheet(string $title, array $headers, array $textCols = [], array $dateCols = []): void
    {
        $this->flush();
        $cols = max(count($headers), 26);
        $res = $this->http('POST', $this->api . $this->id . ':batchUpdate', ['requests' => [['addSheet' => ['properties' => [
            'title' => $title, 'gridProperties' => ['rowCount' => 1000, 'columnCount' => $cols, 'frozenRowCount' => 1]]]]]]);
        $sid = $res['replies'][0]['addSheet']['properties']['sheetId'];
        $this->meta = null;
        $req = [['repeatCell' => [
            'range' => ['sheetId' => $sid, 'startRowIndex' => 0, 'endRowIndex' => 1, 'startColumnIndex' => 0, 'endColumnIndex' => count($headers)],
            'cell' => ['userEnteredFormat' => ['backgroundColor' => ['red' => 0.12, 'green' => 0.23, 'blue' => 0.37],
                'textFormat' => ['bold' => true, 'foregroundColor' => ['red' => 1, 'green' => 1, 'blue' => 1]], 'wrapStrategy' => 'WRAP']],
            'fields' => 'userEnteredFormat(backgroundColor,textFormat,wrapStrategy)']]];
        foreach ([[$textCols, ['type' => 'TEXT']], [$dateCols, ['type' => 'DATE', 'pattern' => 'd-mmm-yyyy']]] as [$list, $fmt]) {
            foreach ($list as $c) {
                $req[] = ['repeatCell' => [
                    'range' => ['sheetId' => $sid, 'startRowIndex' => 1, 'startColumnIndex' => $c - 1, 'endColumnIndex' => $c],
                    'cell' => ['userEnteredFormat' => ['numberFormat' => $fmt]], 'fields' => 'userEnteredFormat.numberFormat']];
            }
        }
        $this->batchUpdate($req);
        $this->write($title, 1, 1, $headers);
        $this->flush();
    }

    public function append(string $title, array $rows): void
    {
        if (!$rows) return;
        $this->flush();
        $width = max(array_map('count', $rows));
        $this->http('POST', $this->api . $this->id . '/values/' . rawurlencode(self::a1($title, 1, 1, null, $width)) .
            ':append?valueInputOption=USER_ENTERED&insertDataOption=OVERWRITE', ['values' => $rows]);
        $this->meta = null;
    }

    public function url(?string $tab = null): string
    {
        $u = 'https://docs.google.com/spreadsheets/d/' . $this->id . '/edit';
        if ($tab !== null) {
            try { $m = $this->meta(); if (isset($m[$tab])) $u .= '#gid=' . $m[$tab]['sheetId']; } catch (Throwable $e) {}
        }
        return $u;
    }
}
