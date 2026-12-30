<?php
declare(strict_types=1);

/**
 * Routing state: the server's decision for one submission, bound to it by a
 * routing_id, so later pages never re-derive eligibility from URL values.
 *
 *   submit.php       routing_state_build() + routing_state_store() after
 *                    lead_routing_decision(); routing_state_url() puts ?rid=
 *                    (and ?rs=, the signed copy, when a key is configured) on
 *                    the thank-you and offerwall URLs.
 *   thank-you.php    routing_state_resolve(): tier, decline eligibility and the
 *   offerwall.php    savings figure come from the state, never from ?route=,
 *                    ?decline= or a session key another submission wrote.
 *
 * Trust order: the session copy (written by submit.php, never visitor-editable)
 * then the signed URL copy (HMAC, config offer_analytics.routing_state_key).
 * Anything else is 'missing', 'invalid' or 'expired' and the pages fall back to
 * their neutral, non-qualified, no-offerwall rendering.
 *
 * Source campaign = the Everflow offer the visitor arrived through (always 1072
 * on this site; config ['everflow']['offer_id']). Destination offer =
 * the offerwall card's own Everflow offer (includes/offerwall-campaigns.php
 * ef_offer_id). The two are different id spaces and never share a field.
 *
 * Test: php tools/test-routing-state.php
 */

require_once __DIR__ . '/routing.php';

const ROUTING_STATE_SESSION_KEY = 'routing_states';
const ROUTING_STATE_MAX = 5;          // per browser session, oldest dropped
const ROUTING_STATE_TOKEN_PREFIX = 'rs1';

/**
 * Physical placements: WHERE something is shown. Never a business group; the
 * group comes from the routing outcome (offer_placement_group()).
 * true = an offer placement (only decline-eligible leads are meant to see it).
 */
const OFFER_PLACEMENTS = [
    'thank_you_page'        => false,   // the thank-you page itself (routing decision)
    'thank_you_decline_cta' => true,    // "View offers" on the decline thank-you page
    'offerwall_page'        => true,    // the offerwall as a whole (ow_view, handshake)
    'offerwall_main'        => true,    // offerwall cards above "Sponsored alternatives"
    'offerwall_sponsored'   => true,    // cards in the sponsored section
    'offerwall_student'     => true,    // student-loan card(s) on the offerwall
];

/**
 * Placement groups other than 'decline' and 'unclassified': the routing tiers
 * a trusted state can carry (lead_routing_decision(), thank-you.php's incharge).
 * Each stays its own group so it never mixes into decline CTR.
 */
const OFFER_ROUTING_GROUPS = ['qualified', 'unverified', 'bot', 'student', 'incharge'];

function routing_new_id(): string
{
    return bin2hex(random_bytes(8));
}

function routing_is_id(mixed $value): bool
{
    return is_string($value) && preg_match('/^[a-f0-9]{16}$/D', $value) === 1;
}

/**
 * The source campaign (Everflow parent offer) for a set of attribution values,
 * by the same rule the landing click uses (everflow_offer_for_affid()).
 *
 * This site has one offer (1072), so any valid affid resolves to it, as in
 * assets/js/tracking/everflow.js and decline_offerwall_cta_url()'s sub9. Any
 * other ?oid= is only the inbound link's claim: the click, its
 * ef_transaction_id and so the conversion live on 1072, which is what is
 * reported. The claim is kept in 'claimed' for diagnostics and never replaces
 * the id.
 *
 * @return array{id:string,status:string,reason:string,claimed:string}
 *   status: verified  oid present and equal to the resolved click offer
 *           derived   resolved without a matching oid; reason '' (no oid) or
 *                     oid_not_click_offer (an ?oid= the click does not use)
 *           missing / invalid / unresolved  -> id 'unknown'
 */
function routing_source_campaign(array $attr, array $everflow): array
{
    $read = static fn(string $k): string => is_string($attr[$k] ?? null) ? trim($attr[$k]) : '';
    $affid = $read('affid');
    $oid = $read('oid');
    $unknown = static fn(string $status, string $reason): array => ['id' => 'unknown', 'status' => $status, 'reason' => $reason, 'claimed' => $oid];

    if ($affid === '') {
        return $unknown('missing', 'no_affid');
    }
    if (preg_match('/^\d{1,9}$/D', $affid) !== 1 || (int) $affid < 1) {
        return $unknown('invalid', 'invalid_affid');
    }
    if ($oid !== '' && (preg_match('/^\d{1,9}$/D', $oid) !== 1 || (int) $oid < 1)) {
        return $unknown('invalid', 'invalid_oid');
    }

    $supported = routing_supported_source_campaigns($everflow);
    $resolved = (string) everflow_offer_for_affid($affid, $everflow, $oid);
    if ($resolved === '' || !in_array($resolved, $supported, true)) {
        return $unknown('unresolved', 'offer_not_configured');
    }
    if ($oid !== '' && $oid !== $resolved) {
        // e.g. a link carrying ?oid=915: the click (and its conversion) is on
        // 1072; 915 is only what the inbound link said.
        return ['id' => $resolved, 'status' => 'derived', 'reason' => 'oid_not_click_offer', 'claimed' => $oid];
    }

    return ['id' => $resolved, 'status' => $oid === '' ? 'derived' : 'verified', 'reason' => '', 'claimed' => ''];
}

/**
 * The source campaign is always recomputed from the state's bound attribution
 * by the rule above, so a state stored under an older rule (still inside its
 * TTL) reports the same thing a fresh one would.
 */
function routing_state_with_source(array $state, array $cfg): array
{
    $source = routing_source_campaign($state['attribution'] ?? [], $cfg['everflow'] ?? []);
    $state['source_campaign_id'] = $source['id'];
    $state['source_campaign_status'] = $source['status'];
    $state['source_campaign_reason'] = $source['reason'];
    $state['source_campaign_claimed'] = $source['claimed'];
    return $state;
}

/**
 * Strict boolean for flags that decide test vs live: true / 1 / "1" / "true"
 * and false / 0 / "0" / "false" only. Anything else (null, "", "no", 2, an
 * array) is null = invalid, which callers must treat as NOT clean live traffic.
 */
function routing_strict_bool(mixed $value): ?bool
{
    if ($value === true || $value === 1 || $value === '1') {
        return true;
    }
    if ($value === false || $value === 0 || $value === '0') {
        return false;
    }
    if (is_string($value)) {
        $v = strtolower(trim($value));
        if ($v === 'true') {
            return true;
        }
        if ($v === 'false') {
            return false;
        }
    }
    return null;
}

/** @return string[] The configured source campaign ids (this site: only 1072). */
function routing_supported_source_campaigns(array $everflow): array
{
    $id = trim((string) ($everflow['offer_id'] ?? ''));
    return $id !== '' ? [$id] : [];
}

/** True for a QA visit: the configured ?test= token or a configured test affid. */
function routing_is_test_traffic(array $input, array $cfg): bool
{
    $token = trim((string) ($cfg['test_mode']['token'] ?? ''));
    $test = is_string($input['test'] ?? null) ? $input['test'] : '';
    $affid = is_string($input['affid'] ?? null) ? trim($input['affid']) : '';
    return ($token !== '' && $test === $token)
        || ($affid !== '' && in_array($affid, $cfg['test_mode']['affids'] ?? [], true));
}

/**
 * Build the state for one submission. $lead is the stored lead row (or
 * submit.php's $row); only nonpersonal attribution keys are copied.
 */
function routing_state_build(int $leadId, array $routing, array $lead, bool $isTest, array $cfg, int $now, ?int $savings, ?string $routingId = null): array
{
    $attribution = [];
    foreach (offerwall_attribution_keys() as $key) {
        $value = is_scalar($lead[$key] ?? null) ? trim((string) $lead[$key]) : '';
        if ($value !== '') {
            $attribution[$key] = substr($value, 0, 255);
        }
    }
    $source = routing_source_campaign($attribution, $cfg['everflow'] ?? []);

    return [
        'v' => 1,
        'routing_id' => $routingId ?? routing_new_id(),
        'lead_id' => $leadId,
        'tier' => (string) $routing['tier'],
        'decline_offer' => (bool) $routing['decline_offer'],
        'student_offer' => (bool) ($routing['student_offer'] ?? false),
        'student_debt' => !empty($routing['student_offer']) ? (int) $routing['student_debt'] : null,
        'savings' => $savings !== null && $savings > 0 ? $savings : null,
        'source_campaign_id' => $source['id'],
        'source_campaign_status' => $source['status'],
        'source_campaign_reason' => $source['reason'],
        'source_campaign_claimed' => $source['claimed'],
        'is_test' => $isTest,
        'iat' => $now,
        'attribution' => $attribution,
    ];
}

/** Keep the state in the session (newest ROUTING_STATE_MAX). Session must be active. */
function routing_state_store(array &$session, array $state): void
{
    $states = is_array($session[ROUTING_STATE_SESSION_KEY] ?? null) ? $session[ROUTING_STATE_SESSION_KEY] : [];
    unset($states[$state['routing_id']]);
    $states[$state['routing_id']] = $state;
    if (count($states) > ROUTING_STATE_MAX) {
        $states = array_slice($states, -ROUTING_STATE_MAX, null, true);
    }
    $session[ROUTING_STATE_SESSION_KEY] = $states;
}

function routing_b64(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function routing_unb64(string $text): ?string
{
    if (preg_match('/^[A-Za-z0-9_-]*$/D', $text) !== 1) {
        return null;
    }
    $decoded = base64_decode(strtr($text, '-_', '+/'), true);
    return $decoded === false ? null : $decoded;
}

/**
 * Signed URL copy. Carries only what the destination pages decide on: no
 * savings figure, no student balance, no personal data. '' when signing is off.
 */
function routing_state_token(array $state, string $key): string
{
    if ($key === '') {
        return '';
    }
    $attr = $state['attribution'] ?? [];
    $claims = [
        'v' => 1,
        'rid' => $state['routing_id'],
        'lid' => (int) $state['lead_id'],
        't' => $state['tier'],
        'd' => $state['decline_offer'] ? 1 : 0,
        'so' => $state['student_offer'] ? 1 : 0,
        'sc' => $state['source_campaign_id'],
        'ss' => $state['source_campaign_status'],
        'sr' => $state['source_campaign_reason'],
        'a' => (string) ($attr['affid'] ?? ''),
        'o' => (string) ($attr['oid'] ?? ''),
        'x' => (string) ($attr['ef_transaction_id'] ?? ''),
        'tst' => $state['is_test'] ? 1 : 0,
        'iat' => (int) $state['iat'],
    ];
    $payload = routing_b64((string) json_encode($claims, JSON_UNESCAPED_SLASHES));
    return $payload . '.' . routing_b64(hash_hmac('sha256', ROUTING_STATE_TOKEN_PREFIX . '.' . $payload, $key, true));
}

/** @return array{state:?array,reason:string} */
function routing_state_verify_token(string $token, string $key): array
{
    $parts = explode('.', $token);
    if (count($parts) !== 2) {
        return ['state' => null, 'reason' => 'malformed_token'];
    }
    $expected = routing_b64(hash_hmac('sha256', ROUTING_STATE_TOKEN_PREFIX . '.' . $parts[0], $key, true));
    if (!hash_equals($expected, $parts[1])) {
        return ['state' => null, 'reason' => 'bad_signature'];
    }
    $claims = json_decode((string) routing_unb64($parts[0]), true);
    if (!is_array($claims) || ($claims['v'] ?? null) !== 1 || !routing_is_id($claims['rid'] ?? null)) {
        return ['state' => null, 'reason' => 'malformed_token'];
    }
    $attribution = array_filter([
        'affid' => (string) ($claims['a'] ?? ''),
        'oid' => (string) ($claims['o'] ?? ''),
        'ef_transaction_id' => (string) ($claims['x'] ?? ''),
    ], static fn(string $v): bool => $v !== '');

    return ['state' => [
        'v' => 1,
        'routing_id' => $claims['rid'],
        'lead_id' => (int) ($claims['lid'] ?? 0),
        'tier' => (string) ($claims['t'] ?? ''),
        'decline_offer' => ($claims['d'] ?? 0) === 1,
        'student_offer' => ($claims['so'] ?? 0) === 1,
        'student_debt' => null,           // never on the URL copy
        'savings' => null,                // never on the URL copy
        'source_campaign_id' => (string) ($claims['sc'] ?? 'unknown'),
        'source_campaign_status' => (string) ($claims['ss'] ?? 'missing'),
        'source_campaign_reason' => (string) ($claims['sr'] ?? ''),
        // Strict: only 0 / 1 are valid; anything else is null (invalid), which
        // offer_analytics_context() refuses to report as live.
        'is_test' => in_array($claims['tst'] ?? null, [0, 1], true) ? $claims['tst'] === 1 : null,
        'iat' => (int) ($claims['iat'] ?? 0),
        'attribution' => $attribution,
    ], 'reason' => ''];
}

/**
 * Find the trusted state for this request.
 *
 * @param array    $get          The page's query (?rid=, ?rs=).
 * @param array    $session      $_SESSION (read only).
 * @param int|null $expectLeadId The page's ?lead_id=, when it has one: a state
 *                               for another lead is refused, not borrowed.
 * @return array{status:string,state:?array,reason:string}
 *   status: session | signed (trusted) or missing | invalid | expired.
 */
function routing_state_resolve(array $get, array $session, array $cfg, int $now, ?int $expectLeadId = null): array
{
    $fail = static fn(string $status, string $reason): array => ['status' => $status, 'state' => null, 'reason' => $reason];
    $oa = $cfg['offer_analytics'] ?? [];
    $ttl = max(60, (int) ($oa['routing_state_ttl'] ?? 86400));
    $key = (string) ($oa['routing_state_key'] ?? '');

    $rid = $get['rid'] ?? '';
    if ($rid === '' || $rid === null) {
        return $fail('missing', 'no_routing_id');
    }
    if (!routing_is_id($rid)) {
        return $fail('invalid', 'malformed_routing_id');
    }

    $states = is_array($session[ROUTING_STATE_SESSION_KEY] ?? null) ? $session[ROUTING_STATE_SESSION_KEY] : [];
    $state = is_array($states[$rid] ?? null) ? $states[$rid] : null;
    $status = 'session';

    if ($state === null) {
        $token = is_string($get['rs'] ?? null) ? $get['rs'] : '';
        if ($key === '') {
            return $fail('missing', 'no_session_state_signing_off');
        }
        if ($token === '') {
            return $fail('missing', 'no_session_state_no_token');
        }
        $verified = routing_state_verify_token($token, $key);
        if ($verified['state'] === null) {
            return $fail('invalid', $verified['reason']);
        }
        if ($verified['state']['routing_id'] !== $rid) {
            return $fail('invalid', 'token_routing_id_mismatch');
        }
        $state = $verified['state'];
        $status = 'signed';
    }

    if ($now - (int) ($state['iat'] ?? 0) > $ttl) {
        return $fail('expired', 'state_older_than_ttl');
    }
    if ($expectLeadId !== null && $expectLeadId > 0 && (int) $state['lead_id'] !== $expectLeadId) {
        return $fail('invalid', 'lead_id_mismatch');
    }

    return ['status' => $status, 'state' => routing_state_with_source($state, $cfg), 'reason' => ''];
}

/** URL values that disagree with the trusted state (names only, for diagnostics). */
function routing_state_conflicts(array $state, array $get): array
{
    $conflicts = [];
    $url = static fn(string $k): string => is_string($get[$k] ?? null) ? trim($get[$k]) : '';
    if ($url('route') !== '' && strtolower($url('route')) !== $state['tier']) {
        $conflicts[] = 'route';
    }
    if ($url('decline') !== '' && ($url('decline') === '1') !== $state['decline_offer']) {
        $conflicts[] = 'decline';
    }
    foreach (['affid', 'oid', 'ef_transaction_id'] as $k) {
        if ($url($k) !== '' && $url($k) !== (string) ($state['attribution'][$k] ?? '')) {
            $conflicts[] = $k;
        }
    }
    return $conflicts;
}

/** Append ?rid= (and ?rs= when signing is on) to a URL, replacing old copies. */
function routing_state_url(string $url, array $state, array $cfg): string
{
    $token = routing_state_token($state, (string) ($cfg['offer_analytics']['routing_state_key'] ?? ''));
    $params = ['rid' => $state['routing_id']] + ($token !== '' ? ['rs' => $token] : []);

    [$path, $fragment] = array_pad(explode('#', $url, 2), 2, null);
    [$base, $query] = array_pad(explode('?', (string) $path, 2), 2, '');
    $kept = array_values(array_filter(explode('&', (string) $query), static function (string $p): bool {
        $k = urldecode(explode('=', $p, 2)[0]);
        return $p !== '' && $k !== 'rid' && $k !== 'rs';
    }));
    foreach ($params as $k => $v) {
        $kept[] = $k . '=' . rawurlencode($v);
    }
    return $base . '?' . implode('&', $kept) . ($fragment !== null ? '#' . $fragment : '');
}

/**
 * environment, decided by the request host alone (APP_ENV plays no part, so a
 * server .env copied between staging and live cannot mislabel traffic):
 * production on an exact OFFER_ANALYTICS_PRODUCTION_HOSTS host; local for loopback/dev hosts; nonproduction otherwise
 * (staging, previews). environment_reason says why it is not
 * production:
 *   host_not_production     a host not in OFFER_ANALYTICS_PRODUCTION_HOSTS
 *   loopback_host / no_host local development
 *
 * @return array{environment:string,environment_reason:string}
 */
function offer_analytics_environment(string $host, array $cfg): array
{
    $host = strtolower(trim($host));
    $host = rtrim((string) preg_replace('/:\d+$/D', '', $host), '.');
    $prodHosts = $cfg['offer_analytics']['production_hosts'] ?? [];

    if ($host === '') {
        return ['environment' => 'local', 'environment_reason' => 'no_host'];
    }
    if (preg_match('/^(localhost|127\.\d+\.\d+\.\d+|\[::1\]|::1)$|\.(local|localhost|test)$/D', $host) === 1) {
        return ['environment' => 'local', 'environment_reason' => 'loopback_host'];
    }
    if (!in_array($host, $prodHosts, true)) {
        return ['environment' => 'nonproduction', 'environment_reason' => 'host_not_production'];
    }
    return ['environment' => 'production', 'environment_reason' => ''];
}

/**
 * THE test/live decision for offer analytics. Every ow_* event, every report
 * key and both pages take environment, is_test, test_reason and scope from
 * this one result, so they can never disagree:
 *
 *   scope    'live' only when the environment is production AND the traffic
 *            is verifiably not test; anything unknown or invalid is 'test'.
 *   is_test  exactly scope === 'test': "excluded from live reporting".
 *   test_reason  why (first that applies):
 *            test_lead          the trusted state says QA (?test= token, test
 *                               affid, or a LeadProsper test-mode lead)
 *            invalid_test_flag  the state's flag is not a strict boolean
 *            test_request       no trusted state; this request is QA traffic
 *            environment_<environment>  not the production environment
 *
 * The browser may only ever downgrade live to test (assets/js/offer-context.js:
 * automation), never the reverse.
 *
 * @param array|null $state Trusted routing state (routing_state_resolve()), or null.
 * @param array      $get   The request's query (used only without a state).
 * @return array{environment:string,environment_reason:string,scope:string,is_test:bool,test_reason:string}
 */
function offer_analytics_context(string $host, array $cfg, ?array $state, array $get): array
{
    $env = offer_analytics_environment($host, $cfg);
    $reason = '';
    if ($state !== null) {
        $flag = routing_strict_bool($state['is_test'] ?? null);
        $reason = $flag === null ? 'invalid_test_flag' : ($flag ? 'test_lead' : '');
    } elseif (routing_is_test_traffic($get, $cfg)) {
        $reason = 'test_request';
    }
    if ($reason === '' && $env['environment'] !== 'production') {
        $reason = 'environment_' . $env['environment'];
    }

    return $env + [
        'scope' => $reason === '' ? 'live' : 'test',
        'is_test' => $reason !== '',
        'test_reason' => $reason,
    ];
}

/**
 * @deprecated Use offer_analytics_context(). Kept for callers that only know a
 *             test flag; it applies the same rule.
 * @return array{environment:string,environment_reason:string,scope:string,is_test:bool,test_reason:string}
 */
function offer_analytics_scope(string $host, array $cfg, bool $isTest): array
{
    return offer_analytics_context($host, $cfg, ['is_test' => $isTest], []);
}

/**
 * "<version>|<live|test>|<source campaign>|<offer>|<placement group>.<placement>"
 *
 * The group rides in the placement segment so an unclassified display (direct
 * visit, ineligible lead) can never share a key with a decline display, even
 * when both have source 'unknown'. Mirrored in assets/js/offerwall.js and
 * assets/js/decline-options.js, which build the keys actually sent.
 */
function offer_report_key(string $version, string $scope, string $sourceCampaign, string $offer, string $placementGroup, string $placement): string
{
    $clean = static fn(string $v): string => $v === '' ? 'unknown' : (string) preg_replace('/[^A-Za-z0-9_-]/', '_', $v);
    return implode('|', [
        $clean($version), $clean($scope), $clean($sourceCampaign), $clean($offer),
        $clean($placementGroup) . '.' . $clean($placement),
    ]);
}

/**
 * Placement group = the trusted routing OUTCOME, never the card's location:
 *
 *   decline        the state made this lead decline-eligible (decline_offer)
 *   qualified / unverified / bot / student / incharge
 *                  a trusted state with that tier and no decline eligibility.
 *                  On an offer placement the reason is not_decline_eligible:
 *                  the lead was never sent there, so it is kept apart from
 *                  decline CTR instead of blended into it.
 *   unclassified   no trusted state (direct visit, missing / invalid / expired
 *                  state), an unknown placement or an unknown tier.
 *
 * There is no manual-only branch: the offerwall is reachable only through the
 * decline thank-you page's View offers / automatic opening.
 *
 * @return array{group:string,reason:string}
 */
function offer_placement_group(string $placement, ?array $state, string $stateStatus): array
{
    if (!array_key_exists($placement, OFFER_PLACEMENTS)) {
        return ['group' => 'unclassified', 'reason' => 'unknown_placement'];
    }
    if ($state === null) {
        return ['group' => 'unclassified', 'reason' => 'routing_state_' . $stateStatus];
    }
    if (routing_strict_bool($state['decline_offer'] ?? null) === true) {
        return ['group' => 'decline', 'reason' => ''];
    }
    $tier = (string) ($state['tier'] ?? '');
    if (!in_array($tier, OFFER_ROUTING_GROUPS, true)) {
        return ['group' => 'unclassified', 'reason' => 'unknown_tier'];
    }
    return ['group' => $tier, 'reason' => OFFER_PLACEMENTS[$placement] ? 'not_decline_eligible' : ''];
}
