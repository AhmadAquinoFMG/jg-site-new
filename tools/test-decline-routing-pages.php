<?php
declare(strict_types=1);

/* thank-you.php and offerwall.php rendered end to end with a mocked submission:
   routing state seeded into a throwaway session (or carried as a signed token),
   no database (DB points at a closed port; buyer lookups fail closed), no
   Everflow API (a fake key with a pre-seeded link cache and a dead endpoint). No lead is submitted, nothing leaves the
   machine.

   php tools/test-decline-routing-pages.php             every section
   php tools/test-decline-routing-pages.php <section>   one of: campaign, tiers,
       state, staging, links. Each uses its own temp folder, so all five can run
       at the same time. */

$root = dirname(__DIR__);
$sections = ['campaign', 'tiers', 'state', 'staging', 'links'];
$only = $argv[1] ?? null;
if ($only !== null && !in_array($only, $sections, true)) {
    fwrite(STDERR, 'Unknown section; use one of: ' . implode(', ', $sections) . "\n");
    exit(2);
}
$runs = static fn(string $section): bool => $only === null || $only === $section;
require_once $root . '/includes/routing-state.php';

$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    $checks++;
    if (!$ok) {
        throw new RuntimeException($message);
    }
};

$tmp = sys_get_temp_dir() . '/decline-routing-test-' . bin2hex(random_bytes(4));
mkdir($tmp . '/sess', 0775, true);
mkdir($tmp . '/cache', 0775, true);
$dead = 'http://127.0.0.1:9/';
$KEY = 'page-test-signing-key';

$baseCfg = require $root . '/config.php';
$cfg = $baseCfg;
$cfg['offer_analytics']['routing_state_key'] = $KEY;
$ef = $cfg['everflow'];
$firstParty = '989';   // any affid: this site has one offer
$cfg['offer_analytics']['production_hosts'] = ['ppc.example.com'];

/** Render a page in a child PHP process. */
$render = static function (string $page, array $get, array $session = [], array $opt = []) use ($root, $tmp, $dead, $KEY): string {
    $env = getenv() + [];
    $env['APP_ENV'] = $opt['app_env'] ?? 'production';
    $env['DB_HOST'] = '127.0.0.1';
    $env['DB_PORT'] = '9';
    // Always a fake key: an empty value would let .env's real key win (env()).
    // Every Everflow endpoint points at a closed port, so nothing leaves the machine.
    $env['EVERFLOW_API_KEY'] = $opt['ef_key'] ?? 'fake-no-network-key';
    $env['EVERFLOW_API_ENDPOINT'] = $dead;
    $env['EVERFLOW_AFFILIATE_API_ENDPOINT'] = $dead;
    $env['EVERFLOW_LINK_CACHE_DIR'] = $tmp . '/cache';
    $env['OFFER_ANALYTICS_PRODUCTION_HOSTS'] = 'ppc.example.com';
    $env['ROUTING_STATE_KEY'] = $opt['key'] ?? $KEY;
    $env['LOG_DIR'] = $tmp . '/logs';
    $env['TEST_GET'] = json_encode($get);
    $env['TEST_SESSION'] = json_encode($session);
    $env['TEST_SESS_DIR'] = $tmp . '/sess';
    $env['TEST_HOST'] = $opt['host'] ?? 'ppc.example.com';
    $env['TEST_PAGE'] = $page;
    $code = <<<'PHP'
session_save_path(getenv("TEST_SESS_DIR"));
session_id("t" . bin2hex(random_bytes(8)));
session_start();
$_SESSION = json_decode(getenv("TEST_SESSION"), true);
session_write_close();
$_GET = json_decode(getenv("TEST_GET"), true);
$_SERVER["HTTP_HOST"] = getenv("TEST_HOST");
$_SERVER["REQUEST_METHOD"] = "GET";
$_SERVER["HTTP_USER_AGENT"] = "Mozilla/5.0 test-harness";
include getenv("TEST_PAGE");
PHP;
    // thank-you.php needs mbstring (mb_substr); load it if a plain child PHP lacks it.
    static $mb = null;
    $mb ??= trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r "echo extension_loaded(\'mbstring\') ? 1 : 0;"')) === '1'
        ? [] : ['-d', 'extension=mbstring'];
    $proc = proc_open(array_merge([PHP_BINARY], $mb, ['-d', 'display_errors=stderr', '-d', 'error_reporting=E_ALL', '-r', $code]),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    proc_close($proc);
    if (trim($err) !== '') {
        throw new RuntimeException("$page stderr: $err");
    }
    return (string) $out;
};

$json = static function (string $html, string $id): array {
    if (!preg_match('#<script type="application/json" id="' . preg_quote($id, '#') . '">(.*?)</script>#s', $html, $m)) {
        return ['__missing' => true];
    }
    return json_decode($m[1], true) ?? ['__bad' => true];
};
$cards = static function (string $html): array {
    preg_match_all('#<article class="offer-card[^"]*"(.*?)>#s', $html, $m);
    $out = [];
    foreach ($m[1] as $attrs) {
        preg_match_all('#data-([a-z-]+)="([^"]*)"#', $attrs, $a);
        $row = array_combine($a[1], array_map(static fn($v) => html_entity_decode($v, ENT_QUOTES), $a[2]));
        $out[$row['offer-id']] = $row;
    }
    return $out;
};
$hrefs = static function (string $html): array {
    preg_match_all('#data-offer-id="([^"]+)".*?<a class="offer-button"\s+href="([^"]*)"#s', $html, $m);
    return array_combine($m[1], array_map(static fn($h) => html_entity_decode($h, ENT_QUOTES), $m[2]));
};

/** A mocked submission: the state submit.php would store, and the URLs it would build. */
$submission = static function (string $tier, array $attr, bool $test = false, ?int $savings = null, int $leadId = 501, ?int $iat = null) use ($cfg): array {
    $routing = [
        'tier' => $tier,
        'decline_offer' => $tier === 'decline',
        'student_offer' => false,
        'student_debt' => null,
    ];
    $row = $attr + ['first_name' => 'Jane', 'email' => 'jane@example.com', 'phone' => '+15555550100', 'dob' => '1980-01-01'];
    $state = routing_state_build($leadId, $routing, $row, $test, $cfg, $iat ?? time(), $savings);
    $redirectRow = $row + ['lead_id' => $leadId, 'routing_tier' => $tier, 'decline_offer' => $routing['decline_offer'] ? '1' : null];
    require_once dirname(__DIR__) . '/includes/redirect.php';
    $ty = routing_state_url(redirect_build_url($redirectRow, $cfg['redirect']), $state, $cfg);
    parse_str((string) parse_url($ty, PHP_URL_QUERY), $tyGet);
    $session = [];
    routing_state_store($session, $state);
    return ['state' => $state, 'get' => $tyGet, 'session' => $session];
};

$campaigns = [
    'offer 1072' => ['affid' => '1225', 'oid' => '1072', 'ef_transaction_id' => 'tid1072'],
];
$PII = ['jane@example.com', '5555550100', '1980-01-01', 'Jane'];
$report = [];

$d = $submission('decline', $campaigns['offer 1072']);
require_once $root . '/includes/redirect.php';
require_once $root . '/includes/routing.php';

if ($runs('campaign')) {
foreach ($campaigns as $label => $attr) {
    $sourceId = $attr['oid'];

    // ---- Eligible decline: thank-you renders the manual action + auto-open ----
    $s = $submission('decline', $attr);
    $html = $render('thank-you.php', $s['get'], $s['session']);
    $ctx = $json($html, 'ow-routing');
    $check($ctx['state_status'] === 'session' && $ctx['decline_eligible'] === true, "$label: decline state from session");
    $check($ctx['routing_tier'] === 'decline' && $ctx['source_campaign_id'] === $sourceId && $ctx['source_campaign_status'] === 'verified', "$label: source campaign $sourceId");
    $check($ctx['placement_group'] === 'decline' && $ctx['environment'] === 'production' && $ctx['is_test'] === false, "$label: decline placement, production");
    $check($ctx['scope'] === 'live' && $ctx['test_reason'] === '' && $ctx['decision_placement'] === 'thank_you_page' && $ctx['decision_placement_group'] === 'decline', "$label: live scope, decision grouped decline");
    $check(str_contains($html, 'id="view-offers"') && str_contains($html, 'id="view-offers-here"'), "$label: manual View offers rendered");
    $check(str_contains($html, 'Thank You&mdash;We Received Your Information') && !str_contains($html, 'prequal-savings__amount'), "$label: decline copy, no savings");
    parse_str((string) parse_url($ctx['offerwall_url'], PHP_URL_QUERY), $owGet);
    $check(($owGet['rid'] ?? '') === $s['state']['routing_id'] && isset($owGet['rs']), "$label: offerwall URL carries rid + rs");
    $check(($owGet['affid'] ?? '') === $attr['affid'] && ($owGet['oid'] ?? '') === $attr['oid'], "$label: offerwall URL attribution");
    $ctxJson = (string) json_encode($ctx);
    foreach ($PII as $p) {
        $check(!str_contains($ctxJson, $p), "$label: analytics context must not contain $p");
    }

    // ---- Offerwall from that URL (session): decline group, bound attribution ----
    $ow = $render('offerwall.php', $owGet, $s['session']);
    $octx = $json($ow, 'offerwall-analytics');
    $check($octx['state_status'] === 'session' && $octx['routing_id'] === $s['state']['routing_id'], "$label: offerwall resolves the same state");
    $check($octx['source_campaign_id'] === $sourceId && $octx['placement_group'] === 'decline', "$label: offerwall source + group");
    $wall = $cards($ow);
    $check($wall !== [], "$label: cards rendered");
    foreach ($wall as $id => $card) {
        $check($card['placement-group'] === 'decline', "$label/$id: decline group");
        $check(in_array($card['placement'], ['offerwall_main', 'offerwall_sponsored'], true), "$label/$id: placement {$card['placement']}");
    }
    // Simple Money Options is limited to source offer 1072 by config, and leads the wall.
    $check(array_key_first($wall) === 'simple_money_points', "$label: Simple Money appears first");
    $parent = '1585';
    foreach ($hrefs($ow) as $id => $href) {
        $check(str_contains($href, 'sub7=' . $attr['ef_transaction_id'] . '&sub8=' . $parent), "$label/$id: sub7/sub8 from the bound click: $href");
    }

    // ---- Same wall, signed token only (session lost / other browser) ----
    $ow2 = $render('offerwall.php', $owGet, []);
    $check($json($ow2, 'offerwall-analytics')['state_status'] === 'signed', "$label: signed state on a fresh session");
    $check(array_column($cards($ow2), 'placement-group') !== [] && !in_array('unclassified', array_column($cards($ow2), 'placement-group'), true), "$label: signed state keeps decline group");

    // ---- Tampered URL attribution: the state wins, the conflict is recorded ----
    $tampered = ['affid' => '999', 'ef_transaction_id' => 'forged'] + $owGet;
    $ow3 = $render('offerwall.php', $tampered, $s['session']);
    $check($json($ow3, 'offerwall-analytics')['state_conflicts'] === 'affid,ef_transaction_id', "$label: conflict recorded");
    foreach ($hrefs($ow3) as $id => $href) {
        $check(!str_contains($href, 'forged') && str_contains($href, 'sub7=' . $attr['ef_transaction_id']), "$label/$id: forged click ignored");
    }

    // ---- Test lead: same routing, test scope ----
    $t = $submission('decline', $attr, true);
    $tctx = $json($render('thank-you.php', $t['get'], $t['session']), 'ow-routing');
    $check($tctx['is_test'] === true && $tctx['decline_eligible'] === true, "$label: test lead keeps routing, flagged test");
    $check($tctx['scope'] === 'test' && $tctx['test_reason'] === 'test_lead', "$label: test lead -> test scope, reason test_lead");
    parse_str((string) parse_url($tctx['offerwall_url'], PHP_URL_QUERY), $tOwGet);
    $tow = $json($render('offerwall.php', $tOwGet, $t['session']), 'offerwall-analytics');
    $check($tow['scope'] === 'test' && $tow['is_test'] === true && $tow['test_reason'] === 'test_lead', "$label: test lead's offerwall agrees");

    $report[$label] = ['eligible decline' => 'ok', 'offerwall session/signed' => 'ok', 'tamper' => 'ok', 'test lead' => 'ok'];
}
}

if ($runs('tiers')) {
// ---- Qualified: no offerwall, its own savings (never a stale session figure) ----
$q = $submission('qualified', $campaigns['offer 1072'], false, 4000);
$q['session']['prequal_savings'] = 9999;          // stale figure from another lead
$html = $render('thank-you.php', $q['get'], $q['session']);
$ctx = $json($html, 'ow-routing');
$check($ctx['decline_eligible'] === false && $ctx['placement_group'] === 'qualified' && $ctx['placement_reason'] === 'not_decline_eligible', 'Qualified: not eligible, its own group');
$check($ctx['decision_placement'] === 'thank_you_page' && $ctx['decision_placement_group'] === 'qualified', 'Qualified decision on the page placement');
$check(!str_contains($html, 'id="view-offers"') && str_contains($html, 'Congratulations'), 'Qualified: no View offers, qualified copy');
$check(str_contains($html, '$4,000') && !str_contains($html, '9,999'), 'Qualified: savings from its own state');
// Qualified lead opening the wall by hand (the rid is on its thank-you URL):
// rendered, grouped qualified, never decline metrics.
$ow = $render('offerwall.php', ['affid' => '1225', 'oid' => '1072', 'rid' => $q['state']['routing_id']], $q['session']);
$qow = $json($ow, 'offerwall-analytics');
$check(array_unique(array_column($cards($ow), 'placement-group')) === ['qualified'], 'Qualified lead on offerwall: qualified group');
$check($qow['placement_group'] === 'qualified' && $qow['placement_reason'] === 'not_decline_eligible' && $qow['routing_tier'] === 'qualified', 'Qualified wall: reason and tier recorded');

// ---- An ?oid=915 link: the click offer (1072) is the source ----
$mixed = $submission('decline', ['affid' => $firstParty, 'oid' => '915', 'ef_transaction_id' => 'tidmix']);
$mctx = $json($render('thank-you.php', $mixed['get'], $mixed['session']), 'ow-routing');
$check([$mctx['source_campaign_id'], $mctx['source_campaign_status'], $mctx['source_campaign_reason'], $mctx['source_campaign_claimed']]
    === ['1072', 'derived', 'oid_not_click_offer', '915'], 'Mixed link: thank-you reports 1072, claim 915 kept: ' . json_encode($mctx));
parse_str((string) parse_url($mctx['offerwall_url'], PHP_URL_QUERY), $mOwGet);
foreach ([[$mixed['session'], 'session'], [[], 'signed']] as [$sess, $how]) {
    $mow = $render('offerwall.php', $mOwGet, $sess);
    $m = $json($mow, 'offerwall-analytics');
    $check($m['state_status'] === $how && $m['source_campaign_id'] === '1072' && $m['source_campaign_claimed'] === '915' && $m['placement_group'] === 'decline', "Mixed link ($how): offerwall agrees on 1072, decline");
    foreach ($hrefs($mow) as $id => $href) {
        $check(str_contains($href, 'sub9=1072_'), "Mixed link ($how) $id: partner sub9 names 1072 too");
    }
}

// ---- URL claims alone decide nothing ----
$forgedGet = ['route' => 'decline', 'decline' => '1', 'lead_id' => '501', 'affid' => '1225', 'oid' => '1072'];
$html = $render('thank-you.php', $forgedGet, ['prequal_savings' => 5000]);
$ctx = $json($html, 'ow-routing');
$check($ctx['state_status'] === 'missing' && $ctx['decline_eligible'] === false && !str_contains($html, 'id="view-offers"'), '?decline=1 without state: no offerwall');
$html = $render('thank-you.php', ['route' => 'qualified', 'lead_id' => '501'], ['prequal_savings' => 5000]);
$check(!str_contains($html, 'Congratulations') && !str_contains($html, '5,000'), '?route=qualified without state: neutral copy, no stale savings');
$html = $render('thank-you.php', [], []);
$check($json($html, 'ow-routing')['routing_tier'] === 'unknown', 'Direct visit: unknown tier');

// ---- Ineligible tiers ----
foreach (['unverified', 'student', 'bot'] as $tier) {
    $x = $submission($tier, $campaigns['offer 1072']);
    $html = $render('thank-you.php', $x['get'], $x['session']);
    $c = $json($html, 'ow-routing');
    $check($c['routing_tier'] === $tier && $c['decline_eligible'] === false && !str_contains($html, 'id="view-offers"'), "$tier: no offerwall");
}
}

if ($runs('state')) {
// ---- Missing / invalid / expired / stale state ----
$cases = [
    'expired session'   => [$d['get'], ['routing_states' => [$d['state']['routing_id'] => ['iat' => time() - 90000] + $d['state']]], 'expired'],
    'tampered token'    => [['rs' => substr($d['get']['rs'], 0, -2) . 'xx'] + $d['get'], [], 'invalid'],
    'other lead id'     => [['lead_id' => '999'] + $d['get'], $d['session'], 'invalid'],
    'signing off'       => [$d['get'], [], 'missing', ['key' => '']],
    'no rid'            => [array_diff_key($d['get'], ['rid' => 1, 'rs' => 1]), $d['session'], 'missing'],
];
foreach ($cases as $name => $case) {
    $html = $render('thank-you.php', $case[0], $case[1], $case[3] ?? []);
    $c = $json($html, 'ow-routing');
    $check($c['state_status'] === $case[2] && $c['decline_eligible'] === false && !str_contains($html, 'id="view-offers"'), "$name: {$c['state_status']}/{$c['state_reason']}");
}
$ow = $render('offerwall.php', ['affid' => '1225', 'oid' => '1072'], []);
$octx = $json($ow, 'offerwall-analytics');
$check($octx['placement_group'] === 'unclassified' && $octx['source_campaign_id'] === 'unknown'
    && $octx['source_campaign_status'] === 'unbound' && $octx['source_campaign_claimed'] === '1072', 'Direct offerwall: unclassified, claimed source only');
$check(array_unique(array_column($cards($ow), 'placement-group')) === ['unclassified'], 'Direct offerwall cards unclassified');
$check(!isset($cards($render('offerwall.php', ['affid' => '1225', 'oid' => '915'], []))['simple_money_points']), 'Simple Money only for source_offer_ids');

// ---- Production / test separation ----
$check($json($render('offerwall.php', ['affid' => '777', 'test' => 'fmg_true'], []), 'offerwall-analytics')['is_test'] === true, '?test token on offerwall is test');
$check($json($render('thank-you.php', $d['get'], $d['session'], ['host' => 'localhost:8000']), 'ow-routing')['environment'] === 'local', 'localhost is local');
$check($json($render('thank-you.php', $d['get'], $d['session'], ['host' => 'staging.example.com']), 'ow-routing')['environment'] === 'nonproduction', 'staging is nonproduction');
// The host alone decides: the production host is live even with APP_ENV=local
// (what the live server runs), on both pages.
foreach (['thank-you.php' => 'ow-routing', 'offerwall.php' => 'offerwall-analytics'] as $page => $id) {
    $get = $page === 'thank-you.php' ? $d['get'] : ['rid' => $d['state']['routing_id']];
    $c = $json($render($page, $get, $d['session'], ['app_env' => 'local']), $id);
    $check([$c['environment'], $c['environment_reason'], $c['scope'], $c['is_test'], $c['test_reason']]
        === ['production', '', 'live', false, ''], "$page on the production host with APP_ENV=local: live " . json_encode($c));
}
}

if ($runs('staging')) {
// ---- Staging (staging.example.com): standard decline end to end ----
// The decline decision itself: a verified debt from $1 to below qualify_min,
// not a bot, not the student band (lead_routing_decision()).
require_once $root . '/includes/routing.php';
$lr = $cfg['lead_routing'] ?? [];
$min = (int) ($lr['qualify_min'] ?? 10000);
$check(lead_routing_decision($min - 1, false, $lr)['decline_offer'] === true && lead_routing_decision(1, false, $lr)['tier'] === 'decline', 'Decline: verified debt 1..qualify_min-1');
$check(lead_routing_decision($min, false, $lr)['tier'] === 'qualified' && lead_routing_decision($min, false, $lr)['decline_offer'] === false, 'Qualified at qualify_min: not decline');
$check(lead_routing_decision(0, false, $lr)['decline_offer'] === false && lead_routing_decision(null, false, $lr)['decline_offer'] === false, 'Unverified ($0 / no read), no answer: no offerwall');
$check(lead_routing_decision($min - 1, true, $lr)['decline_offer'] === false, 'Bot: not decline');
// Unverified + self-reported "Less than $10,000": offerwall, but still JG's tier and buyer.
foreach ([0, null] as $read) {
    $u = lead_routing_decision($read, false, $lr, null, null, 'Less than $10,000');
    $check($u['tier'] === 'unverified' && $u['decline_offer'] === true && $u['buyer'] === ($lr['house_buyer'] ?? 'JG Wentworth'),
        'Unverified (' . json_encode($read) . ') + "Less than $10,000": offerwall, tier/buyer unchanged ' . json_encode($u));
}
foreach (['$10,000 - $24,999', '$25,000 - $49,999', 'More than $100,000', 'less than $10,000', ''] as $answer) {
    $check(lead_routing_decision(0, false, $lr, null, null, $answer)['decline_offer'] === false, "Unverified + \"$answer\": no offerwall");
}
$check(lead_routing_decision(0, true, $lr, null, null, 'Less than $10,000')['decline_offer'] === false, 'Bot + "Less than $10,000": no offerwall');
$check(lead_routing_decision($min + 5000, false, $lr, null, null, 'Less than $10,000')['tier'] === 'qualified'
    && lead_routing_decision($min + 5000, false, $lr, null, null, 'Less than $10,000')['decline_offer'] === false, 'Verified >= min beats the answer: qualified, no offerwall');
$check(lead_routing_decision(0, false, ['unverified_offerwall_debt' => []] + $lr, null, null, 'Less than $10,000')['decline_offer'] === false, 'Empty config list switches it off');
// Rendered: an unverified under-$10k lead sees View offers with JG's neutral copy.
$uvRouting = lead_routing_decision(0, false, $lr, null, null, 'Less than $10,000');
$uvRow = $campaigns['offer 1072'] + ['first_name' => 'Jane', 'email' => 'jane@example.com', 'phone' => '+15555550100', 'dob' => '1980-01-01'];
$uvState = routing_state_build(604, $uvRouting, $uvRow, false, $cfg, time(), null);
require_once $root . '/includes/redirect.php';
$uvTy = routing_state_url(redirect_build_url($uvRow + ['lead_id' => 604, 'routing_tier' => 'unverified', 'decline_offer' => '1'], $cfg['redirect']), $uvState, $cfg);
parse_str((string) parse_url($uvTy, PHP_URL_QUERY), $uvGet);
$uvSession = [];
routing_state_store($uvSession, $uvState);
$uvHtml = $render('thank-you.php', $uvGet, $uvSession);
$uv = $json($uvHtml, 'ow-routing');
$check($uv['routing_tier'] === 'unverified' && $uv['decline_eligible'] === true && $uv['placement_group'] === 'decline'
    && str_contains($uvHtml, 'id="view-offers"') && str_contains($uvHtml, 'Thank You&mdash;We Received Your Information')
    && !str_contains($uvHtml, 'prequal-savings__amount'), 'Unverified under-$10k thank-you: View offers, neutral copy, no savings ' . json_encode(array_intersect_key($uv, array_flip(['routing_tier', 'decline_eligible', 'placement_group']))));
parse_str((string) parse_url($uv['offerwall_url'], PHP_URL_QUERY), $uvOwGet);
$uvOw = $json($render('offerwall.php', $uvOwGet, $uvSession), 'offerwall-analytics');
$check($uvOw['routing_id'] === $uvState['routing_id'] && $uvOw['placement_group'] === 'decline' && $uvOw['routing_tier'] === 'unverified', 'Unverified under-$10k offerwall: decline group, tier unverified');
$stg = ['host' => 'staging.example.com'];
foreach ([['production'], ['local']] as [$appEnv]) {
    foreach ($campaigns as $label => $attr) {
        $s = $submission('decline', $attr, false, null, 601);
        $tyHtml = $render('thank-you.php', $s['get'], $s['session'], $stg + ['app_env' => $appEnv]);
        $t = $json($tyHtml, 'ow-routing');
        $where = "staging APP_ENV=$appEnv, $label";
        $check([$t['environment'], $t['scope'], $t['is_test']] === ['nonproduction', 'test', true]
            && $t['environment_reason'] === 'host_not_production', "$where: nonproduction/test " . json_encode([$t['environment'], $t['environment_reason'], $t['test_reason']]));
        $check($t['decline_eligible'] === true && $t['placement_group'] === 'decline' && $t['decision_placement'] === 'thank_you_page'
            && $t['decision_placement_group'] === 'decline' && str_contains($tyHtml, 'id="view-offers"'), "$where: decline decision on thank_you_page");
        $check($t['source_campaign_id'] === $attr['oid'] && $t['source_campaign_status'] === 'verified', "$where: source {$attr['oid']}");
        parse_str((string) parse_url($t['offerwall_url'], PHP_URL_QUERY), $sOwGet);
        foreach ([[$s['session'], 'session'], [[], 'signed']] as [$sess, $how]) {
            $owHtml = $render('offerwall.php', $sOwGet, $sess, $stg + ['app_env' => $appEnv]);
            $o = $json($owHtml, 'offerwall-analytics');
            $check($o['state_status'] === $how && $o['routing_id'] === $t['routing_id'] && $o['source_campaign_id'] === $t['source_campaign_id']
                && $o['placement_group'] === 'decline' && [$o['environment'], $o['scope'], $o['is_test']] === ['nonproduction', 'test', true],
                "$where ($how): offerwall keeps routing_id, source, decline, test");
            foreach ($cards($owHtml) as $id => $card) {
                // Group (why the lead is here) and physical placement stay separate fields.
                $check($card['placement-group'] === 'decline' && in_array($card['placement'], ['offerwall_main', 'offerwall_sponsored'], true), "$where ($how) $id: group decline, placement {$card['placement']}");
            }
            foreach ($PII as $p) {
                $check(!str_contains((string) json_encode($o), $p), "$where ($how): no $p in analytics context");
            }
        }
    }
}
// The qualified journey observed on staging stays qualified there: no forced eligibility.
$sq = $submission('qualified', $campaigns['offer 1072'], false, 4000, 602);
$sqt = $json($render('thank-you.php', $sq['get'], $sq['session'], $stg), 'ow-routing');
$check($sqt['decline_eligible'] === false && $sqt['placement_group'] === 'qualified' && $sqt['is_test'] === true, 'Staging qualified: stays qualified, test');
$sqo = $json($render('offerwall.php', ['affid' => '1225', 'oid' => '1072', 'rid' => $sq['state']['routing_id']], $sq['session'], $stg), 'offerwall-analytics');
$check($sqo['placement_group'] === 'qualified' && $sqo['routing_tier'] === 'qualified' && $sqo['routing_id'] === $sq['state']['routing_id'], 'Staging qualified wall: qualified group, same routing_id');
// The observed oid_not_click_offer case: affid's click offer wins over ?oid=, claim kept apart.
$sm = $submission('decline', ['affid' => $firstParty, 'oid' => '915', 'ef_transaction_id' => 'tidstg'], false, null, 603);
$smt = $json($render('thank-you.php', $sm['get'], $sm['session'], $stg), 'ow-routing');
$check([$smt['source_campaign_id'], $smt['source_campaign_reason'], $smt['source_campaign_claimed']] === ['1072', 'oid_not_click_offer', '915'], 'Staging mixed link: source 1072, claim 915 separate');
// Unknown source never defaults to 915 (or anything else).
$su = $json($render('offerwall.php', ['oid' => '915'], [], $stg), 'offerwall-analytics');
$check($su['source_campaign_id'] === 'unknown' && $su['source_campaign_status'] === 'unbound' && $su['placement_group'] === 'unclassified', 'Staging bare ?oid=915: source unknown, not 915 ' . json_encode(array_intersect_key($su, array_flip(['source_campaign_id','source_campaign_status','source_campaign_reason','source_campaign_claimed','placement_group']))));
}

if ($runs('links')) {
// ---- Offer-link diagnostics ----
$wallHtml = $render('offerwall.php', $d['get'] + ['affid' => '1225', 'oid' => '1072'], $d['session']);
$diag = $json($wallHtml, 'offerwall-analytics')['link_diag'];
$wall = $cards($wallHtml);
$check($diag['generated'] === 0 && $diag['fallback'] === $diag['usable'], 'Generation failing: every usable link is a configured fallback');
$check($wall['simple_money_points']['offer-usable'] === 'false' && in_array('simple_money_points:unusable_generation_failed', $diag['affected'], true), 'Simple Money: rendered unusable, reason recorded');
// Dead endpoint: refused (network_error) or, on Windows, a connect timeout.
$check(array_intersect(['usa_grants:network_error', 'usa_grants:timeout'], $diag['failures']) !== [], 'Failure detail recorded for the dead endpoint: ' . json_encode($diag['failures']));
$check($diag['rendered'] === count($wall) && $diag['candidates'] === $diag['usable'] + $diag['unusable']
    && $diag['rendered'] === $diag['usable'] + $diag['unusable'] - $diag['hidden'], 'Counts reconcile: candidates = usable + unusable, rendered = candidates - hidden');
foreach ($wall as $id => $card) {
    $check($card['destination-offer-id'] === '', "$id: fallback destination offer not claimed as verified");
}
// Generated links (pre-seeded cache, fake key, dead endpoint): destination ids verified.
$offers = require $root . '/includes/offerwall-campaigns.php';
foreach ($offers['campaigns'] as $offer) {
    if (isset($offer['ef_offer_id'])) {
        file_put_contents("$tmp/cache/link-{$offer['ef_offer_id']}-1071.json", json_encode(['ts' => time(), 'url' => "https://www.f0cg2trk.com/TEST1071/{$offer['ef_offer_id']}/"]));
    }
}
$gen = $render('offerwall.php', $d['get'] + ['affid' => '1225', 'oid' => '1072'], $d['session'], ['ef_key' => 'fake-key']);
$gdiag = $json($gen, 'offerwall-analytics')['link_diag'];
$check($gdiag['fallback'] === 0 && $gdiag['unusable'] === 0 && $gdiag['generated'] === $gdiag['usable'], 'Generated links: no fallbacks');
$efIds = array_column($offers['campaigns'], 'ef_offer_id', 'id');
foreach ($cards($gen) as $id => $card) {
    $check($card['destination-offer-id'] === (string) $efIds[$id] && $card['link-source'] === 'everflow_generated', "$id: verified destination {$card['destination-offer-id']}");
}

// ---- USA Grants (ef offer 140) only: generation refused, approved fallback ----
// Mocked API answers in the link cache; the dead endpoint guarantees no call.
file_put_contents("$tmp/cache/link-140-1071.json", json_encode(['ts' => time(), 'failure' => 'http_422']));
$ug = $render('offerwall.php', $d['get'] + ['affid' => '1225', 'oid' => '1072'], $d['session'], ['ef_key' => 'fake-key']);
$ugDiag = $json($ug, 'offerwall-analytics')['link_diag'];
$ugCard = $cards($ug)['usa_grants'];
$ugHref = $hrefs($ug)['usa_grants'];
$check($ugCard['link-source'] === 'configured_fallback' && $ugCard['offer-usable'] === 'true' && $ugCard['destination-offer-id'] === '', 'USA Grants: configured fallback, usable, destination not claimed');
$check(str_starts_with($ugHref, 'https://www.f0cg2trk.com/2PLFG38/7XDN21/'), 'USA Grants: the configured link is used as-is (plus subs)');
$check($ugDiag['affected'] === ['usa_grants:fallback_generation_failed'] && $ugDiag['failures'] === ['usa_grants:http_422'], 'USA Grants: reason + cached failure detail ' . json_encode($ugDiag));
$check($ugDiag['generated'] === $ugDiag['usable'] - 1 && $ugDiag['fallback'] === 1, 'USA Grants: counts from the resolved cards');
// A failure cached before reasons were recorded reports 'unknown', not success.
file_put_contents("$tmp/cache/link-140-1071.json", json_encode(['ts' => time()]));
$check($json($render('offerwall.php', $d['get'] + ['affid' => '1225', 'oid' => '1072'], $d['session'], ['ef_key' => 'fake-key']), 'offerwall-analytics')['link_diag']['failures'] === ['usa_grants:unknown'], 'Legacy cached failure -> unknown');

// Everflow refused 1071 for offer 140 (observed 2026-12-23): the configured link is
// that same 1071 link, so the card has no approved destination and is hidden.
file_put_contents("$tmp/cache/link-140-1071.json", json_encode(['ts' => time(), 'failure' => 'http_400_affiliate_not_approved']));
$na = $render('offerwall.php', $d['get'] + ['affid' => '1225', 'oid' => '1072'], $d['session'], ['ef_key' => 'fake-key']);
$naDiag = $json($na, 'offerwall-analytics')['link_diag'];
$check(!isset($cards($na)['usa_grants']) && !str_contains($na, '2PLFG38/7XDN21'), 'USA Grants refused: card and its link not rendered');
$check($naDiag['affected'] === ['usa_grants:hidden_affiliate_not_approved'] && $naDiag['failures'] === ['usa_grants:http_400_affiliate_not_approved']
    && $naDiag['unusable'] === 1 && $naDiag['hidden'] === 1 && $naDiag['candidates'] === $naDiag['usable'] + 1
    && $naDiag['rendered'] === count($cards($na)), 'USA Grants refused: counts from the resolved list ' . json_encode($naDiag));

// No approved usable destination: an invalid configured link is never actionable.
require_once $root . '/includes/everflow.php';
$efCfg = ['api_key' => 'fake-key', 'link_cache_dir' => "$tmp/cache", 'api_endpoint' => $dead, 'api_timeout' => 1];
file_put_contents("$tmp/cache/link-140-1071.json", json_encode(['ts' => time(), 'failure' => 'http_422']));
$base = array_values(array_filter($offers['campaigns'], static fn($c) => $c['id'] === 'usa_grants'))[0];
foreach (['http://www.f0cg2trk.com/2PLFG38/7XDN21/' => 'plain http', 'javascript:alert(1)' => 'script url', 'https://user:pw@example.com/' => 'credentials', '' => 'none'] as $bad => $why) {
    foreach ([false, true] as $showWithout) {
        $a = everflow_offerwall_annotate([['cta_link' => $bad, 'show_without_link' => $showWithout] + $base], $efCfg);
        $dg = everflow_offerwall_link_diagnostics($a);
        $r = everflow_offerwall_renderable($a);
        $want = $bad === '' ? 'generation_failed' : 'invalid_configured_link';
        $check($a[0]['cta_link'] === '' && $a[0]['link_source'] === 'none' && $a[0]['link_reason'] === $want, "USA Grants $why: not actionable ($want)");
        $check($showWithout
            ? (count($r) === 1 && $dg['unusable'] === 1 && $dg['usable'] === 0 && $dg['affected'] === ["usa_grants:unusable_$want"])
            : ($r === [] && $dg['hidden'] === 1 && $dg['rendered'] === 0 && $dg['affected'] === ["usa_grants:hidden_$want"]),
            "USA Grants $why (show_without_link=" . var_export($showWithout, true) . '): ' . json_encode($dg));
    }
}
// Primary link available again: generated, verified destination, no diagnostics noise.
file_put_contents("$tmp/cache/link-140-1071.json", json_encode(['ts' => time(), 'url' => 'https://www.f0cg2trk.com/TEST1071/7XDN21/']));
$a = everflow_offerwall_annotate([$base], $efCfg);
$check($a[0]['link_source'] === 'everflow_generated' && $a[0]['destination_offer_id'] === '140' && everflow_offerwall_link_diagnostics($a)['affected'] === [], 'USA Grants primary: generated, destination 140');
}

array_map('unlink', array_merge(glob("$tmp/sess/*") ?: [], glob("$tmp/cache/*") ?: [], glob("$tmp/logs/*") ?: []));
@rmdir("$tmp/sess");
@rmdir("$tmp/cache");
@rmdir("$tmp/logs");
@rmdir($tmp);

foreach ($report as $label => $rows) {
    echo str_pad($label, 18) . implode(', ', array_map(static fn($k, $v) => "$k=$v", array_keys($rows), $rows)) . "\n";
}
echo "Decline routing page checks passed (" . ($only ?? 'all sections') . "): $checks checks.\n";
