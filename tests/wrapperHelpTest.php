<?php
/**
 * Every command wrapper answers a sole --help with its header comment and exit 0, without logging in or
 * reading a password; any other argument list still reaches the tool.
 * Run: php tests/wrapperHelpTest.php   (needs no BMC)
 */
$root = dirname(__DIR__);
$fails = 0;
$count = 0;
function check(string $name, bool $ok, string $why = ''): void
{
    global $fails, $count;
    $count++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $why === '' ? '' : "  -- $why") . "\n";
    $fails += $ok ? 0 : 1;
}
function runWrapper(string $path, array $args): array
{
    $env = ['PATH' => (string) getenv('PATH'), 'HOME' => sys_get_temp_dir(), 'BMC_DEFAULTS_FILE' => '/nonexistent'];
    $p = proc_open(array_merge(['bash', $path], $args), [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes, null, $env);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    return [proc_close($p), $out];
}

foreach (['enterbios', 'flashbios', 'getscreen', 'idrac6', 'power', 'sendkeys'] as $name) {
    $lines = file("$root/$name", FILE_IGNORE_NEW_LINES);
    $first = trim(substr((string) $lines[1], 1));
    [$rc, $out] = runWrapper("$root/$name", ['--help']);
    check("$name --help: exit 0 and the header comment", $rc === 0 && $first !== '' && strpos($out, $first) !== false
        && strpos($out, 'BMC_PASS must be set') === false, "rc=$rc $out");
    [$rc, $out] = runWrapper("$root/$name", ['--help', 'extra']);
    check("$name --help with more arguments goes to the tool", strpos($out, $first) === false || $rc !== 0, "rc=$rc $out");
}
echo "$count checks, $fails failed\n";
exit($fails === 0 ? 0 : 1);
