<?php
declare(strict_types=1);

/* Offerwall Everflow links: credited to 1071 only, no publisher links or maps,
   cards without a link hidden, and sub10 = <affid>_<partner name>.

   Never touches the real Everflow API: a fake key, a pre-seeded cache in a
   temp folder, and a local stub server (php -S) standing in for the
   affiliate endpoint.

   php tools/test-offerwall-everflow.php */

$root = dirname(__DIR__);
require_once $root . '/includes/everflow.php';

$logged = [];
function app_log(string $level, string $channel, string $message, array $context = []): void
{
    $GLOBALS['logged'][] = [$message, $context];
}

$check = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};

$tmp = sys_get_temp_dir() . '/offerwall-ef-test-' . bin2hex(random_bytes(4));
mkdir($tmp . '/cache', 0775, true);
$dead = 'http://127.0.0.1:9/';     // nothing listens: any API call fails fast
$ef = [
    'api_key' => 'fake-test-key',
    'api_endpoint' => $dead,
    'affiliate_api_endpoint' => $dead,
    'api_timeout' => 2,
    'link_cache_dir' => $tmp . '/cache',
    'domain' => 'www.f0cg2trk.com',
];
$offers = require $root . '/includes/offerwall-campaigns.php';
$all = array_merge($offers['campaigns'], $offers['student_campaigns']);

// ---- No publisher links or maps left in the source (parked offers included) ----
$check(OFFERWALL_EF_AFFILIATE_ID === '1071', 'Offerwall must credit affiliate 1071');
foreach (['offerwall.php', 'config.php', 'includes/everflow.php', 'includes/routing.php',
          'includes/offerwall-campaigns.php', 'assets/js/offerwall.js'] as $file) {
    $src = (string) file_get_contents("$root/$file");
    foreach (['partner_click_subs', 'ctaLinks', 'unmapped affid', 'unmapped partner'] as $word) {
        $check(stripos($src, $word) === false, "$file still mentions $word");
    }
    preg_match_all('#f0cg2trk\.com/([A-Za-z0-9]+)/[A-Za-z0-9]+#', $src, $m);
    foreach ($m[1] as $code) {
        $check($code === '2PLFG38', "$file has an Everflow link for another affiliate ($code)");
    }
}
foreach ($all as $offer) {
    $link = (string) ($offer['cta_link'] ?? '');
    $check(!str_contains($link, 'f0cg2trk.com') || str_starts_with($link, 'https://www.f0cg2trk.com/2PLFG38/'),
        $offer['id'] . ': fallback must be 1071 (2PLFG38) or not Everflow');
}

// ---- Links generated for 1071 only (pre-seeded cache; no API) ----
$seeded = [];
foreach ($all as $offer) {
    if (isset($offer['ef_offer_id'])) {
        $seeded[$offer['id']] = "https://www.f0cg2trk.com/TEST1071/{$offer['ef_offer_id']}/";
        file_put_contents("$tmp/cache/link-{$offer['ef_offer_id']}-1071.json",
            json_encode(['ts' => time(), 'url' => $seeded[$offer['id']]], JSON_UNESCAPED_SLASHES));
    }
}
$check($seeded !== [], 'Expected Everflow offers on the wall');
foreach (everflow_offerwall_links($all, $ef) as $offer) {
    if (isset($seeded[$offer['id']])) {
        $check($offer['cta_link'] === $seeded[$offer['id']], $offer['id'] . ': not the 1071 link');
    }
}
$check(count(glob("$tmp/cache/link-*.json")) === count($seeded), 'Only 1071 links may be requested or cached');

// ---- Card link = 1071 link, else own fallback; neither -> hidden ----
$cards = everflow_offerwall_links([
    ['id' => 'ef_fallback', 'ef_offer_id' => 999901, 'cta_link' => 'https://www.f0cg2trk.com/2PLFG38/FALLBK/'],
    ['id' => 'ef_none', 'ef_offer_id' => 999902, 'cta_link' => ''],
    ['id' => 'ef_missing', 'ef_offer_id' => 999903],
    ['id' => 'plain', 'cta_link' => 'https://example.com/'],
    ['id' => 'plain_none', 'cta_link' => '  '],
], $ef);
$check(array_column($cards, 'cta_link', 'id') === [
    'ef_fallback' => 'https://www.f0cg2trk.com/2PLFG38/FALLBK/',
    'plain' => 'https://example.com/',
], 'API failure keeps the fallback; a card with neither link is hidden');
$check(is_file("$tmp/cache/link-999901-1071.json") && !is_file("$tmp/cache/link-999901-705.json"), 'Failure cached under 1071');

// ---- Name formatting ----
foreach ([
    'Green Bamboo' => 'Green_Bamboo',
    'web IT' => 'web_IT',
    'web IT d.o.o.' => 'web_IT_d_o_o',
    'Strat Media - SOCIAL' => 'Strat_Media_SOCIAL',
    '  --Spooky   Marketing!! ' => 'Spooky_Marketing',
    'FMG Internal - PigeonFi' => 'FMG_Internal_PigeonFi',
    '3K Marketing' => '3K_Marketing',
    '!!!' => '',
    str_repeat('a', 59) . ' bc' => str_repeat('a', 59),    // cap lands on "_": trimmed
    str_repeat('ab', 50) => str_repeat('ab', 30),
] as $in => $want) {
    $check(everflow_sub10_name((string) $in) === $want, "Name '$in' -> '" . everflow_sub10_name((string) $in) . "', want '$want'");
}

// ---- affid validation (no lookup for a rejected affid) ----
file_put_contents("$tmp/cache/affiliate-705.json", json_encode(['ts' => time(), 'name' => 'Green_Bamboo']));
foreach (['', '0', '000', '{affid}', '%7Baffid%7D', '-5', '7.5', ' 705', "705\n", '705 ', '1234567890', 'abc'] as $bad) {
    $check(everflow_offerwall_sub10($bad, $ef) === null, 'Rejected affid ' . json_encode($bad));
}
$check(everflow_offerwall_sub10(null, $ef) === null, 'Null affid');
$check(everflow_offerwall_sub10('705', $ef) === '705_Green_Bamboo', 'Cached name');
$check(everflow_offerwall_sub10('0705', $ef) === '705_Green_Bamboo', 'Leading zeros normalised');
$check(count(glob("$tmp/cache/affiliate-*.json")) === 1, 'Rejected affids must not be looked up or cached');

// ---- affid-only fallback: no key, failed lookup, cached failure ----
$check(everflow_offerwall_sub10('705', ['api_key' => ''] + $ef) === '705', 'No API key -> affid only');
$logged = [];
$check(everflow_offerwall_sub10('123456789', $ef) === '123456789', 'Failed lookup -> affid only');
$failure = json_decode((string) file_get_contents("$tmp/cache/affiliate-123456789.json"), true);
$check(isset($failure['ts']) && !isset($failure['name']), 'Failure cached without a name');
$check(count($logged) === 1 && $logged[0][0] === 'affiliate_name_failed'
    && array_keys($logged[0][1]) === ['affid', 'status'] && $logged[0][1]['affid'] === '123456789',
    'Failure logs affid and HTTP status only');
$logged = [];
$check(everflow_offerwall_sub10('123456789', $ef) === '123456789' && $logged === [], 'Cached failure: no second call');
file_put_contents("$tmp/cache/affiliate-123456789.json", json_encode(['ts' => time() - 301]));
everflow_offerwall_sub10('123456789', $ef);
$check(count($logged) === 1, 'Failure expires after 5 minutes');
file_put_contents("$tmp/cache/affiliate-705.json", json_encode(['ts' => time() - 86401, 'name' => 'Old_Name']));
$check(everflow_offerwall_sub10('705', $ef) === '705', 'Name expires after 24 hours (then re-fetched)');

// ---- Lookup against a local stub of the affiliate endpoint ----
file_put_contents("$tmp/stub.php", <<<'PHP'
<?php
header('Content-Type: application/json');
if (($_SERVER['HTTP_X_EFLOW_API_KEY'] ?? '') !== 'fake-test-key') { http_response_code(401); echo '{}'; return; }
$id = basename(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$names = ['705' => 'Green Bamboo', '416' => 'web IT', '9' => '!!!'];
if (!isset($names[$id])) { http_response_code(404); echo '{"error":"not found"}'; return; }
echo json_encode(['network_affiliate_id' => (int) $id, 'name' => $names[$id]]);
PHP);
$port = 18000 + random_int(0, 999);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$tmp/stub.php"], [1 => ['file', "$tmp/server.log", 'a'], 2 => ['file', "$tmp/server.log", 'a']], $pipes);
try {
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
        usleep(100000);
    }
    $stub = ['affiliate_api_endpoint' => "http://127.0.0.1:$port/v1/networks/affiliates/"] + $ef;
    array_map('unlink', glob("$tmp/cache/affiliate-*.json"));
    $check(everflow_offerwall_sub10('705', $stub) === '705_Green_Bamboo', 'Stub lookup 705');
    $check(everflow_offerwall_sub10('416', $stub) === '416_web_IT', 'Stub lookup 416');
    $check(json_decode((string) file_get_contents("$tmp/cache/affiliate-705.json"), true)['name'] === 'Green_Bamboo', 'Name cached');
    $logged = [];
    $check(everflow_offerwall_sub10('9', $stub) === '9', 'Name that formats to nothing -> affid only');
    $check(everflow_offerwall_sub10('404', $stub) === '404', '404 -> affid only');
    $check($logged[1][1] === ['affid' => '404', 'status' => 404], 'Logs the HTTP status');
    $check(everflow_offerwall_sub10('705', ['api_key' => 'wrong-key'] + $stub) === '705_Green_Bamboo', 'Served from cache, not re-fetched');
    array_map('unlink', glob("$tmp/cache/affiliate-*.json"));
    $check(everflow_offerwall_sub10('705', ['api_key' => 'wrong-key'] + $stub) === '705', 'Rejected key -> affid only');
} finally {
    proc_terminate($server);
    proc_close($server);
}

// ---- Full page render: 1071 links, sub10 data, no partner ids ----
file_put_contents("$tmp/cache/affiliate-705.json", json_encode(['ts' => time(), 'name' => 'Green_Bamboo']));
$render = static function (array $get) use ($root, $tmp, $dead): string {
    $env = getenv() + [];
    $env['EVERFLOW_API_KEY'] = 'fake-test-key';
    $env['EVERFLOW_API_ENDPOINT'] = $dead;
    $env['EVERFLOW_AFFILIATE_API_ENDPOINT'] = $dead;
    $env['EVERFLOW_LINK_CACHE_DIR'] = "$tmp/cache";
    $env['TEST_GET'] = json_encode($get);
    $code = '$_GET = json_decode(getenv("TEST_GET"), true); chdir(' . var_export($root, true) . '); include "offerwall.php";';
    $proc = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    proc_close($proc);
    if (trim($err) !== '') {
        throw new RuntimeException("offerwall.php stderr: $err");
    }
    return (string) $out;
};
$data = static function (string $html): array {
    $check = preg_match('#<script type="application/json" id="offerwall-tracking">(.*?)</script>#', $html, $m);
    return $check ? json_decode($m[1], true) : ['missing' => true];
};
$hrefs = static function (string $html): array {
    preg_match_all('#<a class="offer-button"\s+href="([^"]*)"#', $html, $m);
    return array_map(static fn(string $h): string => html_entity_decode($h, ENT_QUOTES), $m[1]);
};

$html = $render(['affid' => '705', 'oid' => '1072', 'ef_transaction_id' => 'click1', 'sub1' => 'partner1', 'sub2' => 'partner2']);
$check($data($html) === ['sub10' => '705_Green_Bamboo', 'domain' => 'www.f0cg2trk.com'], 'Page sub10 data: ' . json_encode($data($html)));
$links = $hrefs($html);
$enabled = array_filter($offers['campaigns'], static fn(array $c): bool => ($c['enabled'] ?? true) !== false);
$check(count($links) === count($enabled), 'Every enabled card renders');
foreach ($links as $href) {
    $check(str_starts_with($href, 'https://www.f0cg2trk.com/TEST1071/'), "Card not on the 1071 link: $href");
    $check(!str_contains($href, 'partner1') && !str_contains($href, 'partner2'), "Partner click id copied: $href");
    $check(str_contains($href, 'sub7=click1&sub8=1585&sub9=1072_jg_bid_on_calls_cpl'), "sub7-9 unchanged: $href");
    $check(!str_contains($href, 'sub10'), 'sub10 is set on click, not server-side');
}
$check(glob("$tmp/cache/link-*-705.json") === [], 'No link generated for the visitor\'s affid');
$check(!str_contains($html, 'fake-test-key'), 'API key must never reach the page');

$check($data($render(['affid' => '{affid}']))['sub10'] === null, 'Unfilled macro -> no sub10');
$check($data($render([]))['sub10'] === null, 'No affid -> no sub10');
$check($data($render(['affid' => '123456789']))['sub10'] === '123456789', 'Unknown name -> affid only');

array_map('unlink', array_merge(glob("$tmp/cache/*"), glob("$tmp/*.*")));
@rmdir("$tmp/cache");
@rmdir($tmp);
echo "Offerwall Everflow checks passed: 1071 links, no publisher links, sub10 lookup.\n";
