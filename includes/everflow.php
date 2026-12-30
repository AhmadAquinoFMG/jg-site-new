<?php

/**
 * Everflow offer routing.
 *
 * One place that answers "which Everflow offer does this visitor belong to?",
 * so the click (index.php -> assets/js/tracking/everflow.js) and the conversion
 * (thank-you.php) can never disagree and fire against different offers.
 *
 * This site serves a single offer (config.php ['everflow']['offer_id'], 1072),
 * so the only question is whether the visitor is attributed at all.
 */

/**
 * Everflow affiliate credited with every decline-offerwall click (1071, Organic
 * Traffic), whoever the visitor's publisher was. The publisher rides sub10
 * instead (everflow_offerwall_sub10()).
 */
const OFFERWALL_EF_AFFILIATE_ID = '1071';

/**
 * Everflow's link code for OFFERWALL_EF_AFFILIATE_ID: the first path segment of
 * every link it generates for 1071 (https://<domain>/2PLFG38/<offer code>/).
 * The configured offerwall cta_links are these same links, stored statically.
 * Checked 2026-12-23: Everflow's generated 1071 links for offers 96 and 135
 * equal their configured cta_links path for path.
 */
const OFFERWALL_EF_AFFILIATE_CODE = '2PLFG38';

/**
 * Resolve the Everflow offer id for an affid.
 *
 * @param  string|null $affid  Raw ?affid= value (or the one stashed at submit).
 * @param  array       $cfg    config.php ['everflow'] block.
 * @param  string|null $oid    The link's ?oid=. Ignored: the site's one offer
 *                             always wins. Kept so existing callers still work.
 * @return string|null         Offer id, or null when the visitor must not be
 *                             sent to Everflow at all (no/blank affid, or no
 *                             offer configured).
 */
function everflow_offer_for_affid(?string $affid, array $cfg, ?string $oid = null): ?string
{
    $affid = trim((string) $affid);
    if ($affid === '') {
        return null;    // unattributed traffic — Everflow stays untouched
    }

    $offerId = trim((string) ($cfg['offer_id'] ?? ''));

    return $offerId !== '' ? $offerId : null;
}

/**
 * Generate an Everflow tracking link for an offer, credited to an affiliate
 * (offerwall.php always passes OFFERWALL_EF_AFFILIATE_ID).
 *
 * POSTs to the Network API's tracking-link endpoint with
 * network_offer_id / network_affiliate_id and is_redirect_link=true, and returns
 * the "url" it hands back. Cached on disk per offer+affid — the link for a pair
 * never changes — so the wall costs one API call per pair per TTL, not one per
 * view. Failures are cached for a shorter TTL so an outage doesn't stall every
 * page on the timeout.
 *
 * @param  string|int  $offerId Everflow network_offer_id.
 * @param  string|null $affid   network_affiliate_id to credit.
 * @param  array       $cfg     config.php ['everflow'] block.
 * @return string|null          Tracking URL, or null when the caller should
 *                              fall back to its static link (no key, no/bad
 *                              affid, API failure).
 */
function everflow_tracking_link(string|int $offerId, ?string $affid, array $cfg): ?string
{
    return everflow_tracking_link_result($offerId, $affid, $cfg)['url'];
}

/**
 * everflow_tracking_link() with the reason a link could not be generated, so
 * the offerwall can report WHY a card fell back instead of a bare
 * "generation_failed". A cached failure keeps the reason it was cached with.
 *
 * failure: '' (url set) | no_api_key | invalid_ids | curl_unavailable |
 *          timeout | network_error | http_<status> | invalid_response |
 *          unknown (a failure cached before reasons were recorded)
 *
 * None of these proves the destination is broken for every visitor: this is
 * the server's call to Everflow's API, not a visit to the link.
 *
 * @return array{url:?string,failure:string,cached:bool}
 */
function everflow_tracking_link_result(string|int $offerId, ?string $affid, array $cfg): array
{
    $offerId = trim((string) $offerId);
    $affid   = trim((string) $affid);
    $apiKey  = (string) ($cfg['api_key'] ?? '');

    if ($apiKey === '') {
        return ['url' => null, 'failure' => 'no_api_key', 'cached' => false];
    }
    // Both ids are integers on Everflow's side. Requiring digits also keeps the
    // cache filename below safe from anything a visitor puts in ?affid=.
    if (!ctype_digit($offerId) || !ctype_digit($affid)) {
        return ['url' => null, 'failure' => 'invalid_ids', 'cached' => false];
    }

    $cacheDir  = rtrim((string) ($cfg['link_cache_dir'] ?? ''), '/\\');
    $cacheFile = $cacheDir !== '' ? $cacheDir . "/link-{$offerId}-{$affid}.json" : null;

    if ($cacheFile !== null && is_file($cacheFile)) {
        $cached = json_decode((string) @file_get_contents($cacheFile), true);
        if (is_array($cached)) {
            $ttl = isset($cached['url'])
                ? (int) ($cfg['link_cache_ttl'] ?? 86400)
                : (int) ($cfg['link_failure_ttl'] ?? 300);
            if (time() - (int) ($cached['ts'] ?? 0) < $ttl) {
                $url = is_string($cached['url'] ?? null) ? $cached['url'] : null;
                return [
                    'url' => $url,
                    'failure' => $url !== null ? '' : (is_string($cached['failure'] ?? null) ? $cached['failure'] : 'unknown'),
                    'cached' => true,
                ];
            }
        }
    }

    $result = everflow_request_tracking_link_result($offerId, $affid, $apiKey, $cfg);

    if ($cacheFile !== null) {
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }
        @file_put_contents(
            $cacheFile,
            json_encode(
                ['ts' => time()] + ($result['url'] !== null ? ['url' => $result['url']] : ['failure' => $result['failure']]),
                JSON_UNESCAPED_SLASHES
            ),
            LOCK_EX
        );
    }

    return $result + ['cached' => false];
}

/** One uncached call to the tracking-link endpoint. Never throws. */
function everflow_request_tracking_link(string $offerId, string $affid, string $apiKey, array $cfg): ?string
{
    return everflow_request_tracking_link_result($offerId, $affid, $apiKey, $cfg)['url'];
}

/** @return array{url:?string,failure:string} See everflow_tracking_link_result(). */
function everflow_request_tracking_link_result(string $offerId, string $affid, string $apiKey, array $cfg): array
{
    if (!function_exists('curl_init')) {
        if (function_exists('app_log')) {
            app_log('warning', 'everflow', 'tracking_link_failed', ['offer' => $offerId, 'error' => 'curl_unavailable']);
        }
        return ['url' => null, 'failure' => 'curl_unavailable'];
    }

    $ch = curl_init((string) ($cfg['api_endpoint'] ?? 'https://api.eflow.team/v1/networks/tracking/offers/clicks'));
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode([
            'network_offer_id'     => (int) $offerId,
            'network_affiliate_id' => (int) $affid,
            'is_redirect_link'     => true,
        ]),
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'X-Eflow-API-Key: ' . $apiKey,
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => max(1, (int) ($cfg['api_timeout'] ?? 3)),
        CURLOPT_CONNECTTIMEOUT => 2,
    ]);
    // Windows PHP ships without a CA bundle; trust the OS store instead (also
    // covers antivirus HTTPS inspection on dev machines). Linux uses its own.
    if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
        curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
    }
    $resp   = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errno  = curl_errno($ch);

    $decoded = is_string($resp) ? json_decode($resp, true) : null;
    $url     = is_array($decoded) ? trim((string) ($decoded['url'] ?? '')) : '';

    if ($status !== 200 || !everflow_link_is_valid($url)) {
        $providerError = $errno === 0 && $status !== 200 ? everflow_api_error_code($decoded) : '';
        $failure = match (true) {
            $errno === 28 => 'timeout',                 // CURLE_OPERATION_TIMEDOUT
            $errno !== 0 => 'network_error',
            $status !== 200 => 'http_' . $status . ($providerError !== '' ? '_' . $providerError : ''),
            default => 'invalid_response',            // 200 without an https url
        };
        if (function_exists('app_log')) {
            // Codes only: the raw response body is never logged.
            app_log('warning', 'everflow', 'tracking_link_failed', [
                'offer'   => $offerId,
                'affid'   => $affid,
                'status'  => $status,
                'curl'    => $errno,
                'failure' => $failure,
            ]);
        }
        return ['url' => null, 'failure' => $failure];
    }

    return ['url' => $url, 'failure' => ''];
}

/**
 * A fixed, nonpersonal code for a known Everflow API error body, '' for any
 * other. Only these codes leave this function: the message itself is never
 * logged or sent to analytics.
 *
 *   affiliate_not_approved  {"error":"The affiliate can't run this offer"}:
 *                           the offer is private and the affiliate is not on
 *                           its visible list (a configuration issue in
 *                           Everflow, not a malformed request or a regional
 *                           block)
 */
function everflow_api_error_code(mixed $decoded): string
{
    $message = is_array($decoded) ? ($decoded['error'] ?? $decoded['Error'] ?? '') : '';
    if (!is_string($message)) {
        return '';
    }
    $message = strtolower(str_replace(['’', "\u{2018}"], "'", $message));
    return match (true) {
        str_contains($message, "affiliate can't run this offer"),
        str_contains($message, 'affiliate cannot run this offer') => 'affiliate_not_approved',
        default => '',
    };
}

/**
 * True when a configured link is Everflow's link for OFFERWALL_EF_AFFILIATE_ID
 * (first path segment OFFERWALL_EF_AFFILIATE_CODE): the static copy of the
 * link generation would return, so it shares that link's approval.
 */
function everflow_link_is_offerwall_affiliate(string $url): bool
{
    $segments = explode('/', trim((string) parse_url($url, PHP_URL_PATH), '/'));
    return ($segments[0] ?? '') === OFFERWALL_EF_AFFILIATE_CODE;
}

/**
 * Structural check only (nothing is fetched): an absolute https URL with a
 * host and no whitespace or credentials. Applied to generated links and to
 * configured fallback / static links alike.
 */
function everflow_link_is_valid(string $url): bool
{
    if ($url === '' || preg_match('/\s/', $url) === 1) {
        return false;
    }
    $parts = parse_url($url);
    return is_array($parts)
        && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
        && (string) ($parts['host'] ?? '') !== ''
        && !isset($parts['user'])
        && !isset($parts['pass']);
}

/**
 * Offerwall card links: the 1071 tracking link for each campaign with an
 * 'ef_offer_id', else the campaign's own static cta_link. Campaigns that opt
 * into show_without_link display an unavailable status when no link is found.
 */
function everflow_offerwall_links(array $campaigns, array $cfg): array
{
    return everflow_offerwall_renderable(everflow_offerwall_annotate($campaigns, $cfg));
}

/**
 * Resolve every campaign's link without filtering, recording where it came
 * from (offer-link diagnostics; nothing here visits a link):
 *
 *   link_source           everflow_generated  Everflow generated it for this
 *                                             ef_offer_id + affiliate 1071
 *                         configured_fallback ef_offer_id set, generation failed,
 *                                             the static cta_link is used
 *                         configured_static   no ef_offer_id; static cta_link
 *                         none                no usable link at all
 *   link_reason           no_api_key | generation_failed | no_link_configured |
 *                         invalid_configured_link | affiliate_not_approved
 *                         (Everflow refused 1071 for the offer, and the
 *                         configured link is that same 1071 link) | ''
 *   link_failure          why generation failed (everflow_tracking_link_result():
 *                         timeout, http_<status>, ...), '' otherwise
 *   destination_offer_id  the ef_offer_id, ONLY for everflow_generated. A static
 *                         or fallback link's offer is not verifiable without
 *                         visiting it, so it is left '' rather than guessed.
 *
 * The approved fallback is the campaign's own configured cta_link (the link the
 * wall used before generation existed). A configured link that is not a valid
 * https URL is never rendered as actionable: the card is hidden, or shown as
 * unavailable when it opts in with show_without_link.
 */
function everflow_offerwall_annotate(array $campaigns, array $cfg): array
{
    foreach ($campaigns as &$campaign) {
        $configured = trim((string) ($campaign['cta_link'] ?? ''));
        $static = everflow_link_is_valid($configured) ? $configured : '';
        $invalid = $configured !== '' && $static === '';
        $campaign['destination_offer_id'] = '';
        $campaign['link_reason'] = '';
        $campaign['link_failure'] = '';
        if (isset($campaign['ef_offer_id'])) {
            $generated = everflow_tracking_link_result($campaign['ef_offer_id'], OFFERWALL_EF_AFFILIATE_ID, $cfg);
            if ($generated['url'] !== null) {
                $campaign['cta_link'] = $generated['url'];
                $campaign['link_source'] = 'everflow_generated';
                $campaign['destination_offer_id'] = (string) $campaign['ef_offer_id'];
                continue;
            }
            $campaign['link_reason'] = $generated['failure'] === 'no_api_key' ? 'no_api_key' : 'generation_failed';
            $campaign['link_failure'] = $generated['failure'];
            // Everflow refused this affiliate for this offer. A configured 1071
            // link for it is the same link, refused the same way: it is not an
            // approved fallback, so the card has no usable destination. It comes
            // back on its own once Everflow approves the affiliate (the refusal
            // is cached for link_failure_ttl only).
            if ($static !== '' && str_ends_with($generated['failure'], '_affiliate_not_approved')
                && everflow_link_is_offerwall_affiliate($static)) {
                $static = '';
                $campaign['link_reason'] = 'affiliate_not_approved';
            }
            $campaign['cta_link'] = $static;
            $campaign['link_source'] = $static !== '' ? 'configured_fallback' : 'none';
            if ($static === '' && $invalid) {
                $campaign['link_reason'] = 'invalid_configured_link';
            }
        } else {
            $campaign['cta_link'] = $static;
            $campaign['link_source'] = $static !== '' ? 'configured_static' : 'none';
            $campaign['link_reason'] = $static !== '' ? '' : ($invalid ? 'invalid_configured_link' : 'no_link_configured');
        }
    }
    unset($campaign);

    return $campaigns;
}

/**
 * Counts over annotated candidates (everflow_offerwall_annotate()), and the
 * affected offers as "<card id>:<reason>". candidates = usable + unusable;
 * unusable = cards with no usable destination, whether shown as unavailable
 * or hidden (hidden is that subset). A fallback is still usable and still
 * rendered; it is listed so a failing generation is visible. Nothing here can
 * tell a regional/VPN-restricted destination from a broken one — no link is
 * ever visited — so neither is ever reported as broken.
 */
function everflow_offerwall_link_diagnostics(array $annotated): array
{
    $diag = ['candidates' => count($annotated), 'rendered' => 0, 'usable' => 0, 'unusable' => 0,
             'hidden' => 0, 'generated' => 0, 'fallback' => 0, 'affected' => [], 'failures' => []];
    foreach ($annotated as $campaign) {
        $id = (string) ($campaign['id'] ?? '');
        $hasLink = trim((string) ($campaign['cta_link'] ?? '')) !== '';
        $source = (string) ($campaign['link_source'] ?? '');
        $reason = (string) ($campaign['link_reason'] ?? '');
        $failure = (string) ($campaign['link_failure'] ?? '');
        if ($failure !== '') {
            $diag['failures'][] = $id . ':' . $failure;   // e.g. usa_grants:http_422
        }
        if ($hasLink) {
            $diag['rendered']++;
            $diag['usable']++;
        } elseif (($campaign['show_without_link'] ?? false) === true) {
            $diag['rendered']++;
            $diag['unusable']++;
            $diag['affected'][] = $id . ':unusable_' . ($reason ?: 'no_link');
        } else {
            // No usable destination either way; hidden is the subset not shown.
            $diag['unusable']++;
            $diag['hidden']++;
            $diag['affected'][] = $id . ':hidden_' . ($reason ?: 'no_link');
        }
        if ($source === 'everflow_generated') {
            $diag['generated']++;
        } elseif ($source === 'configured_fallback') {
            $diag['fallback']++;
            $diag['affected'][] = $id . ':fallback_' . $reason;
        }
    }
    return $diag;
}

/** Cards that render: a link, or an opted-in "Temporarily unavailable" card. */
function everflow_offerwall_renderable(array $campaigns): array
{
    return array_values(array_filter(
        $campaigns,
        static fn(array $campaign): bool => trim((string) ($campaign['cta_link'] ?? '')) !== ''
            || ($campaign['show_without_link'] ?? false) === true
    ));
}

/**
 * sub10 for every outbound offerwall Everflow link: "<affid>_<partner name>",
 * e.g. 705_Green_Bamboo, or just the affid when the name can't be had. Null
 * (send no sub10) unless affid is 1-9 digits and above 0, which rejects blanks,
 * 0 and unfilled macros such as {affid}.
 */
function everflow_offerwall_sub10(?string $affid, array $cfg): ?string
{
    if (!preg_match('/^[0-9]{1,9}\z/', (string) $affid) || (int) $affid === 0) {
        return null;
    }
    $affid = (string) (int) $affid;     // 0705 -> 705, one cache file per affiliate
    $name  = everflow_affiliate_name($affid, $cfg);

    return $name !== null ? $affid . '_' . $name : $affid;
}

/**
 * Make an affiliate name sub-safe: each run of non letters/digits becomes one
 * "_", underscores are trimmed, and the result is capped at 60 characters.
 * "Green Bamboo" -> Green_Bamboo, "web IT d.o.o." -> web_IT_d_o_o.
 */
function everflow_sub10_name(string $name): string
{
    $name = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', $name), '_');

    return rtrim(substr($name, 0, 60), '_');
}

/**
 * The affiliate's name from Everflow (GET /v1/networks/affiliates/{affid}),
 * already formatted by everflow_sub10_name(). Cached on disk next to the
 * tracking links: 24 hours for a name, 5 minutes for a failure. Null on any
 * failure; never throws.
 */
function everflow_affiliate_name(string $affid, array $cfg): ?string
{
    $apiKey = (string) ($cfg['api_key'] ?? '');
    if ($apiKey === '' || !ctype_digit($affid)) {
        return null;
    }

    $cacheDir  = rtrim((string) ($cfg['link_cache_dir'] ?? ''), '/\\');
    $cacheFile = $cacheDir !== '' ? $cacheDir . "/affiliate-{$affid}.json" : null;

    if ($cacheFile !== null && is_file($cacheFile)) {
        $cached = json_decode((string) @file_get_contents($cacheFile), true);
        if (is_array($cached)) {
            $ttl = isset($cached['name']) ? 86400 : 300;
            if (time() - (int) ($cached['ts'] ?? 0) < $ttl) {
                return $cached['name'] ?? null;
            }
        }
    }

    try {
        $name = everflow_request_affiliate_name($affid, $apiKey, $cfg);
    } catch (\Throwable) {
        $name = null;
    }

    if ($cacheFile !== null) {
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }
        @file_put_contents(
            $cacheFile,
            json_encode(['ts' => time()] + ($name !== null ? ['name' => $name] : []), JSON_UNESCAPED_SLASHES),
            LOCK_EX
        );
    }

    return $name;
}

/** One uncached affiliate lookup. Logs only the affid and HTTP status on failure. */
function everflow_request_affiliate_name(string $affid, string $apiKey, array $cfg): ?string
{
    $status = 0;
    $name   = '';
    if (function_exists('curl_init')) {
        $base = (string) ($cfg['affiliate_api_endpoint'] ?? 'https://api.eflow.team/v1/networks/affiliates/');
        $ch = curl_init(rtrim($base, '/') . '/' . $affid);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER     => ['X-Eflow-API-Key: ' . $apiKey],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => max(1, (int) ($cfg['api_timeout'] ?? 3)),
            CURLOPT_CONNECTTIMEOUT => 2,
        ]);
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
            curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        }
        $resp   = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        $decoded = is_string($resp) ? json_decode($resp, true) : null;
        $name    = is_array($decoded) && is_string($decoded['name'] ?? null)
            ? everflow_sub10_name($decoded['name'])
            : '';
    }

    if ($status !== 200 || $name === '') {
        if (function_exists('app_log')) {
            app_log('warning', 'everflow', 'affiliate_name_failed', ['affid' => $affid, 'status' => $status]);
        }
        return null;
    }

    return $name;
}
