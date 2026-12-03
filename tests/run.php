<?php
/** Automated checks against the demo sheet: php tests/run.php */
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Demo.php';
$file = sys_get_temp_dir() . '/obt-test-' . getmypid() . '.json';
@unlink($file);
Demo::seed($file);
$fails = 0;
function ok($cond, $msg) { global $fails; echo ($cond ? "  ok   " : "  FAIL ") . $msg . "\n"; if (!$cond) $fails++; }
function fresh($file) { return new Store(new FakeSheets($file)); }
function tabRows($file, $tab) { $f = new FakeSheets($file); return $f->sheet($tab)['cells']; }
function findIn($file, $tab, $col, $id) {
    $out = [];
    foreach (tabRows($file, $tab) as $i => $r) if (($r[$col - 1] ?? '') === $id) $out[] = $i + 1;
    return $out;
}

echo "Create\n";
$s = fresh($file);
$res = $s->save(null, ['FULL NAME' => 'LIM, ANDREA', 'POSITION' => 'Nurse', 'HIRING DATE' => '2026-12-20', 'CUT OFF' => 'DEC 1-15',
    'CONTACT NO.' => '09171112222', 'BASIC SALARY' => '30000'], null, 'Tester');
$s->sb->flush();
ok($res['ok'], 'saved new applicant');
$id = $res['record']['APPLICANT ID'];
ok(str_contains($res['notice'], 'added to RECRUITMENT and ONBOARDING'), 'notice: ' . $res['notice']);
$r = findIn($file, 'RECRUITMENT', 21, $id);
ok(count($r) === 1, 'one RECRUITMENT row');
ok($r && $r[0] === 15, 'placed inside the DEC 1-15 merged group (row ' . ($r[0] ?? '-') . ')');
$row = tabRows($file, 'RECRUITMENT')[$r[0] - 1];
ok($row[6] === '09171112222', 'phone keeps leading 0');
ok(is_int($row[1]) || is_float($row[1]), 'hiring date written as a real date');
ok(($row[8] ?? '') === 'FOR REQUIREMENTS', 'stage in status column');
$o = findIn($file, 'ONBOARDING', 6, $id);
ok(count($o) === 1, 'one ONBOARDING row');
$fx = (new FakeSheets($file))->sheet('ONBOARDING')['formulas'] ?? [];
ok(isset($fx[$o[0]][5]), 'Days-left formula copied to the new ONBOARDING row');
$master = fresh($file)->readAll();
ok(count(array_filter($master['records'], fn($x) => $x['FULL NAME'] === 'LIM, ANDREA')) === 1, 'one APPLICANTS row');
ok(array_values(array_filter($master['records'], fn($x) => $x['APPLICANT ID'] === $id))[0]['CONTACT NO.'] === '09171112222', 'APPLICANTS phone kept as text');

echo "Duplicate guard\n";
$d = fresh($file)->save(null, ['FULL NAME' => 'Lim, Andrea', 'HIRING DATE' => '2026-12-20'], null, 'Tester');
ok(!$d['ok'] && !empty($d['duplicate']), 'same name + date is flagged');

echo "Update + conflict\n";
$rec = array_values(array_filter(fresh($file)->readAll()['records'], fn($x) => $x['APPLICANT ID'] === $id))[0];
$u = fresh($file)->save($id, ['POSITION' => 'Senior Nurse', 'UPDATED CV' => 'COMPLETE'], $rec['UPDATED AT'], 'Ren');
ok($u['ok'], 'update saved');
$row = tabRows($file, 'ONBOARDING')[findIn($file, 'ONBOARDING', 6, $id)[0] - 1];
ok($row[7] === 'Senior Nurse', 'position updated in ONBOARDING');
ok($row[18] === 'COMPLETE', 'requirement ticked in ONBOARDING column S');
ok(str_contains($row[17], 'MEDICAL TESTS') && !str_contains($row[17], 'UPDATED CV'), 'missing requirements recomputed');
$c = fresh($file)->save($id, ['POSITION' => 'X'], $rec['UPDATED AT'], 'Ishi');
ok(!$c['ok'] && !empty($c['conflict']), 'stale save is refused as a conflict');

echo "Blank does not wipe unless the user cleared it\n";
$rec = array_values(array_filter(fresh($file)->readAll()['records'], fn($x) => $x['APPLICANT ID'] === $id))[0];
fresh($file)->save($id, ['NOTES' => 'hello'], $rec['UPDATED AT'], 'Ren');
$row = tabRows($file, 'ONBOARDING')[findIn($file, 'ONBOARDING', 6, $id)[0] - 1];
ok($row[7] === 'Senior Nurse', 'untouched field stays');
$rec = array_values(array_filter(fresh($file)->readAll()['records'], fn($x) => $x['APPLICANT ID'] === $id))[0];
fresh($file)->save($id, ['POSITION' => ''], $rec['UPDATED AT'], 'Ren');
$row = tabRows($file, 'ONBOARDING')[findIn($file, 'ONBOARDING', 6, $id)[0] - 1];
ok($row[7] === '', 'cleared field is cleared in the tab');

echo "Move to DEPLOYED\n";
$rec = array_values(array_filter(fresh($file)->readAll()['records'], fn($x) => $x['APPLICANT ID'] === $id))[0];
$onbBefore = count(array_filter(tabRows($file, 'ONBOARDING'), fn($r) => !empty($r[6])));
$m = fresh($file)->save($id, ['STAGE' => 'DEPLOYED'], $rec['UPDATED AT'], 'Ren');
ok($m['ok'], 'stage saved: ' . $m['notice']);
ok(count(findIn($file, 'ONBOARDING', 6, $id)) === 0, 'removed from ONBOARDING');
ok(count(array_filter(tabRows($file, 'ONBOARDING'), fn($r) => !empty($r[6]))) === $onbBefore - 1, 'ONBOARDING row deleted (not just blanked)');
$rr = tabRows($file, 'RECRUITMENT');
ok(count(findIn($file, 'RECRUITMENT', 21, $id)) === 0, 'cleared from RECRUITMENT');
ok(count(findIn($file, 'COMPLETE REQUIREMENTS', 6, $id)) === 1, 'added to COMPLETE REQUIREMENTS');
ok(count(findIn($file, 'DIRECT EMPLOYEES 2026', 21, $id)) === 1, 'added to DIRECT EMPLOYEES 2026');

echo "Withdraw needs a reason\n";
$rec = array_values(array_filter(fresh($file)->readAll()['records'], fn($x) => $x['APPLICANT ID'] === $id))[0];
try { fresh($file)->save($id, ['STAGE' => 'WITHDRAWN'], $rec['UPDATED AT'], 'Ren'); ok(false, 'should require reason'); }
catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'reason'), 'reason required'); }
$w = fresh($file)->save($id, ['STAGE' => 'WITHDRAWN', 'EXIT REASON' => 'Relocated'], $rec['UPDATED AT'], 'Ren');
$wr = findIn($file, 'WITHDRAW', 16, $id);
ok(count($wr) === 1, 'in WITHDRAW');
$row = tabRows($file, 'WITHDRAW')[$wr[0] - 1];
ok($row[6] === 'WITHDRAW' && $row[14] === 'Relocated', 'WITHDRAW status + reason columns');
ok(count(findIn($file, 'COMPLETE REQUIREMENTS', 6, $id)) === 0 && count(findIn($file, 'DIRECT EMPLOYEES 2026', 21, $id)) === 0, 'removed from deployed tabs');

echo "Duplicate rows in a tab are cleaned up\n";
$f = new FakeSheets($file);
$s2 = new Store($f);
$any = $s2->readAll()['records'][1];
$sh = &$f->sheet('ONBOARDING');
$dupRow = $sh['cells'][findIn($file, 'ONBOARDING', 6, $any['APPLICANT ID'])[0] - 1];
$sh['cells'][] = $dupRow;
unset($sh);
$f->save();
ok(count(findIn($file, 'ONBOARDING', 6, $any['APPLICANT ID'])) === 2, 'set up a duplicate');
$t = fresh($file)->tidy(false);
ok($t['duplicates'] === 1, 'tidy removed 1 duplicate');
ok(count(findIn($file, 'ONBOARDING', 6, $any['APPLICANT ID'])) === 1, 'one row left');
$t2 = fresh($file)->tidy(true);
$changes = 0; foreach ($t2['perTab'] as $p) $changes += $p['added'] + $p['removed'];
ok($changes === 0 && $t2['duplicates'] === 0, 'second tidy finds nothing to move');

echo "Import is safe to run again\n";
$i = fresh($file)->import(false);
ok($i['stats']['added'] === 0, $i['message']);

echo "History\n";
$h = fresh($file)->history($id);
ok(count($h) >= 5, count($h) . ' history items for the test person');
ok(count(fresh($file)->recentActivity()) > 0, 'recent activity');

@unlink($file);
echo $fails ? "\n$fails FAILED\n" : "\nAll checks passed\n";
exit($fails ? 1 : 0);
