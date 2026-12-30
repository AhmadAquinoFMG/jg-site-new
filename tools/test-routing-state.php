<?php
declare(strict_types=1);

/* Routing state, source campaigns, scope, report key and placement groups
   (includes/routing-state.php). Pure functions only: no DB, no network.

   php tools/test-routing-state.php */

require_once __DIR__ . '/../includes/routing-state.php';

$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    $checks++;
    if (!$ok) {
        throw new RuntimeException($message);
    }
};

$live = require __DIR__ . '/../config.php';
$ef = $live['everflow'];
$cfg = [
    'everflow' => $ef,
    'app_env' => 'production',
    'test_mode' => ['token' => 'fmg_true', 'affids' => ['4242']],
    'offer_analytics' => [
        'production_hosts' => ['ppc.example.com'],
        'routing_state_key' => 'unit-test-key',
        'routing_state_ttl' => 3600,
    ],
];
$now = 1_800_000_000;

// ---- Supported source campaigns come from config, not from this test ----
$supported = routing_supported_source_campaigns($ef);
sort($supported);
$check($supported === ['1072'], 'Supported source campaigns from config: ' . json_encode($supported));
$firstParty = '989';   // any affid: this site has one offer

// ---- Each source campaign, separately ----
/* The id is the offer the landing click is recorded under
   (assets/js/tracking/everflow.js: always 1072 on this site), the same one
   decline_offerwall_cta_url() names in sub9. A different ?oid= is only the
   inbound link's claim: kept in 'claimed', never the id. */
$cases = [
    // [attribution, id, status, reason, claimed]
    'oid matches'                => [['affid' => '1225', 'oid' => '1072'], '1072', 'verified', '', ''],
    'no oid'                     => [['affid' => '1225'], '1072', 'derived', '', ''],
    'other affid, oid matches'   => [['affid' => '777', 'oid' => '1072'], '1072', 'verified', '', ''],
    'link on 914'                => [['affid' => $firstParty, 'oid' => '914'], '1072', 'derived', 'oid_not_click_offer', '914'],
    'link on 915'                => [['affid' => '777', 'oid' => '915'], '1072', 'derived', 'oid_not_click_offer', '915'],
    'link on 1067'               => [['affid' => '300', 'oid' => '1067'], '1072', 'derived', 'oid_not_click_offer', '1067'],
    'unlisted oid'               => [['affid' => '777', 'oid' => '999'], '1072', 'derived', 'oid_not_click_offer', '999'],
    'missing affid'              => [['oid' => '915'], 'unknown', 'missing', 'no_affid', '915'],
    'missing affid, email oid'   => [['oid' => '1067'], 'unknown', 'missing', 'no_affid', '1067'],
    'unfilled macro'             => [['affid' => '{affid}', 'oid' => '915'], 'unknown', 'invalid', 'invalid_affid', '915'],
    'zero affid'                 => [['affid' => '0'], 'unknown', 'invalid', 'invalid_affid', ''],
    'bad oid'                    => [['affid' => '777', 'oid' => '{oid}'], 'unknown', 'invalid', 'invalid_oid', '{oid}'],
    'array affid'                => [['affid' => ['777']], 'unknown', 'missing', 'no_affid', ''],
];
foreach ($cases as $name => [$attr, $id, $status, $reason, $claimed]) {
    $got = routing_source_campaign($attr, $ef);
    $check($got === ['id' => $id, 'status' => $status, 'reason' => $reason, 'claimed' => $claimed], "$name: " . json_encode($got));
}
// Source and destination id spaces never mix: no destination offer id is a source.
$destinations = array_map(static fn(array $c): string => (string) ($c['ef_offer_id'] ?? ''), (require __DIR__ . '/../includes/offerwall-campaigns.php')['campaigns']);
$check(array_intersect($supported, $destinations) === [], 'Destination offer ids are never source campaigns');
// The click offer agrees with the partner sub9 for every case above.
foreach ($cases as $name => [$attr, $id]) {
    if ($id === 'unknown') {
        continue;
    }
    $cta = decline_offerwall_cta_url('https://example.test/x', $attr + ['ef_transaction_id' => 'tid'], $ef);
    parse_str((string) parse_url($cta, PHP_URL_QUERY), $q);
    $check(!isset($q['sub9']) || str_starts_with($q['sub9'], $id . '_'), "$name: sub9 " . ($q['sub9'] ?? '') . " names the same offer as the report ($id)");
}
$check(routing_source_campaign(['affid' => '777'], ['offer_id' => ''])['status'] === 'unresolved',
    'An offer that is not configured is never invented');

// ---- State build: nonpersonal attribution only ----
$row = [
    'affid' => '777', 'oid' => '1072', 'ef_transaction_id' => 'tid-1', 'sub1' => 'ad1', 'utm_source' => 'facebook',
    'first_name' => 'Jane', 'email' => 'jane@example.com', 'phone' => '+15555551234', 'dob' => '1980-01-01', 'ip' => '10.0.0.1',
];
$decline = ['tier' => 'decline', 'decline_offer' => true, 'student_offer' => false, 'student_debt' => null];
$state = routing_state_build(42, $decline, $row, false, $cfg, $now, null);
$check(routing_is_id($state['routing_id']), 'routing_id is 16 hex chars');
$check($state['source_campaign_id'] === '1072' && $state['source_campaign_status'] === 'verified', 'State carries the source campaign');
$check(array_keys($state['attribution']) === ['affid', 'oid', 'ef_transaction_id', 'sub1', 'utm_source'], 'Only attribution keys: ' . json_encode(array_keys($state['attribution'])));
$token = routing_state_token($state, 'unit-test-key');
$decodedPayload = (string) routing_unb64(explode('.', $token)[0]);
foreach (['Jane', 'jane@example.com', '5555551234', '1980-01-01', '10.0.0.1', 'facebook', 'ad1'] as $secret) {
    $check(!str_contains($decodedPayload, $secret), "Token payload must not carry $secret");
}
$check(routing_state_token($state, '') === '', 'Signing off -> no token');

// ---- Session resolution ----
$session = [];
routing_state_store($session, $state);
$get = ['rid' => $state['routing_id']];
$r = routing_state_resolve($get, $session, $cfg, $now + 10, 42);
$check($r['status'] === 'session' && $r['state']['tier'] === 'decline', 'Session state resolves');
$check(routing_state_resolve($get, $session, $cfg, $now + 10, 43)['reason'] === 'lead_id_mismatch', 'A state for another lead is refused');
$check(routing_state_resolve($get, $session, $cfg, $now + 3601)['status'] === 'expired', 'Session state expires');
$check(routing_state_resolve([], $session, $cfg, $now)['status'] === 'missing', 'No rid -> missing');
$check(routing_state_resolve(['rid' => 'ZZZ'], $session, $cfg, $now)['reason'] === 'malformed_routing_id', 'Malformed rid -> invalid');
$check(routing_state_resolve(['rid' => ['x']], $session, $cfg, $now)['status'] === 'invalid', 'Array rid -> invalid');

// Stale: older submissions in the same session never answer for a newer rid.
$qualified = routing_state_build(43, ['tier' => 'qualified', 'decline_offer' => false, 'student_offer' => false],
    ['affid' => $firstParty], false, $cfg, $now, 4000);
routing_state_store($session, $qualified);
$check(routing_state_resolve(['rid' => $qualified['routing_id']], $session, $cfg, $now)['state']['savings'] === 4000, 'Each state has its own savings');
$check(routing_state_resolve($get, $session, $cfg, $now)['state']['savings'] === null, 'Decline state has no savings');
for ($i = 0; $i < 6; $i++) {
    routing_state_store($session, routing_state_build(100 + $i, $decline, $row, false, $cfg, $now, null));
}
$check(count($session[ROUTING_STATE_SESSION_KEY]) === ROUTING_STATE_MAX, 'Session keeps only the newest states');
$check(routing_state_resolve($get, $session, $cfg, $now)['reason'] === 'no_session_state_no_token', 'Evicted state is not found');

// ---- Signed resolution (no session) ----
$signedGet = ['rid' => $state['routing_id'], 'rs' => $token];
$r = routing_state_resolve($signedGet, [], $cfg, $now + 10, 42);
$check($r['status'] === 'signed' && $r['state']['decline_offer'] === true && $r['state']['savings'] === null, 'Signed state resolves without savings');
$check($r['state']['attribution'] === ['affid' => '777', 'oid' => '1072', 'ef_transaction_id' => 'tid-1'], 'Signed state binds affid/oid/click');
[$payload, $sig] = explode('.', $token);
$claims = json_decode((string) routing_unb64($payload), true);
$claims['d'] = 0;
$forged = routing_b64((string) json_encode($claims)) . '.' . $sig;
$check(routing_state_resolve(['rid' => $state['routing_id'], 'rs' => $forged], [], $cfg, $now)['reason'] === 'bad_signature', 'Edited claims fail the signature');
$check(routing_state_resolve(['rid' => $qualified['routing_id'], 'rs' => $token], [], $cfg, $now)['reason'] === 'token_routing_id_mismatch', 'Token for another rid refused');
$check(routing_state_resolve($signedGet, [], $cfg, $now + 3601)['status'] === 'expired', 'Signed state expires');
$check(routing_state_resolve(['rid' => $state['routing_id'], 'rs' => 'abc'], [], $cfg, $now)['reason'] === 'malformed_token', 'Malformed token');
$check($r['state']['is_test'] === false, 'Signed tst=0 -> is_test false');
// A validly signed token whose test flag is not 0/1 is invalid, never live.
$odd = json_decode((string) routing_unb64($payload), true);
$odd['tst'] = 'false';
$oddPayload = routing_b64((string) json_encode($odd));
$oddToken = $oddPayload . '.' . routing_b64(hash_hmac('sha256', ROUTING_STATE_TOKEN_PREFIX . '.' . $oddPayload, 'unit-test-key', true));
$oddState = routing_state_resolve(['rid' => $state['routing_id'], 'rs' => $oddToken], [], $cfg, $now)['state'];
$check($oddState['is_test'] === null, 'Signed tst "false" -> invalid flag (null)');
$check(offer_analytics_context('ppc.example.com', $cfg, $oddState, [])['scope'] === 'test', 'Invalid flag is never live');
$noKey = $cfg;
$noKey['offer_analytics']['routing_state_key'] = '';
$check(routing_state_resolve($signedGet, [], $noKey, $now)['reason'] === 'no_session_state_signing_off', 'Signing off: URL token is not trusted');

// ---- A state stored under the old rule reports the current one ----
$legacy = routing_state_build(77, $decline, ['affid' => $firstParty, 'oid' => '915'], false, $cfg, $now, null);
$legacy['source_campaign_id'] = 'unknown';
$legacy['source_campaign_status'] = 'conflict';
$legacy['source_campaign_reason'] = 'oid_affid_mismatch';
unset($legacy['source_campaign_claimed']);
$legacySession = [];
routing_state_store($legacySession, $legacy);
$lr = routing_state_resolve(['rid' => $legacy['routing_id']], $legacySession, $cfg, $now)['state'];
$check([$lr['source_campaign_id'], $lr['source_campaign_status'], $lr['source_campaign_reason'], $lr['source_campaign_claimed']]
    === ['1072', 'derived', 'oid_not_click_offer', '915'], 'Legacy conflict state resolves to the click offer: ' . json_encode($lr));
$otherKey = $cfg;
$otherKey['offer_analytics']['routing_state_key'] = 'rotated';
$check(routing_state_resolve($signedGet, [], $otherKey, $now)['reason'] === 'bad_signature', 'Rotated key rejects old tokens');

// ---- URL values never override the state; disagreements are reported ----
$conflicts = routing_state_conflicts($state, ['route' => 'qualified', 'decline' => '0', 'affid' => '989', 'oid' => '1072']);
$check($conflicts === ['route', 'decline', 'affid'], 'Conflicts: ' . json_encode($conflicts));
$check(routing_state_conflicts($state, ['route' => 'decline', 'decline' => '1', 'affid' => '777']) === [], 'Agreeing URL -> no conflicts');

// ---- URL helper ----
$url = routing_state_url('offerwall.php?affid=777&rid=old&rs=old#top', $state, $cfg);
$check(str_starts_with($url, 'offerwall.php?affid=777&rid=' . $state['routing_id'] . '&rs=') && str_ends_with($url, '#top'), "URL: $url");
$check(routing_state_url('thank-you.php', $state, $noKey) === 'thank-you.php?rid=' . $state['routing_id'], 'No key -> rid only');

// ---- Test traffic ----
$check(routing_is_test_traffic(['test' => 'fmg_true'], $cfg), 'QA token is test');
$check(routing_is_test_traffic(['affid' => '4242'], $cfg), 'Configured test affid is test');
$check(!routing_is_test_traffic(['test' => 'yes', 'affid' => '777'], $cfg), 'Other values are not test');
$check(!routing_is_test_traffic(['test' => ''], ['test_mode' => ['token' => '']] + $cfg), 'Empty token disables ?test=');

// ---- Strict flags ----
foreach ([[true, true], [1, true], ['1', true], ['true', true], [' TRUE ', true],
          [false, false], [0, false], ['0', false], ['false', false], ['False', false],
          [null, null], ['', null], ['no', null], [2, null], [[], null], [0.0, null]] as [$in, $want]) {
    $check(routing_strict_bool($in) === $want, 'strict_bool(' . json_encode($in) . ')');
}

// ---- One context: environment, is_test, test_reason and scope agree ----
$ctx = static fn(string $host, ?array $state, array $get = [], string $env = 'production'): array
    => offer_analytics_context($host, ['app_env' => $env] + $cfg, $state, $get);
$liveState = ['is_test' => false];
$check($ctx('ppc.example.com', $liveState) === ['environment' => 'production', 'environment_reason' => '',
    'scope' => 'live', 'is_test' => false, 'test_reason' => ''], 'Production host, clean state -> live');
$check($ctx('PPC.EXAMPLE.COM:443', $liveState)['scope'] === 'live', 'Host case and port ignored');
$check($ctx('ppc.example.com.', $liveState)['scope'] === 'live', 'Trailing dot ignored');
foreach ([[true, 'test_lead'], [1, 'test_lead'], ['1', 'test_lead'], ['true', 'test_lead'],
          [false, ''], [0, ''], ['0', ''], ['false', ''],
          [null, 'invalid_test_flag'], ['', 'invalid_test_flag'], ['yes', 'invalid_test_flag']] as [$flag, $reason]) {
    $c = $ctx('ppc.example.com', ['is_test' => $flag]);
    $check($c['test_reason'] === $reason, 'is_test ' . json_encode($flag) . ' -> ' . $reason);
    $check($c['is_test'] === ($c['scope'] === 'test'), 'is_test always equals scope=test (' . json_encode($flag) . ')');
}
$check($ctx('ppc.example.com', ['tier' => 'decline'])['test_reason'] === 'invalid_test_flag', 'Missing flag is not live');
// The host alone decides: APP_ENV never relabels either site.
$check($ctx('ppc.example.com', $liveState, [], 'local') === $ctx('ppc.example.com', $liveState),
    'Production host with APP_ENV=local: still live (host decides)');
$c = $ctx('staging.ppc.example.com', $liveState, [], 'production');
$check([$c['environment'], $c['environment_reason'], $c['scope'], $c['is_test'], $c['test_reason']]
    === ['nonproduction', 'host_not_production', 'test', true, 'environment_nonproduction'],
    'Staging with APP_ENV=production: still test');
$check($ctx('www.ppc.example.com', $liveState)['environment_reason'] === 'host_not_production', 'Unconfigured www is not production');
$check($ctx('staging.ppc.example.com', $liveState)['scope'] === 'test', 'Staging is test scope');
$check($ctx('ppc.example.com.evil.example', $liveState)['scope'] === 'test', 'Lookalike host is test scope');
foreach (['localhost', 'localhost:8000', '127.0.0.1:8080', 'jg.test', 'jg.local', ''] as $h) {
    $check($ctx($h, $liveState)['environment'] === 'local', "Local host $h");
}
// No trusted state: the request decides test, environment decides the rest.
$check($ctx('ppc.example.com', null, ['test' => 'fmg_true'])['test_reason'] === 'test_request', 'QA request without state is test');
$check($ctx('ppc.example.com', null, [])['scope'] === 'live', 'Direct production visit: live scope (its group stays unclassified)');
$check($ctx('ppc.example.com', null, ['test' => 'fmg_true'], 'local')['test_reason'] === 'test_request', 'First reason wins');
// Deprecated wrapper applies the same rule.
$check(offer_analytics_scope('ppc.example.com', $cfg, true)['test_reason'] === 'test_lead'
    && offer_analytics_scope('ppc.example.com', $cfg, false)['scope'] === 'live', 'offer_analytics_scope() = context rule');

// ---- Report key ----
$check(offer_report_key('ow1', 'live', '1072', 'five_k_funds', 'decline', 'offerwall_main') === 'ow1|live|1072|five_k_funds|decline.offerwall_main', 'Report key format');
$check(offer_report_key('ow1', 'test', '', 'a|b.c', 'unclassified', 'x y') === 'ow1|test|unknown|a_b_c|unclassified.x_y', 'Report key: empty -> unknown, separators escaped');
$check(offer_report_key('ow1', 'live', 'unknown', 'o', 'decline', 'offerwall_main') !== offer_report_key('ow1', 'live', 'unknown', 'o', 'unclassified', 'offerwall_main'), 'Decline and unclassified never share a key');

// ---- Placement groups: the routing outcome, never the card location ----
foreach (['offerwall_main', 'offerwall_sponsored', 'offerwall_student', 'thank_you_decline_cta'] as $p) {
    $check(offer_placement_group($p, $state, 'session') === ['group' => 'decline', 'reason' => ''], "Decline lead on $p -> decline");
}
$check(offer_placement_group('thank_you_page', $state, 'session') === ['group' => 'decline', 'reason' => ''], 'Decline decision -> decline');
$check(offer_placement_group('offerwall_sponsored', $qualified, 'session') === ['group' => 'qualified', 'reason' => 'not_decline_eligible'], 'Qualified lead on the wall -> qualified, flagged');
$check(offer_placement_group('thank_you_page', $qualified, 'session') === ['group' => 'qualified', 'reason' => ''], 'Qualified decision -> qualified');
foreach (['unverified', 'bot', 'student', 'incharge'] as $tier) {
    $s = ['tier' => $tier, 'decline_offer' => false];
    $check(offer_placement_group('offerwall_main', $s, 'session') === ['group' => $tier, 'reason' => 'not_decline_eligible'], "$tier stays its own group");
}
$check(offer_placement_group('offerwall_main', ['tier' => 'mystery', 'decline_offer' => false], 'session')['group'] === 'unclassified', 'Unknown tier -> unclassified');
$check(offer_placement_group('offerwall_main', ['tier' => 'decline', 'decline_offer' => 'yes'], 'session')['group'] === 'unclassified', 'Non-boolean decline flag is not decline');
$check(offer_placement_group('offerwall_main', null, 'missing') === ['group' => 'unclassified', 'reason' => 'routing_state_missing'], 'No state -> unclassified');
$check(offer_placement_group('offerwall_main', null, 'expired')['reason'] === 'routing_state_expired', 'Expired -> unclassified');
$check(offer_placement_group('homepage_banner', $state, 'session') === ['group' => 'unclassified', 'reason' => 'unknown_placement'], 'Unknown placement -> unclassified');
$check(offer_report_key('ow1', 'live', '1072', 'o', 'qualified', 'offerwall_main') !== offer_report_key('ow1', 'live', '1072', 'o', 'decline', 'offerwall_main'), 'Qualified and decline never share a key');

echo "Routing state checks passed: $checks checks.\n";
