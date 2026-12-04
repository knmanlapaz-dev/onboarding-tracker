<?php
/** JSON API used by the web page. No sign-in (by request): anyone with the link can view and edit. */
require __DIR__ . '/../src/bootstrap.php';

$fn = $_GET['fn'] ?? '';

/** Picks up rows typed into the RECRUITMENT tab; never stops the page from loading. */
function pull_safely(Store $store): ?array
{
    try {
        $p = $store->pullRecruitment(isset($_GET['now']) ? 0 : 20);
        if (empty($p['skipped'])) {
            try { $p['arrange'] = $store->maybeArrange($p); } catch (Throwable $e) { $p['arrange'] = ['error' => $e->getMessage()]; }
        }
        unset($p['hash']);
        return $p;
    } catch (Throwable $e) {
        error_log('[onboarding pull] ' . $e->getMessage());
        return ['error' => $e->getMessage()];
    }
}
/** Fields the encoders own in RECRUITMENT: shown read-only in the app for people who have a row there. */
function sheet_owned(): array
{
    foreach (Sync::specs() as $sp) {
        if ($sp['name'] !== 'RECRUITMENT') continue;
        $only = Sync::writeOnly('RECRUITMENT');
        if ($only === null) return [];
        return array_values(array_diff(array_values($sp['fields']), $only, ['CUT OFF']));
    }
    return [];
}
try {
    $store = new Store(app_backend());
    if ($_SERVER['REQUEST_METHOD'] === 'POST') same_origin_or_die();
    switch ($fn) {
        case 'bootstrap':
            $has = $store->hasMaster();
            $pull = $has ? pull_safely($store) : null;
            json_out([
                'ok' => true,
                'demo' => app_demo(),
                'setupNeeded' => !$has,
                'sheetUrl' => $store->sb->url($has ? Config::MASTER : null),
                'activity' => $has ? $store->recentActivity(25) : [],
                'config' => [
                    'title' => Config::APP_TITLE, 'stages' => Config::STAGES, 'exitStages' => Config::EXIT_STAGES,
                    'lists' => Config::LISTS, 'requirements' => Config::REQUIREMENTS,
                    'requirementValues' => Config::REQUIREMENT_VALUES, 'dateFields' => Config::DATE_FIELDS,
                    'sheetOwned' => sheet_owned(),
                ],
                'sheet' => $store->sheetState(),
                'records' => $has ? $store->readAll()['records'] : [],
            ]);
        case 'list':
            $pull = pull_safely($store);
            json_out(['ok' => true, 'pull' => $pull, 'records' => $store->readAll()['records'], 'activity' => $store->recentActivity(25), 'sheet' => $store->sheetState()]);
        case 'extractColumns':
            // Column titles exactly as in the DIRECT EMPLOYEES 2026 tab, with the APPLICANTS field each one shows.
            $spec = null;
            foreach (Sync::specs() as $sp) if ($sp['name'] === 'DIRECT EMPLOYEES 2026') $spec = $sp;
            $spec = $spec ?? ['name' => 'DIRECT EMPLOYEES 2026', 'headerRow' => 4, 'fields' => Sync::specs()[0]['fields']];
            $width = 20;
            $titles = [];
            if (isset($store->sb->meta()[$spec['name']])) {
                $titles = $store->sb->read([[$spec['name'], $spec['headerRow'], $spec['headerRow'], $width]], 'FORMATTED_VALUE')[0][0] ?? [];
            }
            $cols = [];
            for ($c = 1; $c <= $width; $c++) {
                $f = $spec['fields'][$c] ?? '';
                $t = trim(preg_replace('/\s+/', ' ', (string) ($titles[$c - 1] ?? '')));
                $cols[] = ['title' => $t !== '' ? $t : ($f !== '' ? $f : W::colLetter($c)), 'field' => $f];
            }
            json_out(['ok' => true, 'columns' => $cols]);
        case 'history':
            json_out(['ok' => true, 'items' => $store->history((string) ($_GET['id'] ?? ''))]);
        case 'save':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'POST required'], 405);
            $in = json_in();
            $patch = is_array($in['patch'] ?? null) ? $in['patch'] : [];
            json_out($store->save(
                isset($in['id']) && $in['id'] !== '' ? (string) $in['id'] : null,
                $patch,
                isset($in['expectedUpdatedAt']) ? (string) $in['expectedUpdatedAt'] : null,
                (string) ($in['actor'] ?? '')
            ));
        case 'batchCreate':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'POST required'], 405);
            $in = json_in();
            $rows = is_array($in['rows'] ?? null) ? array_values($in['rows']) : [];
            if (count($rows) > 50) json_out(['ok' => false, 'error' => 'At most 50 rows per request.'], 400);
            json_out($store->batchCreate($rows, (string) ($in['actor'] ?? ''), !empty($in['allowDuplicates'])));
        default:
            json_out(['ok' => false, 'error' => 'Unknown action'], 404);
    }
} catch (Throwable $e) {
    error_log('[onboarding] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    json_out(['ok' => false, 'error' => $e->getMessage()], 500);
}
