<?php
/**
 * Tests for `power` with no BMC: the argument and address rules, and the command line run against a fake
 * ipmitool on PATH (it records its arguments and whether the password arrived in IPMI_PASSWORD) and a fake
 * sshd that greets with a banner.
 * Run: php tests/powerTest.php
 */
$root = dirname(__DIR__);
require "$root/lib/power/powerLib.php";

$fails = 0;
$count = 0;
function check(string $name, bool $ok, string $why = ''): void
{
    global $fails, $count;
    $count++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $why === '' ? '' : "  -- $why") . "\n";
    $fails += $ok ? 0 : 1;
}

$o = PowerLib::parseArgs(['cycle', '10.0.0.5', '--confirm', '--reason', 'hung', '--host=192.0.2.9', '--host-up-ok']);
check('options parsed', $o['action'] === 'cycle' && $o['bmc'] === '10.0.0.5' && $o['confirm'] && $o['reason'] === 'hung'
    && $o['host'] === '192.0.2.9' && $o['hostUpOk']);
check('unknown action refused', isset(PowerLib::parseArgs(['explode', '10.0.0.5'])['error']));
check('unknown option refused', isset(PowerLib::parseArgs(['status', '10.0.0.5', '--force'])['error']));
check('missing address refused', isset(PowerLib::parseArgs(['status'])['error']));
check('host map derives the host', PowerLib::mapHost('10.20.3.4', '10.20.3.=192.0.2.') === '192.0.2.4');
check('host map ignores other prefixes', PowerLib::mapHost('10.21.3.4', '10.20.3.=192.0.2.') === '');
check('soft is destructive but not host-checked', in_array('soft', PowerLib::DESTRUCTIVE, true) && !in_array('soft', PowerLib::HOST_CHECKED, true));

$scratch = sys_get_temp_dir() . '/power-test-' . bin2hex(random_bytes(4));
mkdir("$scratch/bin", 0700, true);
file_put_contents("$scratch/bin/ipmitool", "#!/bin/sh\necho \"\$*\" >> \"$scratch/calls\"\n"
    . "[ -n \"\$IPMI_PASSWORD\" ] && echo pw-in-env >> \"$scratch/calls\"\n"
    . "if [ -s \"$scratch/goodpw\" ] && [ \"\$IPMI_PASSWORD\" != \"\$(cat \"$scratch/goodpw\")\" ]; then echo badpw >> \"$scratch/calls\"; exit 1; fi\n"
    . "[ -e \"$scratch/hang\" ] && case \"\$*\" in *'mc info'*) sleep 8;; esac\n"
    . "case \"\$*\" in *'-U root '*'mc info'*) exit 0;; *'mc info'*) exit 1;; esac\n"
    . "if [ -s \"$scratch/fail\" ] && echo \"\$*\" | grep -qE \"\$(cat \"$scratch/fail\")\"; then echo 'stub: Unable to establish IPMI session' >&2; exit 1; fi\n"
    . "echo \"Chassis Power is on (\$*)\"\nexit 0\n");
chmod("$scratch/bin/ipmitool", 0700);

function runPower(array $args, array $env, string $scratch): array
{
    @unlink("$scratch/calls");
    $base = ['PATH' => "$scratch/bin:" . getenv('PATH'), 'HOME' => $scratch, 'BMC_DEFAULTS_FILE' => "$scratch/none", 'BMC_LOG_DIR' => "$scratch/log"];
    $p = proc_open(array_merge([dirname(__DIR__) . '/power'], $args), [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes, null, $env + $base);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    return [proc_close($p), $out, (string) @file_get_contents("$scratch/calls")];
}
$pw = 'stub-' . bin2hex(random_bytes(4));

[$rc, $out] = runPower(['status', '10.0.0.5'], [], $scratch);
check('no BMC_PASS: exit 2', $rc === 2 && strpos($out, 'BMC_PASS must be set') !== false, "rc=$rc $out");
[$rc, $out, $calls] = runPower(['status', '10.0.0.5'], ['BMC_PASS' => $pw], $scratch);
check('status: admin refused, root accepted, status read', $rc === 0 && strpos($out, 'Chassis Power is on') !== false
    && strpos($calls, '-U admin') !== false && strpos($calls, '-U root -E chassis power status') !== false, "rc=$rc $out $calls");
check('password only in the environment, never an argument', strpos($calls, $pw) === false && strpos($calls, 'pw-in-env') !== false && strpos($calls, ' -P ') === false, $calls);
$log = (string) @file_get_contents("$scratch/log/bmc-actions/" . gmdate('Ymd') . '.jsonl');
check('audit log written as JSON lines', $log !== '' && json_decode(strtok($log, "\n"), true)['action'] === 'status', $log);
[$rc, $out] = runPower(['status', '10.0.0.5'], ['BMC_PASS' => $pw, 'BMC_ADDRESS_PREFIX' => '10.9.'], $scratch);
check('address outside BMC_ADDRESS_PREFIX: exit 2', $rc === 2 && strpos($out, 'must start with 10.9.') !== false, "rc=$rc $out");
[$rc, $out, $calls] = runPower(['cycle', '10.0.0.5'], ['BMC_PASS' => $pw], $scratch);
check('cycle without --confirm: exit 3, no ipmitool call', $rc === 3 && $calls === '', "rc=$rc $out $calls");
[$rc, $out] = runPower(['cycle', '10.0.0.5', '--confirm', '--host-up-ok'], ['BMC_PASS' => $pw], $scratch);
check('--host-up-ok without --reason: exit 1', $rc === 1 && strpos($out, 'needs --reason') !== false, "rc=$rc $out");

// A fake sshd that greets: the OS is running, so a hard cycle is refused.
file_put_contents("$scratch/sshd.php", '<?php $s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n";'
    . ' while ($c = @stream_socket_accept($s, 30)) { fwrite($c, "SSH-2.0-stub\r\n"); fclose($c); }');
$sshd = proc_open([PHP_BINARY, "$scratch/sshd.php"], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $sp);
$addr = trim((string) fgets($sp[1]));
[$rc, $out, $calls] = runPower(['cycle', '10.0.0.5', '--confirm', "--host=$addr"], ['BMC_PASS' => $pw], $scratch);
check('running host: cycle refused with exit 4, no power command', $rc === 4 && strpos($calls, 'chassis power cycle') === false
    && strpos($out, 'REFUSED') !== false, "rc=$rc $out $calls");
[$rc, $out, $calls] = runPower(['cycle', '10.0.0.5', '--confirm', "--host=$addr", '--host-up-ok', '--reason', 'kernel deadlock'], ['BMC_PASS' => $pw], $scratch);
check('running host with --host-up-ok and --reason: cycle runs', $rc === 0 && strpos($calls, 'chassis power cycle') !== false, "rc=$rc $out $calls");
[$rc, $out, $calls] = runPower(['soft', '10.0.0.5', '--confirm', "--host=$addr"], ['BMC_PASS' => $pw], $scratch);
check('soft is allowed on a running host (graceful)', $rc === 0 && strpos($calls, 'chassis power soft') !== false, "rc=$rc $out $calls");
proc_terminate($sshd);
proc_close($sshd);
[$rc, $out, $calls] = runPower(['cycle', '10.0.0.5', '--confirm', '--host=127.0.0.1:1'], ['BMC_PASS' => $pw], $scratch);
check('host not greeting: cycle runs', $rc === 0 && strpos($calls, 'chassis power cycle') !== false, "rc=$rc $out $calls");
[$rc, $out, $calls] = runPower(['cycle', '10.20.0.1', '--confirm'], ['BMC_PASS' => $pw, 'BMC_HOST_PREFIX_MAP' => '10.20.0.1=127.0.0.1:1'], $scratch);
check('host derived from BMC_HOST_PREFIX_MAP and probed', $rc === 0 && strpos($out, 'WARNING: no --host') === false, "rc=$rc $out");
[$rc, $out] = runPower(['cycle', '10.0.0.5', '--confirm'], ['BMC_PASS' => $pw], $scratch);
check('no host known: warns and proceeds as before', $rc === 0 && strpos($out, 'WARNING: no --host') !== false, "rc=$rc $out");
@unlink("$scratch/log/bmc-actions/" . gmdate('Ymd') . '.jsonl');
runPower(['status', '10.0.0.5'], ['BMC_PASS' => $pw, 'BMC_SESSION_VAR' => 'MY_RUN_ID', 'MY_RUN_ID' => 'run-42', 'SESSION_ID' => 'other'], $scratch);
runPower(['status', '10.0.0.5'], ['BMC_PASS' => $pw, 'SESSION_ID' => 'sess-7'], $scratch);
runPower(['status', '10.0.0.5'], ['BMC_PASS' => $pw, 'BMC_SESSION_VAR' => 'bad;name', 'USER' => 'ann'], $scratch);
$sessions = array_values(array_unique(array_map(function ($l) { return json_decode($l, true)['session']; },
    array_filter(explode("\n", (string) @file_get_contents("$scratch/log/bmc-actions/" . gmdate('Ymd') . '.jsonl'))))));
check('audit session: BMC_SESSION_VAR first, then SESSION_ID, then interactive-$USER', $sessions === ['run-42', 'sess-7', 'interactive-ann'], json_encode($sessions));
[$rc, $out, $calls] = runPower(['status', '10.0.0.5'], ['BMC_PASS' => $pw, 'BMC_USER' => 'admin'], $scratch);
check('pinned BMC_USER is the only user tried', $rc === 2 && strpos($calls, '-U root') === false, "rc=$rc $calls");

// A read that fails after the BMC authenticated must exit non-zero (a gate that runs `power status` relies
// on it), every command of a multi-command read is checked, and the audit log keeps the real exit code.
@unlink("$scratch/log/bmc-actions/" . gmdate('Ymd') . '.jsonl');
foreach ([['status', 'chassis power status'], ['sensors', 'sdr type Fan'], ['sel', 'sel elist']] as [$action, $failing]) {
    file_put_contents("$scratch/fail", $failing);
    [$rc, $out] = runPower([$action, '10.0.0.5'], ['BMC_PASS' => $pw], $scratch);
    check("$action: a read failing after authentication exits non-zero", $rc !== 0 && strpos($out, 'Unable to establish') !== false, "rc=$rc $out");
}
file_put_contents("$scratch/fail", 'sdr type Fan');
[$rc, $out] = runPower(['sensors', '10.0.0.5'], ['BMC_PASS' => $pw], $scratch);
check('sensors: output of the reads before the failure is kept', $rc !== 0 && strpos($out, 'sdr type Voltage') !== false, $out);
file_put_contents("$scratch/fail", 'chassis power cycle');
[$rc] = runPower(['cycle', '10.0.0.5', '--confirm', '--host=127.0.0.1:1'], ['BMC_PASS' => $pw], $scratch);
check('a failed destructive action exits non-zero', $rc !== 0);
unlink("$scratch/fail");
$rows = array_map(function ($l) { return json_decode($l, true); }, array_filter(explode("\n", (string) @file_get_contents("$scratch/log/bmc-actions/" . gmdate('Ymd') . '.jsonl'))));
$failed = array_values(array_filter($rows, function ($r) { return ($r['result'] ?? '') === 'failed'; }));
check('audit log: one failed row per failure, each with its real exit code', count($failed) === 5
    && count(array_filter($failed, function ($r) { return strpos($r['detail'], 'exit=0') === 0; })) === 0, json_encode($failed));

// A BMC that does not answer the login keeps the call busy until its caller's timeout kills it. The call must still
// have left an audit row, written before the login: an 'attempt' row and no 'started' row.
file_put_contents("$scratch/hang", '1');
@unlink("$scratch/log/bmc-actions/" . gmdate('Ymd') . '.jsonl');
$p = proc_open(['timeout', '2', dirname(__DIR__) . '/power', 'on', '10.0.0.5', '--confirm', '--reason', 'dark bmc test'],
    [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
    ['PATH' => "$scratch/bin:" . getenv('PATH'), 'HOME' => $scratch, 'BMC_DEFAULTS_FILE' => "$scratch/none", 'BMC_LOG_DIR' => "$scratch/log", 'BMC_PASS' => $pw]);
stream_get_contents($pipes[1]);
stream_get_contents($pipes[2]);
$rc = proc_close($p);
$rows = array_values(array_map(function ($l) { return json_decode($l, true); },
    array_filter(explode("\n", (string) @file_get_contents("$scratch/log/bmc-actions/" . gmdate('Ymd') . '.jsonl')))));
$results = array_map(function ($r) { return $r['result'] ?? ''; }, $rows);
check('a call killed during the login leaves an attempt row (action, BMC, reason) and no started row', $rc === 124
    && in_array('attempt', $results, true) && !in_array('started', $results, true)
    && ($rows[0]['action'] ?? '') === 'on' && ($rows[0]['bmc_ip'] ?? '') === '10.0.0.5' && ($rows[0]['reason'] ?? '') === 'dark bmc test',
    "rc=$rc " . json_encode($rows));
@unlink("$scratch/hang");
@unlink("$scratch/log/bmc-actions/" . gmdate('Ymd') . '.jsonl');
runPower(['status', '10.0.0.5'], ['BMC_PASS' => $pw], $scratch);
$results = array_map(function ($l) { return json_decode($l, true)['result'] ?? ''; },
    array_filter(explode("\n", (string) @file_get_contents("$scratch/log/bmc-actions/" . gmdate('Ymd') . '.jsonl'))));
check('a call that logs in writes attempt, then started, then ok', array_values($results) === ['attempt', 'started', 'ok'], json_encode($results));

// `on` and `soft` never probe the host: they cannot kill a running OS.
$sshd2 = proc_open([PHP_BINARY, "$scratch/sshd.php"], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $sp2);
$addr2 = trim((string) fgets($sp2[1]));
[$rc, $out, $calls] = runPower(['on', '10.0.0.5', '--confirm', "--host=$addr2"], ['BMC_PASS' => $pw], $scratch);
check('on is not refused on a running host', $rc === 0 && strpos($calls, 'chassis power on') !== false, "rc=$rc $out");
proc_terminate($sshd2);
proc_close($sshd2);

// BMC_PASS_PREVIOUS: during a password change rolled out BMC by BMC, a BMC not yet changed still logs in, with a
// warning and an audit row; the current password is always tried first; no password reaches the log or argv.
@unlink("$scratch/fail");
$old = 'old-' . bin2hex(random_bytes(4));
file_put_contents("$scratch/goodpw", $old);
@unlink("$scratch/log/bmc-actions/" . gmdate('Ymd') . '.jsonl');
[$rc, $out, $calls] = runPower(['status', '10.0.0.5'], ['BMC_PASS' => $pw, 'BMC_PASS_PREVIOUS' => $old], $scratch);
check('previous password logs in when the new one is refused', $rc === 0 && strpos($out, 'accepted BMC_PASS_PREVIOUS') !== false
    && strpos($calls, 'chassis power status') !== false, "rc=$rc $out");
$alog = (string) @file_get_contents("$scratch/log/bmc-actions/" . gmdate('Ymd') . '.jsonl');
check('the audit log records the previous-password login', strpos($alog, '"previous_password"') !== false, $alog);
check('no password in the audit log or the arguments', strpos($alog, $old) === false && strpos($alog, $pw) === false
    && strpos($calls, $old) === false && strpos($calls, $pw) === false);
[$rc, $out] = runPower(['status', '10.0.0.5'], ['BMC_PASS' => $pw], $scratch);
check('without BMC_PASS_PREVIOUS a BMC on the old password is refused', $rc === 2 && strpos($out, 'BMC_PASS_PREVIOUS') === false, "rc=$rc $out");
[$rc, $out] = runPower(['status', '10.0.0.5'], ['BMC_PASS' => 'x1', 'BMC_PASS_PREVIOUS' => 'y1'], $scratch);
check('both refused: exit 2 naming both', $rc === 2 && strpos($out, 'with BMC_PASS and BMC_PASS_PREVIOUS') !== false, "rc=$rc $out");
file_put_contents("$scratch/goodpw", $pw);
[$rc, $out, $calls] = runPower(['status', '10.0.0.5'], ['BMC_PASS' => $pw, 'BMC_PASS_PREVIOUS' => $old], $scratch);
check('the current password is tried first and no warning when it works', $rc === 0 && strpos($out, 'WARNING') === false
    && strpos($calls, 'badpw') === false, "rc=$rc $out $calls");

// Which password a login used: two runs with the same user can use different passwords (one from the defaults
// file, one set in the environment), so the started and auth_failed rows name the source, never the value.
$filePw = 'file-' . bin2hex(random_bytes(4));
file_put_contents("$scratch/defaults", "BMC_PASS=$filePw\n");
chmod("$scratch/defaults", 0600);
$withFile = ['BMC_DEFAULTS_FILE' => "$scratch/defaults"];
$rowsOf = function () use ($scratch): array {
    return array_map(function ($l) { return json_decode($l, true); },
        array_filter(explode("\n", (string) @file_get_contents("$scratch/log/bmc-actions/" . gmdate('Ymd') . '.jsonl'))));
};
$detailOf = function (string $result) use ($rowsOf): string {
    $hit = array_values(array_filter($rowsOf(), function ($r) use ($result) { return ($r['result'] ?? '') === $result; }));
    return $hit === [] ? '' : (string) end($hit)['detail'];
};
@unlink("$scratch/log/bmc-actions/" . gmdate('Ymd') . '.jsonl');
file_put_contents("$scratch/goodpw", $filePw);
[$rc] = runPower(['status', '10.0.0.5'], $withFile, $scratch);
check('password from the defaults file: started row says pass=defaults-file', $rc === 0
    && strpos($detailOf('started'), 'pass=defaults-file') !== false, $detailOf('started'));
file_put_contents("$scratch/goodpw", $pw);
[$rc] = runPower(['status', '10.0.0.5'], $withFile + ['BMC_PASS' => $pw], $scratch);
check('password set in the environment: started row says pass=not-defaults-file', $rc === 0
    && strpos($detailOf('started'), 'pass=not-defaults-file') !== false, $detailOf('started'));
[$rc] = runPower(['status', '10.0.0.5'], $withFile, $scratch);
check('defaults-file password refused: auth_failed row names the source and the users tried', $rc === 2
    && strpos($detailOf('auth_failed'), 'pass=defaults-file') !== false && strpos($detailOf('auth_failed'), 'users=admin,root') !== false,
    $detailOf('auth_failed'));
[$rc] = runPower(['status', '10.0.0.5'], $withFile + ['BMC_PASS' => 'x2', 'BMC_PASS_PREVIOUS' => 'y2'], $scratch);
check('both refused: auth_failed row says pass=not-defaults-file+previous', $rc === 2
    && strpos($detailOf('auth_failed'), 'pass=not-defaults-file+previous') !== false, $detailOf('auth_failed'));
file_put_contents("$scratch/goodpw", $old);
[$rc] = runPower(['status', '10.0.0.5'], $withFile + ['BMC_PASS' => $pw, 'BMC_PASS_PREVIOUS' => $old], $scratch);
check('previous password used: started row says pass=previous', $rc === 0
    && strpos($detailOf('started'), 'pass=previous') !== false, $detailOf('started'));
$alog = (string) @file_get_contents("$scratch/log/bmc-actions/" . gmdate('Ymd') . '.jsonl');
$leaks = array_filter([$filePw, $pw, $old, hash('sha256', $filePw), hash('sha256', $pw), substr(hash('sha256', $filePw), 0, 8)],
    function ($s) use ($alog) { return strpos($alog, $s) !== false; });
check('no password or password hash in the audit log', $alog !== '' && $leaks === [], implode(',', $leaks));
@unlink("$scratch/goodpw");
exec('rm -rf -- ' . escapeshellarg($scratch));
echo "$count checks, $fails failed\n";
exit($fails === 0 ? 0 : 1);
