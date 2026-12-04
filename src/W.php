<?php
/** Small helpers shared by everything. */
final class W
{
    public static function colLetter(int $n): string
    {
        $s = '';
        while ($n > 0) { $m = ($n - 1) % 26; $s = chr(65 + $m) . $s; $n = intdiv($n - 1, 26); }
        return $s;
    }

    public static function tz(): DateTimeZone { return new DateTimeZone(Config::timezone()); }

    /** Google Sheets date serial (days since 1899-12-30, sheet-local time) -> DateTimeImmutable in the sheet's zone. */
    public static function serialToDate(float $serial): DateTimeImmutable
    {
        $secs = (int) round($serial * 86400);
        $utc = (new DateTimeImmutable('1899-12-30 00:00:00', new DateTimeZone('UTC')))->modify(($secs >= 0 ? '+' : '') . $secs . ' seconds');
        return new DateTimeImmutable($utc->format('Y-m-d H:i:s'), self::tz());
    }

    public static function dateToSerial(string $s): float
    {
        $d = new DateTimeImmutable($s, new DateTimeZone('UTC'));
        $base = new DateTimeImmutable('1899-12-30 00:00:00', new DateTimeZone('UTC'));
        $v = ($d->getTimestamp() - $base->getTimestamp()) / 86400;
        return floor($v) == $v ? (int) $v : $v;
    }

    public static function text($v): string
    {
        if ($v === null) return '';
        if (is_float($v) && floor($v) == $v && abs($v) < 1e15) return (string) (int) $v;
        return trim((string) $v);
    }

    /** Any cell value -> 'YYYY-MM-DD' when it is a date, else the text as-is. */
    public static function dateIn($v): string
    {
        if (is_int($v) || is_float($v)) {
            if ($v > 1000 && $v < 2958465) return self::serialToDate((float) $v)->format('Y-m-d');
            return self::text($v);
        }
        $s = trim((string) $v);
        if ($s === '') return '';
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return $s;
        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]/', $s)) return substr($s, 0, 10);
        if (preg_match('/[a-z]{3,}|\d+[\/\-]\d+[\/\-]\d{2,4}/i', $s)) {
            $t = strtotime($s);
            if ($t !== false && preg_match('/\d/', $s)) return date('Y-m-d', $t);
        }
        return $s;
    }

    public static function today(): string { return (new DateTimeImmutable('now', self::tz()))->format('Y-m-d'); }

    public static function iso(?DateTimeImmutable $d = null): string
    {
        $d = ($d ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone('UTC'));
        return $d->format('Y-m-d\TH:i:s.v\Z');
    }

    /** Local time for the HISTORY tab (typed as a date-time in the sheet). */
    public static function localStamp(?DateTimeImmutable $d = null): string
    {
        return ($d ?? new DateTimeImmutable('now'))->setTimezone(self::tz())->format('Y-m-d H:i:s');
    }

    public static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /**
     * Payroll cut-off period for a hiring date: the 8th to the 22nd, or the 23rd to the 7th of the next month.
     * 2026-11-13 -> "November 8-22", 2026-11-25 -> "November 23-December 7", 2026-12-03 -> "November 23-December 7".
     */
    public static function cutOffFor(string $ymd): string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m)) return '';
        $y = (int) $m[1]; $mo = (int) $m[2]; $d = (int) $m[3];
        if (!checkdate($mo, $d, $y)) return '';
        $name = fn($month) => date('F', mktime(0, 0, 0, $month, 1, 2000));
        if ($d >= 8 && $d <= 22) return $name($mo) . ' 8-22';
        $start = $d >= 23 ? $mo : ($mo === 1 ? 12 : $mo - 1);
        $end = $start === 12 ? 1 : $start + 1;
        return $name($start) . ' 23-' . $name($end) . ' 7';
    }

    /**
     * Reads a cut-off label however it was typed ("OCT 8- 22", "November 9-22", "October 23-November 7")
     * and returns the standard label for that period, or '' if it can't be read.
     */
    public static function cutOffLabel($label): string
    {
        $s = strtolower(trim((string) $label));
        if ($s === '') return '';
        $months = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
        if (!preg_match('/([a-z]{3})[a-z]*\.?\s*(\d{1,2})/', $s, $m) || !isset($months[$m[1]])) return '';
        $mo = $months[$m[1]]; $d = (int) $m[2];
        if ($d < 1 || $d > 31) return '';
        return self::cutOffFor(sprintf('2026-%02d-%02d', $mo, min($d, 28)));
    }

    public static function blank($v): bool { return $v === '' || $v === null; }

    public static function norm($v): string
    {
        return strtolower(preg_replace('/\s+/', ' ', trim((string) ($v ?? ''))));
    }

    public static function nameKey($name, $date): string
    {
        return preg_replace('/[^a-z]/', '', strtolower((string) $name)) . '|' . (string) $date;
    }

    // Same person whatever the name order: "Bojos, Ma. Doella" and "Ma. Doella Bojos" give the same key.
    public static function looseKey($name, $date): string
    {
        $t = preg_split('/[^a-z]+/', strtolower((string) $name), -1, PREG_SPLIT_NO_EMPTY);
        sort($t);
        return implode('', $t) . '|' . (string) $date;
    }

    public static function normalizeStage($value): string
    {
        $s = strtoupper(trim((string) $value));
        if ($s === '') return '';
        if (in_array($s, Config::STAGES, true)) return $s;
        if (preg_match('/^WITHDRAW/', $s)) return 'WITHDRAWN';
        if (preg_match('/^RESIGN/', $s)) return 'RESIGNED';
        if (preg_match('/^CANCEL/', $s)) return 'CANCELLED';
        if (str_contains($s, 'DEPLOYED')) return 'DEPLOYED';
        if (str_contains($s, 'DEPLOYMENT')) return 'FOR DEPLOYMENT';
        if (str_contains($s, 'CONTRACT')) return 'FOR CONTRACT SIGNING';
        if (str_contains($s, 'ORIENTATION')) return 'FOR ORIENTATION';
        if (str_contains($s, 'REQUIREMENT')) return 'FOR REQUIREMENTS';
        return $s;
    }

    /** Keeps text as typed: no formulas, and phone numbers keep their leading 0. */
    public static function cellText($v): string
    {
        $s = (string) ($v ?? '');
        return preg_match('/^[=+\-@]/', $s) || preg_match('/^0\d/', $s) ? "'" . $s : $s;
    }

    public static function otherIds(array $rec): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) ($rec['OTHER IDS'] ?? ''))), 'strlen'));
    }

    /** False when a cell value clearly belongs to another column (e.g. a phone number under EMAIL ADDRESS). */
    public static function fitsField(string $field, $value): bool
    {
        $v = trim((string) $value);
        if ($v === '') return true;
        $isPhone = (bool) preg_match('/^[\d\s+().\/-]{7,}$/', $v);
        $isStage = in_array(self::normalizeStage($v), Config::STAGES, true) && !str_contains($v, '@') && !$isPhone;
        switch ($field) {
            case 'EMAIL ADDRESS': return str_contains($v, '@') || (!$isPhone && !$isStage);
            case 'CONTACT NO.': return !str_contains($v, '@') && !preg_match('/[A-Za-z]{4,}/', $v);
            case 'STAGE': return $isStage;
            case 'DEPARTMENT': return !str_contains($v, '@') && !$isPhone && !preg_match('/^(FOR |DEPLOYED$|WITHDRAWN$)/i', $v);
        }
        return true;
    }
}
