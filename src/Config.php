<?php
/**
 * Settings you can edit. Everything else reads from here.
 * Secrets (service account key, setup key) come from environment variables, never from this file.
 */
final class Config
{
    public const APP_TITLE = 'Onboarding Tracker';
    public const MASTER = 'APPLICANTS';
    public const HISTORY = 'HISTORY';

    public const STAGES = [
        'FOR REQUIREMENTS', 'FOR ORIENTATION', 'FOR CONTRACT SIGNING', 'FOR DEPLOYMENT',
        'DEPLOYED', 'WITHDRAWN', 'CANCELLED', 'RESIGNED',
    ];
    public const EXIT_STAGES = ['WITHDRAWN', 'CANCELLED', 'RESIGNED'];

    public const LISTS = [
        'EMPLOYMENT STATUS' => ['PROBATIONARY', 'PROJECT BASED', 'REGULAR', 'CONSULTANT', 'RETAINER'],
        'ENCODED BY' => ['Dang', 'Ren', 'Ishi', 'Cristian', 'Ali', 'CJ'],
        'ASSIGNED TO' => ['DANG LOSO', 'REN MABRAS', 'ISHI MANAY', 'CRISTIAN', 'ALI', 'CJ'],
        'SUPERVISOR APPROVAL' => ['FOR CHECKING', 'APPROVED', 'DISAPPROVED'],
        'MS. JAM APPROVAL' => ['FOR CHECKING', 'APPROVED', 'DISAPPROVED'],
        'CONTRACT STATUS' => ['FOR SIGNING', 'SIGNED', 'HOLD'],
        'VERIFIED BY' => ['Cristian', 'Ishi', 'Dang', 'Ren', 'Ali', 'CJ'],
    ];

    /** Requirement checklist (ONBOARDING tab columns S..AK). */
    public const REQUIREMENTS = [
        'UPDATED CV', 'MEDICAL TESTS', 'DRUG TEST', 'NBI CLEARANCE', 'TIN FORM / ID',
        'PHILHEALTH', 'SSS', 'PAG-IBIG', 'VALID GOVERNMENT ID', 'GCASH', 'VIBER',
        'WHATSAPP', 'PRC / LICENSE DOCUMENTS', 'TRAINING CERTIFICATES', 'VACCINES',
        'HEALTH INFORMATION SHEET', 'JOB OFFER', 'EMPLOYEE DATA SHEET', 'ON-CALL INFORMATION SHEET',
    ];
    public const REQUIREMENT_VALUES = ['PENDING', 'COMPLETE', 'N/A'];

    /** Which sheet tabs a person appears in, by stage. */
    /**
     * Copy only (person's rule, 2026-12-03): when someone's stage changes they are COPIED to the new tab and
     * their existing rows stay where they are (and keep being updated). Nothing is ever removed from a tab.
     */
    public const COPY_ONLY = true;

    /**
     * Tabs the app reads and writes (person's rule, 2026-12-04): only RECRUITMENT. ONBOARDING columns (ASSIGNED TO,
     * requirements, follow-ups...) live in the app / APPLICANTS tab instead. The other tabs are left exactly as they are.
     * To turn a tab back on, add its name here.
     */
    public const SYNC_TABS = ['RECRUITMENT'];

    /**
     * Columns the app may write in a tab (person's rule, 2026-12-04). Encoders own every other column of RECRUITMENT:
     * the app reads them but never writes them, never adds rows and never moves rows by itself.
     * The Applicant ID column (U) is still filled in so a row stays linked to its person.
     */
    public const TAB_WRITE_ONLY = [
        'RECRUITMENT' => ['STAGE', 'REQUIREMENTS STATUS', 'VERIFIED BY', 'DATE VERIFIED'],
    ];

    /** Re-sort RECRUITMENT and rebuild the CUT OFF column by itself after 10 quiet minutes. Off: only the setup button does it. */
    public const AUTO_ARRANGE = false;

    public const TAB_RULES = [
        // Everyone stays in RECRUITMENT whatever their stage (person's rule, 2026-12-03); other tabs get a copy.
        'RECRUITMENT' => self::STAGES,
        'ONBOARDING' => ['FOR REQUIREMENTS', 'FOR ORIENTATION', 'FOR CONTRACT SIGNING', 'FOR DEPLOYMENT'],
        'COMPLETE REQUIREMENTS' => ['DEPLOYED'],
        'DIRECT EMPLOYEES 2026' => ['DEPLOYED'],
        'WITHDRAW' => ['WITHDRAWN', 'CANCELLED', 'RESIGNED'],
    ];

    public const BASE_COLUMNS = [
        'APPLICANT ID', 'STAGE', 'FULL NAME', 'POSITION', 'DEPARTMENT', 'EMPLOYMENT STATUS',
        'HIRING DATE', 'CUT OFF', 'BASIC SALARY', 'ALLOWANCES', 'CONTACT NO.', 'EMAIL ADDRESS',
        'DATE ENCODED', 'ENCODED BY', 'ASSIGNED TO', 'SUPERVISOR APPROVAL', 'MS. JAM APPROVAL',
        'CONTRACT STATUS', 'REQUIREMENTS STATUS', 'MISSING REQUIREMENTS', 'VERIFIED BY',
        'DATE VERIFIED', 'LAST SUBMISSION RECEIVED', 'LAST FOLLOW-UP SENT', 'FOLLOW-UP COUNT',
        'EXIT REASON', 'NOTES',
    ];
    /** Columns of the batch upload template, in order (template title => APPLICANTS field). */
    public const BATCH_FIELDS = ['HIRING DATE', 'EMPLOYMENT STATUS', 'FULL NAME', 'POSITION', 'CONTACT NO.', 'EMAIL ADDRESS',
        'STAGE', 'DEPARTMENT', 'BASIC SALARY', 'ALLOWANCES', 'DATE ENCODED', 'ENCODED BY'];

    public const SYSTEM_COLUMNS = ['CREATED AT', 'UPDATED AT', 'UPDATED BY', 'IMPORTED FROM', 'OTHER IDS'];
    public const DATE_FIELDS = ['HIRING DATE', 'DATE ENCODED', 'DATE VERIFIED', 'LAST SUBMISSION RECEIVED', 'LAST FOLLOW-UP SENT'];
    public const HISTORY_HEADERS = ['WHEN', 'WHO', 'APPLICANT ID', 'NAME', 'ACTION', 'FIELD', 'CHANGE'];

    public static function columns(): array
    {
        return array_merge(self::BASE_COLUMNS, self::REQUIREMENTS, self::SYSTEM_COLUMNS);
    }

    /** Fields the web page may change. */
    public static function editable(): array
    {
        $base = array_values(array_filter(self::BASE_COLUMNS,
            fn($c) => !in_array($c, ['APPLICANT ID', 'REQUIREMENTS STATUS', 'MISSING REQUIREMENTS'], true)));
        return array_merge($base, self::REQUIREMENTS);
    }

    public static function env(string $k, string $default = ''): string
    {
        $v = getenv($k);
        return ($v === false || $v === '') ? $default : $v;
    }

    public static function spreadsheetId(): string
    {
        return self::env('SPREADSHEET_ID', '1lAEtgQ_fnxQ3zB2JgsBzaumk7B6sN73NbDgPJcmk6xI');
    }

    /** Time zone of the spreadsheet (dates and HISTORY times are written in it). */
    public static function timezone(): string
    {
        return self::env('SHEET_TIMEZONE', 'Asia/Manila');
    }
}
