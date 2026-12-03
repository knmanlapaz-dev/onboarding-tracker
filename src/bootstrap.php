<?php
declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', '0');
foreach (['Config', 'W', 'SheetBackend', 'GoogleSheets', 'FakeSheets', 'Sync', 'Store'] as $c) require_once __DIR__ . "/$c.php";

/**
 * Returns the sheet connection. With a Google service account key set, the real sheet.
 * Without one, a local demo copy (data/demo.json) so the app can be tried before setup.
 */
function app_backend(): SheetBackend
{
    static $sb = null;
    if ($sb) return $sb;
    $key = GoogleSheets::keyFromEnv();
    if ($key) return $sb = new GoogleSheets(Config::spreadsheetId(), $key);
    $file = Config::env('DEMO_DATA_FILE', sys_get_temp_dir() . '/obt-demo.json');
    if (!is_file($file)) {
        require_once __DIR__ . '/Demo.php';
        Demo::seed($file);
    }
    return $sb = new FakeSheets($file);
}

function app_demo(): bool { return app_backend() instanceof FakeSheets; }

function json_out(array $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function json_in(): array
{
    $raw = file_get_contents('php://input') ?: '';
    if (strlen($raw) > 1000000) json_out(['ok' => false, 'error' => 'Request too large'], 413);
    $d = json_decode($raw, true);
    return is_array($d) ? $d : [];
}

/** Blocks cross-site form posts: JSON requests must come from this site. */
function same_origin_or_die(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin === '') return;
    $host = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? ($_SERVER['HTTP_HOST'] ?? '');
    if (parse_url($origin, PHP_URL_HOST) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : '') !== $host
        && parse_url($origin, PHP_URL_HOST) !== explode(':', $host)[0]) {
        json_out(['ok' => false, 'error' => 'Cross-site request blocked'], 403);
    }
}
