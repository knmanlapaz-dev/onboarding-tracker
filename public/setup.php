<?php
/**
 * Owner-only setup page: connection check, first import into APPLICANTS, and tab tidy-up.
 * Protected by the SETUP_KEY environment variable (the main app has no sign-in, by request).
 */
require __DIR__ . '/../src/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    same_origin_or_die();
    $in = json_in();
    $key = trim(Config::env('SETUP_KEY'));
    if (!app_demo()) {
        if ($key === '') json_out(['ok' => false, 'error' => 'Set the SETUP_KEY environment variable on your host first (any long password), then reload.'], 403);
        if (!hash_equals($key, trim((string) ($in['key'] ?? '')))) { usleep(800000); json_out(['ok' => false, 'error' => 'Wrong setup key.'], 403); }
    }
    @set_time_limit(300);
    try {
        $sb = app_backend();
        $store = new Store($sb);
        switch ($in['action'] ?? '') {
            case 'status':
                $meta = $sb->meta(true);
                $tabs = [];
                foreach (Sync::specs() as $s) $tabs[$s['name']] = isset($meta[$s['name']]);
                $count = $store->hasMaster() ? count($store->readAll()['records']) : null;
                json_out(['ok' => true, 'demo' => app_demo(),
                    'account' => $sb instanceof GoogleSheets ? $sb->serviceAccountEmail() : 'demo',
                    'sheetUrl' => $sb->url(), 'tabs' => $tabs, 'applicants' => $count,
                    'hasHistory' => isset($meta[Config::HISTORY]),
                    'protections' => $sb instanceof GoogleSheets ? $sb->protections() : []]);
            case 'import':
                json_out($store->import(!empty($in['preview'])));
            case 'cutoffs':
                json_out($store->fixData(!empty($in['preview'])));
            case 'tidy':
                $preview = !empty($in['preview']);
                json_out($store->tidy($preview, max(0, (int) ($in['offset'] ?? 0)), $preview ? 1000000 : 15));
            case 'layout':
                json_out($store->fixLayout());
            case 'shifted':
                json_out($store->removeShifted(!empty($in['preview'])));
            case 'emails':
                json_out($store->repairEmails(!empty($in['preview'])));
            case 'clean':
                json_out($store->cleanEmptyRows(!empty($in['preview']), false));
            case 'merge':
                json_out($store->mergeDuplicates(!empty($in['preview'])));
            default:
                json_out(['ok' => false, 'error' => 'Unknown action'], 400);
        }
    } catch (Throwable $e) {
        error_log('[onboarding setup] ' . $e->getMessage());
        json_out(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}
header('Content-Type: text/html; charset=utf-8');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Setup · Onboarding Tracker</title>
<link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
  :root { --bg:#f5f7fb; --card:#fff; --ink:#0f172a; --muted:#64748b; --line:#e2e8f0; --brand:#2563eb; --ok:#16a34a; --bad:#dc2626; --warn:#b45309; }
  * { box-sizing: border-box; }
  body { margin:0; font:14px/1.55 Inter,-apple-system,"Segoe UI",Roboto,Arial,sans-serif; color:var(--ink); background:var(--bg); }
  .wrap { max-width: 760px; margin: 0 auto; padding: 32px 16px 64px; }
  h1 { font-size: 22px; margin: 0 0 4px; } .sub { color: var(--muted); margin: 0 0 24px; }
  .card { background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 20px; margin-bottom: 16px; box-shadow: 0 1px 2px rgba(15,23,42,.05); }
  .card h2 { font-size: 16px; margin: 0 0 6px; display: flex; gap: 10px; align-items: center; }
  .num { width: 24px; height: 24px; border-radius: 50%; background: #eff6ff; color: var(--brand); display: grid; place-items: center; font-size: 12px; font-weight: 700; }
  p { margin: 6px 0 12px; color: #334155; }
  input { width: 100%; height: 40px; border: 1px solid var(--line); border-radius: 10px; padding: 0 12px; font: inherit; }
  button { height: 38px; border-radius: 10px; border: 1px solid var(--line); background: #fff; padding: 0 14px; font: inherit; font-weight: 600; cursor: pointer; margin: 4px 6px 4px 0; }
  button.primary { background: var(--brand); border-color: var(--brand); color: #fff; }
  button:disabled { opacity: .5; cursor: default; }
  pre { background: #0b1220; color: #e2e8f0; border-radius: 10px; padding: 12px 14px; white-space: pre-wrap; font-size: 12.5px; margin: 10px 0 0; min-height: 20px; }
  .ok { color: var(--ok); } .bad { color: var(--bad); } .warn { color: var(--warn); }
  ul { margin: 6px 0; padding-left: 20px; } a { color: var(--brand); }
  .row { display: flex; gap: 8px; } .row input { flex: 1; }
</style>
</head>
<body>
<div class="wrap">
  <h1>Onboarding Tracker setup</h1>
  <p class="sub">For the owner. Run these once after connecting your Google Sheet. <a href="./">Back to the app</a></p>

  <div class="card">
    <h2><span class="num">1</span>Connect</h2>
    <p>Enter the setup key you set on your host (SETUP_KEY). It is only used on this page.</p>
    <div class="row"><input id="key" type="password" autocomplete="current-password" placeholder="Setup key"><button class="primary" onclick="status()">Check connection</button></div>
    <pre id="out1"></pre>
  </div>

  <div class="card">
    <h2><span class="num">2</span>Copy everyone into APPLICANTS</h2>
    <p>Creates the APPLICANTS and HISTORY tabs (if missing) and copies each person from RECRUITMENT, ONBOARDING, COMPLETE REQUIREMENTS, DIRECT EMPLOYEES 2026 and WITHDRAW, one row per person. Your tabs are only read. Safe to run again: people already copied are skipped.</p>
    <button onclick="imp(true)">Preview</button><button class="primary" onclick="imp(false)">Copy now</button>
    <pre id="out2"></pre>
  </div>

  <div class="card">
    <h2><span class="num">2b</span>Fix cut-offs and stages</h2>
    <p>Sets each person's CUT OFF from their hiring date: the 8th to the 22nd (e.g. <b>November 8-22</b>), or the 23rd to the 7th of the next month (e.g. <b>November 23-December 7</b>). Also fixes stages that aren't real stages (for example a department typed in the status column): they become For requirements. Changes APPLICANTS only; run step 3 afterwards to copy the cut-offs to the tabs. New and edited people get their cut-off automatically.</p>
    <button onclick="cut(true)">Preview</button><button class="primary" onclick="cut(false)">Fix now</button>
    <pre id="out2b"></pre>
  </div>

  <div class="card">
    <h2><span class="num">3</span>Tidy up the tabs</h2>
    <p>Puts each person in exactly the tabs their stage belongs to (one row each), adds copies to the tabs their stage needs and updates every row they have (nothing is moved or deleted). <b>Make a copy of the spreadsheet first</b> (File &gt; Make a copy). Preview changes nothing.</p>
    <button onclick="tidy(true)">Preview</button><button class="primary" onclick="tidy(false)">Tidy up now</button>
    <pre id="out3"></pre>
  </div>

  <div class="card">
    <h2><span class="num">4</span>Arrange RECRUITMENT</h2>
    <p>Sorts RECRUITMENT by hiring date and rebuilds the CUT OFF column: one merged cell per cut-off in the same style, empty rows at the bottom, normal row heights. Nothing is deleted. The app also does this by itself after 10 minutes without typing in the tab, so run it when nobody is encoding.</p>
    <button class="primary" onclick="arrange()">Arrange now</button>
    <pre id="out4"></pre>
  </div>

  <div class="card">
    <h2><span class="num">5</span>Merge duplicate applicants</h2>
    <p>Finds people saved twice in APPLICANTS (same name in any order, for example "Bojos, Ma. Doella" and "Ma. Doella Bojos", and the same hiring date). Keeps the older record, fills its empty fields from the newer one and removes the newer one from APPLICANTS. Rows in the other tabs are not deleted; remove any extra row yourself.</p>
    <button onclick="merge(true)">Preview</button>
    <button class="primary" onclick="merge(false)">Merge now</button>
    <pre id="out5"></pre>
  </div>

  <div class="card">
    <h2><span class="num">6</span>Clear leftover status cells</h2>
    <p>Finds RECRUITMENT rows that have no name and nothing typed in them except APPLICATION STATUS, REQUIREMENTS STATUS, VERIFIED BY, DATE VERIFIED or the Applicant ID: leftovers from people whose details were deleted. Clears only those cells. Rows with anything else typed in them are not touched. Run it when nobody is encoding.</p>
    <button onclick="clean(true)">Preview</button>
    <button class="primary" onclick="clean(false)">Clear now</button>
    <pre id="out6"></pre>
  </div>

  <div class="card">
    <h2><span class="num">7</span>Repair the EMAIL ADDRESS column</h2>
    <p>Finds RECRUITMENT rows where EMAIL ADDRESS holds a status (for example "FOR REQUIREMENTS") instead of an email. The real email is looked up in ONBOARDING, COMPLETE REQUIREMENTS, DIRECT EMPLOYEES 2026, WITHDRAW and the system's records (only read, never changed) and put back. When none is found the cell is emptied so the encoder can type it. If APPLICATION STATUS is blank, the status is moved there.</p>
    <button onclick="emails(true)">Preview</button>
    <button class="primary" onclick="emails(false)">Repair now</button>
    <pre id="out7"></pre>
  </div>

  <div class="card">
    <h2><span class="num">8</span>Remove records read one column off</h2>
    <p>Finds people whose name in the system is an employee number (for example "N26-1549") and whose position is a person's name. They were made when a column was added to RECRUITMENT and the import read the tab one column off. Each is removed from the system; anything filled in on it in the app is kept on the real person. Nothing in the Google Sheet is changed.</p>
    <button onclick="shifted(true)">Preview</button>
    <button class="primary" onclick="shifted(false)">Remove now</button>
    <pre id="out8"></pre>
  </div>
</div>
<script>
function $(id) { return document.getElementById(id); }
try { $('key').value = sessionStorage.getItem('obt_setup_key') || ''; } catch (e) {}
function post(body) {
  body.key = $('key').value;
  try { sessionStorage.setItem('obt_setup_key', body.key); } catch (e) {}
  return fetch('setup.php', {method: 'POST', headers: {'Content-Type': 'application/json'}, body: JSON.stringify(body)})
    .then(function (r) { return r.json(); })
    .then(function (d) { if (!d.ok) throw new Error(d.error || 'Failed'); return d; });
}
function busy(on) { document.querySelectorAll('button').forEach(function (b) { b.disabled = on; }); }
function show(id, text, cls) { $(id).textContent = text; $(id).className = cls || ''; }
function status() {
  busy(true); show('out1', 'Checking…');
  post({action: 'status'}).then(function (d) {
    var lines = [d.demo ? 'DEMO MODE: no Google key is set, so this uses a practice copy.' : 'Connected as ' + d.account];
    lines.push('Spreadsheet: ' + d.sheetUrl);
    Object.keys(d.tabs).forEach(function (t) { lines.push((d.tabs[t] ? '✓ ' : '✗ missing: ') + t); });
    lines.push(d.applicants === null ? 'APPLICANTS tab: not created yet (step 2 creates it)' : 'APPLICANTS: ' + d.applicants + ' people');
    var blocking = (d.protections || []).filter(function (p) { return !p.warningOnly && !p.appCanEdit; });
    if (blocking.length) {
      lines.push('');
      lines.push('⚠ ' + blocking.length + ' protected range(s) the app cannot edit:');
      blocking.forEach(function (p) { lines.push('  ' + p.tab + ' > ' + p.range + (p.description ? ' (' + p.description + ')' : '')); });
      lines.push('Fix: Data > Protect sheets and ranges, open each one and remove it, or add ' + d.account + ' as an editor.');
    } else if (!d.demo) {
      lines.push('No protected ranges block the app.');
    }
    show('out1', lines.join('\n'), blocking.length ? 'warn' : '');
  }).catch(function (e) { show('out1', e.message, 'bad'); }).finally(function () { busy(false); });
}
function imp(preview) {
  if (!preview && !confirm('Copy everyone into the APPLICANTS tab now?')) return;
  busy(true); show('out2', preview ? 'Reading the tabs…' : 'Copying… this can take a minute.');
  post({action: 'import', preview: preview}).then(function (d) {
    show('out2', (preview ? 'PREVIEW (nothing changed)\n' : 'DONE\n') + d.message);
  }).catch(function (e) { show('out2', e.message, 'bad'); }).finally(function () { busy(false); });
}
function cut(preview) {
  if (!preview && !confirm('Fix cut-offs and stages in APPLICANTS now?')) return;
  busy(true); show('out2b', 'Working…');
  post({action: 'cutoffs', preview: preview}).then(function (d) {
    show('out2b', (preview ? 'PREVIEW (nothing changed)\n' : 'DONE\n') +
      'Cut-offs ' + (preview ? 'to fix' : 'fixed') + ': ' + d.cutoffs + '\nStages ' + (preview ? 'to fix' : 'fixed') + ': ' + d.stages +
      (d.examples.length ? '\nFor example:\n  ' + d.examples.join('\n  ') : '') +
      (d.noHiringDate ? '\n' + d.noHiringDate + ' people have no hiring date, so their cut-off stays blank.' : '') +
      (preview ? '' : '\n\nNow run step 3 (Tidy up) to copy the changes to the tabs.'), preview ? '' : 'ok');
  }).catch(function (e) { show('out2b', e.message, 'bad'); }).finally(function () { busy(false); });
}
function fmtTidy(d, preview) {
  var lines = [];
  Object.keys(d.perTab).forEach(function (t) { var p = d.perTab[t]; lines.push(t + ': ' + p.added + ' to add, ' + p.updated + ' to update, ' + p.removed + ' to remove' + (p.moved ? ', ' + p.moved + ' to move to the right cut-off group' : '')); });
  lines.push('Duplicate rows ' + (preview ? 'to remove' : 'removed') + ': ' + d.duplicates);
  if (d.orphanCount) lines.push('Rows not in APPLICANTS (left as they are): ' + d.orphanCount + '\n  ' + d.orphans.slice(0, 8).join('\n  '));
  return lines.join('\n');
}
function arrange() {
  show('out4', 'Arranging… keep this page open.');
  post({action: 'layout'}).then(function (d) {
    var r = d.RECRUITMENT || {};
    show('out4', typeof r === 'string' ? r : 'Done: ' + (r.rows || 0) + ' rows in ' + (r.groups || 0) + ' cut-off groups.', typeof r === 'string' ? 'bad' : 'ok');
  }).catch(function (e) { show('out4', e.message, 'bad'); });
}
function shifted(preview) {
  if (!preview && !confirm('Remove these records now?')) return;
  busy(true); show('out8', 'Working…');
  post({action: 'shifted', preview: preview}).then(function (d) {
    var lines = d.rows.map(function (r) { return r.bad + '  ->  ' + (r.real ? 'same person as ' + r.real : 'NO MATCH, left alone (check by hand)'); });
    show('out8', (preview ? 'PREVIEW (nothing changed)\n' : 'DONE, removed ' + d.removed + '\n') + (lines.length ? lines.join('\n') : 'Nothing found.'), preview ? '' : 'ok');
  }).catch(function (e) { show('out8', e.message, 'bad'); }).finally(function () { busy(false); });
}
function emails(preview) {
  if (!preview && !confirm('Repair the EMAIL ADDRESS cells now?')) return;
  busy(true); show('out7', 'Working…');
  post({action: 'emails', preview: preview}).then(function (d) {
    var lines = d.rows.map(function (r) { return 'Row ' + r.row + '  ' + r.name + ':  "' + r.was + '" -> ' + (r.email || '(empty, type it in)') + (r.found > 1 ? '  [' + r.found + ' different emails found, left empty]' : '') + (r.stageMoved ? '  + APPLICATION STATUS ' + r.stageMoved : ''); });
    var got = d.rows.filter(function (r) { return r.email; }).length;
    show('out7', (preview ? 'PREVIEW (nothing changed)\n' : 'DONE\n') + (d.rows.length ? lines.join('\n') + '\n\n' + got + ' of ' + d.rows.length + (preview ? ' emails can be restored.' : ' emails restored.') : 'No status words found in the EMAIL ADDRESS column.'), preview ? '' : 'ok');
  }).catch(function (e) { show('out7', e.message, 'bad'); }).finally(function () { busy(false); });
}
function clean(preview) {
  if (!preview && !confirm('Clear the leftover status cells now?')) return;
  busy(true); show('out6', 'Working…');
  post({action: 'clean', preview: preview}).then(function (d) {
    show('out6', (preview ? 'PREVIEW (nothing changed)\n' : 'DONE\n') + (d.rows.length ? (preview ? 'Rows to clear: ' : 'Cleared rows: ') + d.rows.join(', ') : 'No leftover cells found.'), preview ? '' : 'ok');
  }).catch(function (e) { show('out6', e.message, 'bad'); }).finally(function () { busy(false); });
}
function merge(preview) {
  if (!preview && !confirm('Merge the duplicates now?')) return;
  busy(true); show('out5', 'Working…');
  post({action: 'merge', preview: preview}).then(function (d) {
    show('out5', (preview ? 'PREVIEW (nothing changed)\n' : 'DONE\n') + (d.count ? d.merged.join('\n') : 'No duplicates found.'), preview ? '' : 'ok');
  }).catch(function (e) { show('out5', e.message, 'bad'); }).finally(function () { busy(false); });
}
function tidy(preview) {
  if (!preview && !confirm('Tidy up the tabs now? Make sure you have a backup copy of the spreadsheet.')) return;
  busy(true);
  if (preview) {
    show('out3', 'Working out the changes…');
    post({action: 'tidy', preview: true}).then(function (d) {
      show('out3', 'PREVIEW for ' + d.total + ' applicants (nothing changed)\n' + fmtTidy(d, true) + '\n\nIf this looks right, click "Tidy up now".');
    }).catch(function (e) { show('out3', e.message, 'bad'); }).finally(function () { busy(false); });
    return;
  }
  var total = {perTab: {}, duplicates: 0, orphans: [], orphanCount: 0};
  (function step(offset) {
    show('out3', 'Tidying… ' + offset + ' done. Keep this page open.');
    post({action: 'tidy', preview: false, offset: offset}).then(function (d) {
      Object.keys(d.perTab).forEach(function (t) {
        var a = total.perTab[t] || (total.perTab[t] = {added: 0, updated: 0, removed: 0, moved: 0});
        a.added += d.perTab[t].added; a.updated += d.perTab[t].updated; a.removed += d.perTab[t].removed; a.moved += d.perTab[t].moved || 0;
      });
      total.duplicates += d.duplicates;
      total.skipped = (total.skipped || []).concat(d.skipped || []);
      if (d.done < d.total) return step(d.done);
      var sk = total.skipped || [];
      show('out3', 'DONE for ' + d.total + ' applicants\n' + fmtTidy(total, false) +
        (sk.length ? '\n\nProtected cells skipped (' + sk.length + '): ' + sk.slice(0, 10).join(', ') +
          '\nTo let the app write these, add the service account as an editor in Data > Protect sheets and ranges, then run Tidy up again.' : ''), sk.length ? 'warn' : 'ok');
      busy(false);
    }).catch(function (e) { show('out3', 'Stopped at ' + offset + ': ' + e.message + '\nClick "Tidy up now" again to continue (it is safe to repeat).', 'bad'); busy(false); });
  })(0);
}
</script>
</body>
</html>
