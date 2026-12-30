<?php
declare(strict_types=1);

/**
 * Offerwall link generation against a local mock of Everflow's API
 * (tools/mock-everflow-api.php on 127.0.0.1): request shape, sanitized failure
 * codes, and how a refused primary resolves the card. No external call is
 * made and no tracking link is visited.
 *
 *   php tools/test-everflow-link-errors.php
 */

$root = dirname(__DIR__);
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    $checks++;
    if (!$ok) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
};

$logged = [];
function app_log(string $level, string $channel, string $event, array $ctx = []): void
{
    $GLOBALS['logged'][] = compact('level', 'channel', 'event', 'ctx');
}
require $root . '/includes/everflow.php';

$tmp = sys_get_temp_dir() . '/jg-ef-errors-' . bin2hex(random_bytes(4));
mkdir("$tmp/cache", 0775, true);
$reqLog = "$tmp/requests.jsonl";

// Start the mock on a free loopback port.
$probe = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);
$env = getenv() + ['MOCK_EF_LOG' => $reqLog];
$env['MOCK_EF_LOG'] = $reqLog;
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", $root . '/tools/mock-everflow-api.php'],
    [1 => ['file', "$tmp/server.out", 'a'], 2 => ['file', "$tmp/server.out", 'a']], $pipes, null, $env);
$deadline = microtime(true) + 5;
while (!@fsockopen('127.0.0.1', $port) && microtime(true) < $deadline) {
    usleep(50000);
}
$base = "http://127.0.0.1:$port";

try {
    $cfgFor = static fn(string $path, string $cacheDir = ''): array => [
        'api_key' => 'mock-key-not-real', 'api_endpoint' => $base . $path,
        'api_timeout' => 1, 'link_cache_dir' => $cacheDir,
    ];

    // ---- Request shape: what Everflow's tracking-link endpoint expects ----
    $r = everflow_tracking_link_result(140, '1071', $cfgFor('/ok'));
    $req = json_decode((string) file(($reqLog))[0], true);
    $check($req['method'] === 'POST' && str_starts_with($req['content_type'], 'application/json') && $req['key_present'] === true,
        'POST, JSON, key in X-Eflow-API-Key header: ' . json_encode($req));
    $check($req['body'] === ['network_offer_id' => 140, 'network_affiliate_id' => 1071, 'is_redirect_link' => true],
        'Body: integer ids, redirect link, nothing else: ' . json_encode($req['body']));
    $check($r['url'] === 'https://www.f0cg2trk.com/MOCK1071/MOCKOFFER/' && $r['failure'] === '', 'Success returns the provider url');

    // ---- Failure codes: sanitized, nonpersonal, body never logged ----
    $cases = [
        '/not-approved' => 'http_400_affiliate_not_approved',
        '/bad-request'  => 'http_400',
        '/server-error' => 'http_500',
        '/malformed'    => 'invalid_response',
        '/http-url'     => 'invalid_response',
        '/slow'         => 'timeout',
        '/missing'      => 'http_404',
    ];
    foreach ($cases as $path => $want) {
        $logged = [];
        $res = everflow_tracking_link_result(140, '1071', $cfgFor($path));
        if ($path === '/slow') {
            sleep(3);   // the single-threaded mock is still answering it
        }
        $check($res['url'] === null && $res['failure'] === $want, "$path -> $want (got {$res['failure']})");
        $entry = $logged[0] ?? [];
        $check(($entry['event'] ?? '') === 'tracking_link_failed' && ($entry['ctx']['failure'] ?? '') === $want, "$path logged with its code");
        $flat = json_encode($logged);
        foreach (['can\'t run', 'jane@example.com', 'exploded', 'mock-key-not-real', 'MOCKOFFER'] as $leak) {
            $check(!str_contains($flat, $leak), "$path: log carries no body text, key or url ($leak)");
        }
    }
    $check(everflow_tracking_link_result(140, '1071', ['api_key' => '']) === ['url' => null, 'failure' => 'no_api_key', 'cached' => false], 'Missing key -> no_api_key, no request');
    $check(everflow_tracking_link_result('14x', '1071', $cfgFor('/ok'))['failure'] === 'invalid_ids', 'Non-numeric offer -> invalid_ids');
    $check(everflow_api_error_code(['error' => 'The affiliate can’t run this offer']) === 'affiliate_not_approved', 'Curly apostrophe recognised');
    $check(everflow_api_error_code(['error' => ['nested']]) === '' && everflow_api_error_code(null) === '', 'Unknown shapes -> no code');

    // ---- Resolution: USA Grants as configured ----
    $offers = require $root . '/includes/offerwall-campaigns.php';
    $usa = array_values(array_filter($offers['campaigns'], static fn($c) => $c['id'] === 'usa_grants'))[0];
    $check($usa['ef_offer_id'] === 140 && everflow_link_is_offerwall_affiliate($usa['cta_link']), 'USA Grants: offer 140, fallback is the 1071 link');
    $lfbc = $offers['campaigns'][0];

    // Refused for 1071: the fallback is that same refused link -> no usable destination.
    $a = everflow_offerwall_annotate([$usa, $lfbc], $cfgFor('/not-approved', "$tmp/cache"));
    $dg = everflow_offerwall_link_diagnostics($a);
    $check($a[0]['cta_link'] === '' && $a[0]['link_source'] === 'none' && $a[0]['link_reason'] === 'affiliate_not_approved'
        && $a[0]['link_failure'] === 'http_400_affiliate_not_approved', 'Refused: no link, reason affiliate_not_approved ' . json_encode(array_intersect_key($a[0], array_flip(['link_source', 'link_reason', 'link_failure']))));
    $check(array_column(everflow_offerwall_renderable($a), 'id') === [] || !in_array('usa_grants', array_column(everflow_offerwall_renderable($a), 'id'), true), 'Refused: USA Grants card not rendered');
    $check(in_array('usa_grants:hidden_affiliate_not_approved', $dg['affected'], true)
        && in_array('usa_grants:http_400_affiliate_not_approved', $dg['failures'], true), 'Refused: affected + failure codes ' . json_encode($dg));
    $check($dg['candidates'] === $dg['usable'] + $dg['unusable'] && $dg['hidden'] <= $dg['unusable']
        && $dg['rendered'] === $dg['usable'] + $dg['unusable'] - $dg['hidden'], 'Counts reconcile from one resolved list ' . json_encode($dg));
    // The refusal is cached for link_failure_ttl only, so approval in Everflow brings it back.
    $cached = json_decode((string) file_get_contents("$tmp/cache/link-140-1071.json"), true);
    $check(($cached['failure'] ?? '') === 'http_400_affiliate_not_approved' && !isset($cached['url']), 'Refusal cached as a failure, not a link');
    unlink("$tmp/cache/link-140-1071.json");
    $a = everflow_offerwall_annotate([$usa], $cfgFor('/ok', "$tmp/cache"));
    $check($a[0]['link_source'] === 'everflow_generated' && $a[0]['destination_offer_id'] === '140'
        && everflow_offerwall_link_diagnostics($a)['affected'] === [], 'Once approved: generated primary, destination 140, no diagnostics');

    // Other failures keep the approved configured fallback (regional/transient
    // errors are not proof the link is broken), with the code reported.
    foreach (['/bad-request' => 'http_400', '/server-error' => 'http_500', '/malformed' => 'invalid_response', '/slow' => 'timeout'] as $path => $code) {
        @unlink("$tmp/cache/link-140-1071.json");
        $a = everflow_offerwall_annotate([$usa], $cfgFor($path, "$tmp/cache"));
        if ($path === '/slow') {
            sleep(3);
        }
        $dg = everflow_offerwall_link_diagnostics($a);
        $check($a[0]['link_source'] === 'configured_fallback' && $a[0]['cta_link'] === $usa['cta_link'] && $a[0]['destination_offer_id'] === ''
            && $dg['usable'] === 1 && $dg['unusable'] === 0 && $dg['affected'] === ['usa_grants:fallback_generation_failed']
            && $dg['failures'] === ["usa_grants:$code"], "$path: configured fallback kept, reported " . json_encode($dg));
    }

    // A refusal with a fallback that is NOT the 1071 link keeps that configured fallback.
    @unlink("$tmp/cache/link-140-1071.json");
    $other = ['cta_link' => 'https://www.f0cg2trk.com/OTHERAFF/7XDN21/'] + $usa;
    $a = everflow_offerwall_annotate([$other], $cfgFor('/not-approved', "$tmp/cache"));
    $check($a[0]['link_source'] === 'configured_fallback' && $a[0]['link_reason'] === 'generation_failed', 'Refusal does not touch a different configured link');

    // Neither usable, shown-unavailable variant counts as unusable and rendered.
    @unlink("$tmp/cache/link-140-1071.json");
    $a = everflow_offerwall_annotate([['show_without_link' => true] + $usa], $cfgFor('/not-approved', "$tmp/cache"));
    $dg = everflow_offerwall_link_diagnostics($a);
    $check($dg['rendered'] === 1 && $dg['unusable'] === 1 && $dg['hidden'] === 0 && $dg['affected'] === ['usa_grants:unusable_affiliate_not_approved'], 'show_without_link: unavailable card ' . json_encode($dg));
} finally {
    proc_terminate($server);
    proc_close($server);
    array_map('unlink', glob("$tmp/cache/*") ?: []);
    @rmdir("$tmp/cache");
    @unlink($reqLog);
    @unlink("$tmp/server.out");
    @rmdir($tmp);
}

echo "Everflow link error checks passed: $checks checks.\n";
