<?php
/** Builds a demo spreadsheet (fictional people) with the same tab layout as the real one. */
final class Demo
{
    public static function tabs(FakeSheets $f, array $recruit, array $onboard, array $complete, array $direct, array $withdraw): void
    {
        $recHead = ['CUT OFF', 'HIRING DATE', 'EMPLOYMENT STATUS', 'FULL NAME', 'POSITION', 'DEPARTMENT', 'CONTACT NO.', 'EMAIL ADDRESS',
            'STATUS', 'BASIC SALARY', 'ALLOWANCES', 'DATE ENCODED', 'ENCODED BY', 'SUPERVISOR APPROVAL', 'MS. JAM APPROVAL',
            'CONTRACT STATUS', 'NOTES', 'REQUIREMENTS STATUS', 'VERIFIED BY', 'DATE VERIFIED', 'APPLICANT ID'];
        $onbHead = array_merge(['DATE ENCODED', 'ENCODED BY', 'HIRING DATE', 'CONTRACT STATUS', 'DAYS LEFT', 'APPLICANT ID', 'EMPLOYEE NAME',
            'POSITION', 'DEPARTMENT', 'EMPLOYMENT STATUS', 'BASIC SALARY', 'ALLOWANCES', 'CONTACT NO.', 'EMAIL ADDRESS', 'ASSIGNED TO',
            'APPLICATION STATUS', 'OVERALL REQUIREMENTS', 'MISSING REQUIREMENTS'], Config::REQUIREMENTS,
            ['LAST SUBMISSION RECEIVED', 'LAST FOLLOW-UP SENT', 'FOLLOW-UP COUNT', 'NOTIFICATION STATUS', 'REMARKS', 'X']);
        $wdHead = ['CUT OFF', 'HIRING DATE', 'EMPLOYMENT STATUS', 'FULL NAME', 'POSITION', 'DEPARTMENT', 'STATUS', 'BASIC SALARY',
            'ALLOWANCES', 'DATE ENCODED', 'ENCODED BY', 'SUP. APPROVAL', 'MS. JAM APPROVAL', 'CONTRACT STATUS', 'REASON', 'APPLICANT ID'];
        $pad = fn($rows, $before) => array_merge(array_fill(0, $before, []), $rows);
        $f->setTab('SUMMARY', [['SUMMARY']]);
        $f->setTab('RECRUITMENT', $pad(array_merge([$recHead], $recruit), 3), [[5, 16, 1, 1]], 60);
        $f->setTab('ONBOARDING', array_merge([$onbHead], $onboard), [], 60);
        $f->setTab('COMPLETE REQUIREMENTS', array_merge([$onbHead], $complete), [], 60);
        $f->setTab('DIRECT EMPLOYEES 2026', $pad(array_merge([$recHead], $direct), 3), [], 60);
        $f->setTab('WITHDRAW', $pad(array_merge([$wdHead], $withdraw), 1), [], 60);
    }

    public static function seed(string $file): void
    {
        $f = new FakeSheets($file);
        $d = fn($days) => W::dateToSerial((new DateTimeImmutable('today', W::tz()))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d'));
        $people = [
            // name, position, dept, stage, hire offset, assigned, reqs done count
            ['DELA CRUZ, MARIA ANGELICA', 'Staff Nurse', 'NURSING', 'FOR REQUIREMENTS', 4, 'REN MABRAS', 6],
            ['SANTOS, JOHN PAUL', 'Medical Technologist', 'LABORATORY', 'FOR REQUIREMENTS', 12, 'DANG LOSO', 2],
            ['REYES, KRISTINE JOY', 'Pharmacist', 'PHARMACY', 'FOR ORIENTATION', 6, 'ISHI MANAY', 15],
            ['GARCIA, MARK ANTHONY', 'Radiologic Technologist', 'RADIOLOGY', 'FOR CONTRACT SIGNING', 2, 'REN MABRAS', 19],
            ['MENDOZA, ALYSSA MAE', 'Nursing Attendant', 'NURSING', 'FOR DEPLOYMENT', 1, 'CRISTIAN', 19],
            ['BAUTISTA, CARLO MIGUEL', 'IT Support', 'IT', 'FOR REQUIREMENTS', 20, 'ALI', 0],
            ['VILLANUEVA, PATRICIA ANN', 'HR Assistant', 'HUMAN RESOURCES', 'FOR ORIENTATION', 9, 'CJ', 12],
            ['RAMOS, JOSHUA', 'Physical Therapist', 'REHAB', 'FOR REQUIREMENTS', 3, 'DANG LOSO', 9],
            ['AQUINO, BEA NICOLE', 'Dietitian', 'NUTRITION', 'FOR CONTRACT SIGNING', 15, 'ISHI MANAY', 17],
            ['CASTILLO, RAFAEL', 'Billing Clerk', 'FINANCE', 'FOR REQUIREMENTS', 25, 'CJ', 4],
        ];
        $deployed = [['FERNANDEZ, ANGELO', 'Staff Nurse', 'NURSING', -20], ['NAVARRO, CAMILLE', 'Medical Technologist', 'LABORATORY', -9],
            ['TORRES, MIGUEL', 'Pharmacy Aide', 'PHARMACY', -3], ['LOPEZ, DANIELLE', 'Admitting Clerk', 'ADMITTING', -40]];
        $withdrawn = [['MORALES, KEVIN', 'Staff Nurse', 'NURSING', 'WITHDRAW', 'Accepted another offer'],
            ['PASCUAL, RICA', 'Cashier', 'FINANCE', 'CANCELLED', 'Did not complete requirements']];
        $recruit = []; $onboard = []; $complete = []; $direct = []; $withdraw = [];
        foreach ($people as $i => [$n, $pos, $dep, $stage, $h, $as, $done]) {
            $id = W::uuid();
            $phone = '09' . sprintf('%09d', 171234560 + $i * 7919);
            $recruit[] = [$i === 0 ? W::cutOffFor(W::serialToDate($d(20))->format('Y-m-d')) : '', $d($h), 'PROBATIONARY', $n, $pos, $dep, $phone, strtolower(preg_replace('/[^A-Za-z]/', '', explode(',', $n)[0])) . $i . '@example.com',
                $stage, '25000', '2000', $d(-10 + $i), 'Ren', 'APPROVED', $i % 3 ? 'APPROVED' : 'FOR CHECKING', $stage === 'FOR DEPLOYMENT' ? 'SIGNED' : 'FOR SIGNING',
                '', $done >= 19 ? 'COMPLETE' : 'INCOMPLETE', '', '', $id];
            $reqs = [];
            foreach (Config::REQUIREMENTS as $k => $q) $reqs[] = $k < $done ? 'COMPLETE' : 'PENDING';
            $onboard[] = array_merge([$d(-10 + $i), 'Ren', $d($h), $stage === 'FOR DEPLOYMENT' ? 'SIGNED' : 'FOR SIGNING', '=C' . ($i + 2) . '-TODAY()', $id, $n, $pos, $dep,
                'PROBATIONARY', '25000', '2000', $phone, '', $as, $stage, $done >= 19 ? 'COMPLETE' : 'INCOMPLETE', ''], $reqs, ['', '', '', '', '', '']);
        }
        foreach ($deployed as $i => [$n, $pos, $dep, $h]) {
            $id = W::uuid();
            $row = ['NOV 16-30', $d($h), 'PROBATIONARY', $n, $pos, $dep, "0918555000$i", '', 'DEPLOYED', '27000', '1500', $d($h - 20), 'Dang', 'APPROVED', 'APPROVED', 'SIGNED', '', 'COMPLETE', 'Cristian', $d($h - 2), $id];
            $direct[] = $row;
            $complete[] = array_merge([$d($h - 20), 'Dang', $d($h), 'SIGNED', '', $id, $n, $pos, $dep, 'PROBATIONARY', '27000', '1500', "0918555000$i", '', 'DANG LOSO', 'DEPLOYED', 'COMPLETE', ''],
                array_fill(0, count(Config::REQUIREMENTS), 'COMPLETE'), ['', '', '', '', '', '']);
        }
        foreach ($withdrawn as $i => [$n, $pos, $dep, $st, $why]) {
            $withdraw[] = ['NOV 16-30', $d(-5 - $i), 'PROBATIONARY', $n, $pos, $dep, $st, '24000', '', $d(-30), 'Ishi', 'APPROVED', 'FOR CHECKING', 'HOLD', $why, W::uuid()];
        }
        self::tabs($f, $recruit, $onboard, $complete, $direct, $withdraw);
        $f->save();
        $store = new Store($f);
        $store->import(false);
        $f->save();
        // A few saves so the dashboard has recent activity.
        foreach ([[2, 'Ishi', ['UPDATED CV' => 'COMPLETE', 'MEDICAL TESTS' => 'COMPLETE']], [1, 'Ren', ['STAGE' => 'FOR ORIENTATION']],
                  [0, 'Dang', ['ASSIGNED TO' => 'REN MABRAS', 'NOTES' => 'Waiting for NBI clearance']]] as [$k, $who, $patch]) {
            $rec = $store->readAll()['records'][$k];
            $store->save($rec['APPLICANT ID'], $patch, $rec['UPDATED AT'], $who);
        }
        $f->save();
    }
}
