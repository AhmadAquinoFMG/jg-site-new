# Decline-offer routing and offer analytics (tracking version `ow1`)

How a submission becomes a thank-you page, an offerwall, and offer analytics
that can be trusted. Code: `includes/routing-state.php`, `submit.php`,
`thank-you.php`, `offerwall.php`, `assets/js/offer-context.js`,
`assets/js/decline-options.js`, `assets/js/offerwall.js`,
`includes/everflow.php`, `includes/analytics.php`.

Ported from the main JG Debt Relief site on 2026-12-31 and adapted to this
site's single Everflow offer (1072). Not ported: the Slack attribution alerts.

## 1. Routing

```
submit.php
  lead_routing_decision()  verified debt only -> tier + decline_offer
  routing_state_build()    + routing_id, source campaign, is_test, savings
  routing_state_store()    $_SESSION['routing_states'][routing_id]  (newest 5)
  redirect                 thank-you.php?...&rid=<routing_id>[&rs=<signed copy>]
thank-you.php
  routing_state_resolve()  session copy, else signed ?rs=, else missing/invalid/expired
offerwall.php
  routing_state_resolve()  same, via the ?rid=/?rs= the thank-you page put on its URL
```

Qualification (`tier`) and decline-offer eligibility (`decline_offer`) are
separate fields. `tier = decline` always sets `decline_offer`. Since
2026-12-30 `tier = unverified` ($0 or no credit read) also sets it when the
visitor's step-1 answer is in `lead_routing.unverified_offerwall_debt`
(default `Less than $10,000`); the tier, buyer, branding and DID stay JG's.
Its offer events report `routing_tier=unverified` with `placement_group=decline`.

| State on thank-you | Copy | Savings | View offers / auto-open |
|---|---|---|---|
| `qualified` | pre-qualified | from this state only | no |
| `decline` (eligible) | neutral | no | yes |
| `unverified` + answered "Less than $10,000" | neutral, JG branding | no | yes |
| `unverified` (other answers), `student`, `bot` | as before | `bot` only (disguise) | no |
| missing / invalid / expired (`unknown`) | neutral | no | no |

`?route=`, `?decline=`, the session-wide `prequal_savings` and `student_debt`
keys, and URL attribution never decide anything. URL values that disagree with
the state are reported in `state_conflicts`.

The offerwall still renders for a visit without a trusted state (it is
reachable directly), but every display without a trusted state is
`unclassified` and never counts toward decline metrics.

**Placement group** is the trusted routing outcome, never the card location:

| `placement_group` | When |
|---|---|
| `decline` | trusted state with `decline_offer = true` |
| `qualified`, `unverified`, `bot`, `student`, `incharge` | trusted state with that tier. On an offer placement the reason is `not_decline_eligible` (the lead was never sent there; e.g. someone edited a thank-you URL into an offerwall URL) |
| `unclassified` | no trusted state (`routing_state_<status>`), unknown placement or unknown tier |

There is no manual-only branch: the offerwall is linked only from the decline
thank-you page. **Placement** is the physical location: `thank_you_page`
(routing decision), `thank_you_decline_cta` (View offers), `offerwall_page`
(page-level offerwall events), `offerwall_main`, `offerwall_sponsored`,
`offerwall_student` (cards). Both come from one mapping
(`OFFER_PLACEMENTS`, `offer_placement_group()`), used by events and keys alike.

## 2. Source campaign attribution

Source campaign = the Everflow offer the landing click was recorded under.
This site has one, **1072** (config `['everflow']['offer_id']`), used for any
visit with an affid by `assets/js/tracking/everflow.js` and
`everflow_offer_for_affid()`.
`ef_transaction_id` belongs to that click, and so does the LeadProsper
conversion. `decline_offerwall_cta_url()` already names the same offer in
partner `sub9`. Any other `?oid=` is only what the inbound link claimed: it is
kept in `source_campaign_claimed` and never used as the source.

Destination offers are the offerwall cards' own Everflow offers (`ef_offer_id`
in `includes/offerwall-campaigns.php`). The two id spaces never share a field;
the tests assert no destination id is a configured source.

| `source_campaign_status` | Meaning | `source_campaign_id` |
|---|---|---|
| `verified` | `?oid=` equals the click offer | 1072 |
| `derived` | no `?oid=` (reason `''`), or a different one (`oid_not_click_offer`, e.g. `?oid=915`: click and conversion are still on 1072; `source_campaign_claimed=915`) | 1072 |
| `missing` / `invalid` | no affid (no click was fired); unfilled macro or non-numeric affid/oid | `unknown` |
| `unresolved` | resolved offer is not a configured source campaign | `unknown` |
| `unbound` | offerwall visit with no trusted state; URL-only resolution in `source_campaign_claimed` | `unknown` |

The source is recomputed from the state's bound attribution each time a state
is resolved, so a state stored under an older rule reports the current one.

Attribution is bound at submit. On the offerwall, a session state supplies
every attribution key and a signed state supplies affid, oid and
ef_transaction_id; CTA sub7/sub8/sub9 and sub10 are built from those, not
from the visible URL.

## 3. Navigation

`navigation_id`: 16 hex characters, created by the thank-you page per
navigation. Before navigating it writes a record to localStorage (same origin,
so the new tab sees it; sessionStorage is per tab and is never relied on to
cross tabs):

```
jg_ow_nav_<navigation_id> = { rid, src: auto|manual, mode: auto|new_tab|same_tab, ts, state }

state  pending -> completed       offerwall validated it (routing_id, < 10 min, src)
       pending -> invalid_state   offerwall found it but validation failed
       pending -> timed_out       source: still pending after 4 s (manual) / 5 s (auto)
       pending -> blocked         source: window.open returned no window
       pending -> closed          source: the opened window closed before completing
       timed_out|blocked|closed -> late_completed   the destination arrived after all
```

**One terminal `ow_handshake_result` per navigation_id.** Only the side that
moves the record out of `pending` emits it: the offerwall for `completed` /
`invalid_state` (this covers same-tab navigation, where the thank-you page is
gone), the thank-you page for `timed_out` / `blocked` / `closed`. Storage that
cannot be written gives `not_applicable` (`storage_unavailable`) at once.
Reloads, back/forward, duplicate script loads and a second tab on the same link
never emit a second terminal. No postMessage is used, so there is no message
origin to validate. The "sender" is validated by the record: its routing_id must
equal the page's trusted state, its age must be under 10 minutes, and its source
must be `auto` or `manual`.

`window.open` is called without the `noopener` feature so a blocked popup is
detectable (it returns null); `opener` is cleared on the new window at once. The
offerwall is same-origin, so this exposes nothing.

| `navigation_source` | When |
|---|---|
| `manual` / `auto` | a validated record (`navigation_handshake` = `completed`, `late` or `repeat`) |
| `unattributed` | no `?nav=` but a trusted routing state (the wall was reached from the thank-you link without the handshake, e.g. tapped before JS primed it) |
| `direct` | no `?nav=` and no routing state |
| `unknown` | `no_pending_navigation` (other browser context, cleared storage, copied link), `navigation_expired`, `routing_mismatch`, `bad_pending_source`, `malformed_navigation_id`, `navigation_already_used` (second tab on the same link) |

`navigation_entry` is `navigate`, `reload`, `back_forward` or `repeat` (the
same navigation shown again in the same tab). `nav_src` on the URL is recorded
as `navigation_claimed` and decides nothing.

Manual action: "View offers" is a real link (works without JS) to a new tab.
Anything short of `completed` (blocked, timed out, closed, storage
unavailable) reveals "Open offers in this tab instead". The automatic opening
runs once per routing_id per tab, 1.5 s after load. It has no user gesture, so
most browsers block it; that is recorded as `blocked`, the fallback link shows
at once, and manual navigation stays available. No analytics call is awaited
before any navigation, and a failing tracker changes nothing.

## 4. Events

Common properties on every `ow_*` event:

| Property | Notes |
|---|---|
| `site` | `jg_bid_on_calls` (the main site, on the same Umami website, sends `jgdebtrelief`) |
| `tracking_version` | `ow1` |
| `environment`, `environment_reason` | section 6 |
| `is_test`, `test_reason` | section 6. `is_test` is always exactly "scope is test" |
| `routing_id` | `''` without a trusted state |
| `source_campaign_id`, `source_campaign_status` | section 2 |
| `placement`, `placement_group` | section 1 |
| `report_key` | section 5 |

| Event | Page | Fires | Extra properties |
|---|---|---|---|
| `ow_routing_decision` | thank-you | once per routing_id per tab (every load without one); placement `thank_you_page` | `routing_tier`, `decline_eligible`, `state_status`, `state_reason`, `state_conflicts`, `source_campaign_reason`, `source_campaign_claimed` |
| `ow_destination_init` | thank-you | automatic opening attempted | `navigation_id`, `open_mode=auto`, `handshake` = `pending` / `blocked` / `not_applicable` |
| `ow_manual_activate` | thank-you | every View offers activation (click, middle click) | `navigation_id`, `open_mode` = `new_tab` / `same_tab`, `trigger`, `handshake` = `pending` / `not_applicable` |
| `ow_handshake_result` | either | exactly once per navigation_id (section 3) | `navigation_id`, `initiator` = `auto` / `manual`, `open_mode`, `outcome` = `completed` / `timed_out` / `blocked` / `closed` / `invalid_state` / `not_applicable`, `outcome_reason`, `emitter` = `source` / `destination`, `elapsed_ms` |
| `ow_view` | offerwall | once per display, only while the tab is visible; a bfcache restore is a new display | `navigation_*` (incl. `navigation_handshake`), `offerwall_view_id`, `routing_tier`, `placement_reason`, `state_*`, `cards_rendered`, `cards_usable`, `links_*`, `impression_support` |
| `ow_impression` | offerwall | once per display per usable card (offer + placement) | card properties |
| `ow_click` | offerwall | every CTA activation, repeats included | card properties + `click_seq`, `impression_matched`, `first_matched_click`, `trigger` |

Card properties: `decline_offer_id` (card id), `destination_offer_id` (only
when Everflow generated the link for that offer, so it is verified),
`placement`, `placement_group`, `offer_position`, `link_source`.

`ow_click` semantics, per offer + placement within one display
(`offerwall_view_id`):

- `impression_matched = true` only if that card's `ow_impression` already
  fired in this display (same offer, placement, scope, source and group, since
  they share the display's context).
- `first_matched_click = true` on the first matched click only. Repeat clicks
  and clicks before the impression stay as rows (`click_seq` counts all) but
  never add to matched clicks.
- A click on a card with no usable link is not an offer activation and sends
  nothing.

**Impression rule:** at least 50% of a usable card in the viewport for at
least 1 s continuously, with the tab visible, after `ow_view`. A card with no
link is never an impression. No IntersectionObserver means no impressions
(`impression_support=false`); impressions are never derived from pageviews or
configured card counts.

**Delivery:** events go through `window.jgTrack` to the Umami tracker, which
sends them itself; offer CTAs are plain links and are never delayed for
analytics. A click made before the deferred Umami tag has loaded (the first
few hundred ms) is queued in the page and is lost if that click navigates
away. This is a known, small undercount of `ow_click` (not of impressions).

**Which stream to report from.** `ow_*` is the reporting stream for offerwall
displays, impressions, clicks and CTR from 2026-12-22 onward. The legacy
`event_view_offerwall`, `event_offer_impression` (any intersection, once per
page load, unusable cards included) and `event_offer_click` (no repeats
distinction) keep firing unchanged for `bin/funnel-slack-report.php` and
continuity with earlier dates. They count the same displays under different
rules: never add the two streams, and never mix them in one ratio. Compare
them only side by side, to watch the overlap.

## 5. Report key and CTR

```
<tracking_version>|<live|test>|<source_campaign_id>|<offer>|<placement_group>.<placement>
ow1|live|1072|five_k_funds|decline.offerwall_main
```

`<offer>` is the card id (`offerwall` for page-level events). The group is in
the last segment so an unclassified or qualified display can never share a key
with a decline one, even when both have source `unknown`. The format is
unchanged; only the values that feed it changed.

Per key:

- **impressions** = count of `ow_impression`
- **total clicks** = count of `ow_click` (repeats included)
- **matched clicked displays** = count of `ow_click` with `first_matched_click = true`
- **unmatched clicks** = `ow_click` with `impression_matched = false` (kept, never in CTR)
- **CTR** = matched clicked displays / impressions

Site or campaign CTR = sum of matched / sum of impressions over the keys in
scope. Never average per-offer CTRs. Decline CTR uses only `live` keys ending
`|decline.*`.

## 6. Production and test separation

- Umami website `40f1f6d9-80c1-49cf-b6ef-0280ac052f83` (config `['umami']`, the
  same id as `bin/funnel-slack-report.php`).
- `environment = production` only on an exact host in
  `OFFER_ANALYTICS_PRODUCTION_HOSTS` (empty by default, so everything reports
  `test` until it is set), by host alone: `APP_ENV` is not consulted, so a
  staging host is always test whatever its `.env`
  says. Loopback or `.local` / `.test` hosts are `local`; anything else is
  `nonproduction`. `environment_reason` says why: `host_not_production`,
  `loopback_host`, `no_host` (`app_env_not_production` exists only in data
  before 2026-12-30).
- One decision, made once on the server (`offer_analytics_context()`) and
  normalised once in the browser (`assets/js/offer-context.js`), feeds
  `environment`, `is_test`, `test_reason` and the key's scope on every event:

  | `test_reason` | Meaning |
  |---|---|
  | `''` | live: production environment, trusted flag strictly false |
  | `test_lead` | the trusted state is QA: `?test=<TEST_MODE_TOKEN>`, a `TEST_MODE_AFFIDS` affid, or `lp_mode=test` on replays |
  | `test_request` | no trusted state, and this request is QA |
  | `invalid_test_flag` | the flag is not a strict boolean (`true/1/"1"/"true"`, `false/0/"0"/"false"`); never treated as live |
  | `environment_nonproduction` / `environment_local` | not the production environment |
  | `automation` | browser only: `navigator.webdriver`. The browser can only downgrade live to test, never upgrade |

  `is_test = (scope == test)`, so an event's `is_test` and its key can never
  disagree.
- Test and nonproduction events are still sent (diagnostics) but always carry
  `test` in the key.
- The Umami `beforeSend` hook keeps only allowlisted URL params (utm_*, affid,
  oid, source_id, sub1-10, lp_subid1-6, route, decline, rid, nav, nav_src).
  Names, contact details, DOB, IP, user agent, click ids, ef_transaction_id,
  lead_id, the signed token and the QA token are dropped. Event properties
  never contain personal data.

## 7. Offer-link diagnostics

`everflow_offerwall_annotate()` resolves each candidate card:

1. **Primary:** the Everflow API generates a tracking link for the card's
   `ef_offer_id` credited to affiliate 1071. Success gives `everflow_generated`
   and `destination_offer_id = ef_offer_id`.
2. **Approved fallback:** the card's own configured `cta_link`, used only if it
   is a valid https URL (structural check; nothing is fetched). This gives
   `configured_fallback`, reason `generation_failed` (or `no_api_key`), and the
   failure detail in `link_failure`: `timeout`, `network_error`,
   `http_<status>` (plus a fixed provider code when Everflow's error is a
   known one, e.g. `http_400_affiliate_not_approved`; the response body itself
   is never logged or sent), `invalid_response`, `curl_unavailable`,
   `invalid_ids`, or `unknown` for a failure cached before details were
   recorded. Failures are
   cached for `EVERFLOW_LINK_FAILURE_TTL` (300 s) with their detail.
   `destination_offer_id` is left empty: a fallback's destination is not
   verifiable without visiting it.
3. **No approved usable link:** never actionable. The card is hidden, or shown
   as "Temporarily unavailable" when it opts in with `show_without_link`.
   Reasons: `generation_failed`, `no_link_configured`,
   `invalid_configured_link`, `affiliate_not_approved`.

**`affiliate_not_approved`.** The configured `cta_link`s are Everflow's 1071
links stored statically (first path segment `2PLFG38`,
`OFFERWALL_EF_AFFILIATE_CODE`; for offers 96 and 135 the generated link equals
the configured one). When Everflow answers `400 "The affiliate can't run this
offer"`, that same 1071 link is refused too, so it is not an approved fallback:
the card is hidden (`<id>:hidden_affiliate_not_approved`) and counted unusable.
A configured link for a different affiliate is unaffected. The refusal is
cached for 300 s only, so the card returns by itself once Everflow approves
1071 for the offer.

**USA Grants (offer 140), checked 2026-12-23 against the Everflow API:** the
offer is `private`; its visible affiliates are 1024, 995, 920, 1192, 825, 940
and 989, not 1071. Generation for 140/1071 returns
`400 {"error":"The affiliate can't run this offer"}`; the same request shape for
96/1071 and 135/1071 returns 200. So the 400 is an Everflow approval setting,
not a malformed request, not a regional block, and not something code can fix.
Fix: in Everflow, make offer 140 visible to (approve) affiliate 1071, or decide
that USA Grants leaves the wall.

**Counts.** All are derived from the same resolved list:
`links_candidates = links_usable + links_unusable`; `links_unusable` counts
every card without a usable destination, `links_hidden` the subset not shown;
`links_rendered = links_usable + links_unusable - links_hidden`.

`ow_view` carries counts derived from the resolved cards (`links_candidates`,
`links_rendered`, `links_usable`, `links_unusable`, `links_hidden`,
`links_generated`, `links_fallback`), the affected ids (`<id>:<reason>`) and
`links_failures` (`<id>:<failure detail>`), next to `cards_rendered` /
`cards_usable` counted from the page itself. The server logs
`offerwall/offer_links_degraded` and `everflow/tracking_link_failed` (with
`failure`). This is the server's API call, not a visit to the destination, so
neither a failure here nor a failure when you open the link from your own
location proves the link is broken for visitors (offers can be geo-restricted).

## 8. Configuration

| Env | Default | Purpose |
|---|---|---|
| `ROUTING_STATE_KEY` | *(empty)* | HMAC key for the signed `?rs=` copy. Empty = session only: a visitor whose session is lost sees the neutral page. |
| `ROUTING_STATE_TTL` | `86400` | State lifetime, seconds |
| `OFFER_ANALYTICS_PRODUCTION_HOSTS` | *(empty)* | Exact hosts allowed to report `live`, comma-separated. **Set this on the live server.** |
| `APP_ENV` | `production` | Not used for offer analytics (the host decides). Outside the production host, anything but `production` adds exception detail to `submit.php` error responses; the production host never shows it. |

## 9. Tests (mocked; no leads, no live analytics, no affiliate URLs)

```
php  tools/test-routing-state.php          state, signing, source campaigns, strict flags, context, key, groups
php  tools/test-decline-routing-pages.php  thank-you + offerwall rendered per campaign, route, env (incl. staging host); link fallback
php  tools/test-everflow-link-errors.php   link generation against a local mock API: request shape, failure codes, resolution
php  tools/test-offerwall-everflow.php     1071 links only, sub10 name lookup
node tools/test-offerwall-sub10.mjs        sub10 set on click
node tools/test-offer-navigation.mjs       handshake outcomes, labeling, impressions, clicks, CTR, groups
node tools/test-umami-scrub.mjs            URL allowlist
```

The page test takes a section name (`campaign`, `tiers`, `state`, `staging`,
`links`), so the sections can run side by side.

## 10. Read-only production verification

Use only observation: the next legitimate journey, an ordinary browser on the
live site's public pages and read-only Umami queries. Do not submit leads or
generate events to verify this. Local test success is not production
verification.

1. **Environment.** Decided by host; `appEnv` in the page source does not
   matter for these events.
2. View source of `https://<live host>/offerwall.php` (a direct visit,
   no state): `#offerwall-analytics` has `"environment":"production"`,
   `"scope":"live"`, `"is_test":false`, `"test_reason":""`,
   `"placement_group":"unclassified"`, and the `offer-context.js?v=1` /
   `offerwall.js?v=4` script tags.
3. Umami, website `40f1f6d9-80c1-49cf-b6ef-0280ac052f83`, from the deploy time:
   no `ow_*` row has `is_test=false` together with `|test|` in `report_key`,
   or `is_test=true` with `|live|`.
4. Take one decline `routing_id` from `ow_routing_decision`
   (`decline_eligible=true`, placement `thank_you_page`). Its
   `ow_destination_init` / `ow_manual_activate` `navigation_id`s should each
   have exactly one `ow_handshake_result`, and a `completed` one should match
   the `navigation_id` on that journey's `ow_view`.
5. On that journey's `ow_view` / `ow_impression` / `ow_click` rows, check that
   `source_campaign_id` is the same everywhere and equals 1072
   (status `verified` or `derived`); `placement_group=decline`; and placements
   are `offerwall_main` / `offerwall_sponsored`.
6. `ow_handshake_result` outcomes split by `initiator`: expect `auto` mostly
   `blocked` (no user gesture) and `manual` mostly `completed`. Many
   `timed_out` with `navigation_handshake=late` later means the wait is too
   short; many `timed_out` with no later `ow_view` means the destination
   really did not load.
7. On `ow_view`, check `links_failures` for `usa_grants`.
   `http_400_affiliate_not_approved` means 1071 is still not approved for
   offer 140 in Everflow (the card is hidden, `links_affected` has
   `usa_grants:hidden_affiliate_not_approved`). Another `http_4xx` means some
   other refusal (check the Everflow UI), `timeout` / `network_error` means a
   connectivity problem, `unknown` means a cached failure from before this
   change (it clears within 5 minutes). Nothing for `usa_grants` means it
   generated.
8. Check that no `ow_*` event property, and no pageview URL on
   `/thank-you.php`, contains `email`, `phone`, `first_name`,
   `date_of_birth`, `lead_id` or `rs=`.
9. For each source campaign and placement, compute matched / impressions over
   `ow1|live|<source>|*|decline.*` only; never add the legacy events.
10. Look for `state_status` = `missing` / `invalid` on `ow_routing_decision`
    rows that follow a real submit (lost sessions); if common, set
    `ROUTING_STATE_KEY`.
