<?php

/**
 * Checks that an export leaves nothing behind in the temp folder, however it ends.
 *
 * Needs no test framework and no account: a local server plays the export service.
 *
 *     php tests/cleanup.php
 */

// The server that plays the website and the export service
if (PHP_SAPI === 'cli-server') {
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if ($path === '/ok/api/export') {
        $zip = new ZipArchive();
        $zip->open($_FILES['fileToExport']['tmp_name']);
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        }
        echo json_encode($files);
    } elseif ($path === '/error/api/export') {
        http_response_code(500);
        echo 'service is down';
    } elseif ($path === '/slow/api/export') {
        sleep(3);
    } elseif ($path === '/a/logo.png' || $path === '/b/logo.png' || $path === '/style.css') {
        echo $path === '/style.css' ? 'body{background:url(b/logo.png)}' : "image $path";
    } elseif ($path !== '/empty') {
        http_response_code(404);
    }
    return;
}

// One export in its own process, because a scenario can end that process
if (($argv[1] ?? '') === 'export') {
    [, , $scenario, $host] = $argv;
    require (getenv('CLIENT_SRC') ?: __DIR__ . '/../src') . '/Service.php';

    class StoppingExporter extends chromeheadlessio\Exporter
    {
        protected function fetchAsset($url)
        {
            if (getenv('STOP_WITH') === 'exit') {
                exit(0);
            }
            ini_set('memory_limit', '8M');
            return str_repeat('x', 64 * 1024 * 1024);
        }
    }

    $service = in_array($scenario, ['exit', 'fatal'], true) ? new StoppingExporter() : new chromeheadlessio\Exporter();
    $service->settings = [
        'baseUrl' => $host,
        'html' => '<link href="/style.css"><img src="/a/logo.png"><img src="/b/logo.png"><img src="/missing.png">'
            . '<img src="/missing.png"><style>a{fill:url(#gradient)}</style>',
        'serviceHost' => $scenario === 'unreachable' ? 'http://127.0.0.1:1' : "$host/$scenario",
        'requestTimeout' => 1,
    ];
    if ($scenario === 'empty') {
        $service->settings['html'] = '';
        $service->settings['url'] = "$host/empty";
    }
    try {
        echo $service->cloudRequest();
        fwrite(STDERR, PHP_EOL . json_encode($service->getFailedAssets()));
    } catch (Exception $e) {
        echo 'exception: ' . $e->getMessage();
    }
    exit(0);
}

$failures = 0;
$check = function (string $label, bool $ok) use (&$failures) {
    echo($ok ? '  ok    ' : '  FAIL  ') . $label . PHP_EOL;
    $failures += $ok ? 0 : 1;
};

$port = random_int(20000, 40000);
$host = "http://127.0.0.1:$port";
$log = ['file', '/dev/null', 'w'];
$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:$port", __FILE__],
    [1 => $log, 2 => $log],
    $pipes,
    null,
    ['PHP_CLI_SERVER_WORKERS' => '4'] + getenv()
);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}

foreach (['ok', 'error', 'slow', 'unreachable', 'empty', 'exit', 'fatal'] as $scenario) {
    echo $scenario . PHP_EOL;

    // Files of others: another running export and something unrelated
    $temp = sys_get_temp_dir() . '/cleanup-test-' . bin2hex(random_bytes(6));
    $others = ["$temp/chromeheadlessio_other/export.html", "$temp/other.zip"];
    mkdir(dirname($others[0]), 0700, true);
    array_map('touch', $others);

    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', __FILE__, 'export', $scenario, $host],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        ['TMPDIR' => $temp, 'STOP_WITH' => $scenario] + getenv()
    );
    $output = (string) stream_get_contents($pipes[1]);
    $errors = explode(PHP_EOL, (string) stream_get_contents($pipes[2]));
    $failed = json_decode((string) end($errors), true);
    proc_close($process);

    $left = array_values(array_diff(scandir($temp), ['.', '..', 'chromeheadlessio_other', 'other.zip']));
    $check('no folder or zip left' . ($left ? ': ' . implode(', ', $left) : ''), $left === []);
    $check('files of others untouched', is_file($others[0]) && is_file($others[1]));

    if ($scenario === 'ok') {
        $sent = json_decode($output, true) ?: [];
        $check('zip was complete: html, stylesheet and both images named logo.png', count($sent) === 4
            && isset($sent['export.html'])
            && in_array('image /a/logo.png', $sent, true)
            && in_array('image /b/logo.png', $sent, true));
        $check('every reference to an asset points to a file in the zip', preg_match_all(
            "~(?:src|href)='([^']+)'~",
            $sent['export.html'] ?? '',
            $refs
        ) === 5 && count(array_diff(array_unique($refs[1]), array_keys($sent))) === 1);
        $check('missing image reported once', $failed === ["$host/missing.png" => 'HTTP 404']);
        $check('missing image logged', strpos($errors[0], "1 asset(s) missing in export: $host/missing.png") !== false);
    } elseif (in_array($scenario, ['exit', 'fatal'], true)) {
        $check('process stopped halfway', $output === '');
    } else {
        $check('caller gets an exception', strpos($output, 'exception: ') === 0);
    }

    array_map('unlink', array_filter($others, 'is_file'));
    @rmdir(dirname($others[0]));
    @rmdir($temp);
}

proc_terminate($server);
echo $failures ? "$failures check(s) failed" . PHP_EOL : 'All checks passed' . PHP_EOL;
exit($failures ? 1 : 0);
