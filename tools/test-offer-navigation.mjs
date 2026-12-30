import assert from 'node:assert/strict';
import { readFileSync, writeFileSync } from 'node:fs';
import { webcrypto } from 'node:crypto';
import vm from 'node:vm';

/* assets/js/offer-context.js + decline-options.js (thank-you) + offerwall.js
   run against stubbed tabs that share one localStorage, on a virtual clock.
   Every event goes to an in-memory collector (window.jgTrack); nothing reaches
   Umami and no affiliate link is ever followed.

   node tools/test-offer-navigation.mjs [--examples <file>] */

const ctxSrc = readFileSync('assets/js/offer-context.js', 'utf8');
const tySrc = readFileSync('assets/js/decline-options.js', 'utf8');
const owSrc = readFileSync('assets/js/offerwall.js', 'utf8');
const RID = 'a1b2c3d4e5f60718';

function makeClock() {
    let now = 1_800_000_000_000;
    let seq = 0;
    const timers = new Map();
    const add = (fn, ms, every) => { const id = ++seq; timers.set(id, { at: now + (ms || 0), fn, every }); return id; };
    return {
        now: () => now,
        setTimeout: (fn, ms) => add(fn, ms, 0),
        setInterval: (fn, ms) => add(fn, ms, ms),
        clear: (id) => timers.delete(id),
        advance(ms) {
            const end = now + ms;
            for (;;) {
                let next = null;
                for (const [id, t] of timers) if (t.at <= end && (!next || t.at < next[1].at)) next = [id, t];
                if (!next) break;
                const [id, t] = next;
                now = t.at;
                if (t.every) t.at += t.every; else timers.delete(id);
                t.fn();
            }
            now = end;
        },
    };
}

function makeStorage() {
    const m = new Map();
    return {
        getItem: (k) => (m.has(k) ? m.get(k) : null),
        setItem: (k, v) => { m.set(k, String(v)); },
        removeItem: (k) => { m.delete(k); },
        key: (i) => [...m.keys()][i] ?? null,
        get length() { return m.size; },
        _m: m,
    };
}
/* A storage that refuses every write (Safari private mode, quota, policy). */
function brokenStorage() {
    return { getItem: () => null, setItem: () => { throw new Error('QuotaExceededError'); }, removeItem() {}, key: () => null, length: 0 };
}

function el(attrs = {}, extra = {}) {
    const listeners = {};
    const node = {
        attrs: { ...attrs }, hidden: !!extra.hidden, textContent: '', href: attrs.href || '',
        getAttribute(n) { return n in this.attrs ? this.attrs[n] : null; },
        setAttribute(n, v) { this.attrs[n] = String(v); },
        addEventListener(t, fn) { (listeners[t] ||= []).push(fn); },
        fire(t, ev = {}) { (listeners[t] || []).forEach((fn) => fn({ type: t, currentTarget: node, target: node, button: 0, ...ev })); },
        closest: () => null,
    };
    return node;
}

function contextFor(clock, window, document, navigator) {
    return {
        window, document, navigator,
        setTimeout: clock.setTimeout, clearTimeout: clock.clear,
        setInterval: clock.setInterval, clearInterval: clock.clear,
        Date: { now: clock.now },
        IntersectionObserver: window.IntersectionObserver,
        Uint8Array,
    };
}

/* The collector. `failing` makes jgTrack throw (analytics endpoint down /
   tracker broken); navigation must not depend on it. */
function collect(events, tab, clock, failing = false) {
    return (n, p) => {
        if (failing) throw new Error('analytics unavailable');
        events.push({ tab, name: n, props: p, t: clock.now() });
    };
}

/* A thank-you tab. popup:
     'allow'   window.open returns a window; onOpen(url) loads the destination
               after loadDelay ms (never, when onOpen is absent)
     'block'   window.open returns null (popup blocker)
     'close'   returns a window that is closed after closeAfter ms, never loads */
function thankYou({ clock, local, ctx, popup = 'allow', onOpen, loadDelay = 300, closeAfter = 800, session = makeStorage(),
    events, webdriver = false, failingAnalytics = false, noTracker = false }) {
    const els = {
        'ow-routing': { textContent: JSON.stringify(ctx) },
        'view-offers': el({ 'data-ow-open': 'new_tab' }),
        'view-offers-here': el({ 'data-ow-open': 'same_tab' }, { hidden: true }),
        'view-offers-status': el({}, { hidden: true }),
    };
    const opened = [];
    const window = {
        localStorage: local, sessionStorage: session, crypto: webcrypto,
        jgTrack: noTracker ? undefined : collect(events, 'thank_you', clock, failingAnalytics),
        open(url) {
            opened.push(url);
            if (popup === 'block') return null;
            const w = { closed: false, opener: window };
            if (popup === 'close') clock.setTimeout(() => { w.closed = true; }, closeAfter);
            else if (onOpen) clock.setTimeout(() => onOpen(url), loadDelay);
            return w;
        },
        addEventListener() {}, removeEventListener() {},
    };
    const c = contextFor(clock, window, { getElementById: (id) => els[id] || null }, { webdriver });
    vm.runInNewContext(ctxSrc, c);
    vm.runInNewContext(tySrc, c);
    return { els, opened, session, window, rerun: () => { delete window.__jgDeclineOptions; vm.runInNewContext(tySrc, c); } };
}

const CARDS = [
    { id: 'lending_for_bad_credit', usable: true, dest: '96', placement: 'offerwall_main' },
    { id: 'five_k_funds', usable: true, dest: '98', placement: 'offerwall_main' },
    { id: 'usa_grants', usable: true, dest: '', placement: 'offerwall_sponsored', source: 'configured_fallback' },
    { id: 'simple_money_points', usable: false, dest: '', placement: 'offerwall_main' },
];

/* An offerwall tab opened at url. */
function offerwall({ clock, local, url, ctx, session = makeStorage(), visibility = 'visible', navType = 'navigate', events, webdriver = false, cards = CARDS, loadTwice = false }) {
    const docL = {};
    const winL = {};
    const observers = [];
    const cardEls = cards.map((c) => {
        const card = el({
            'data-offer-id': c.id, 'data-offer-name': c.id, 'data-offer-position': '1', 'data-offer-sponsored': 'false',
            'data-offer-usable': String(c.usable), 'data-placement': c.placement,
            'data-placement-group': ctx.placement_group, 'data-destination-offer-id': c.dest,
            'data-link-source': c.source || (c.dest ? 'everflow_generated' : 'none'),
        });
        const cta = el({ 'data-cta-text': 'Go' });
        cta.closest = (sel) => (sel === '[data-offer-cta]' || sel === 'a[href]' ? (c.usable ? cta : null) : sel === '.offer-card' ? card : null);
        card.closest = (sel) => (sel === '.offer-card' ? card : null);
        card.cta = cta;
        return card;
    });
    const byId = Object.fromEntries(cardEls.map((c) => [c.getAttribute('data-offer-id'), c]));
    class IO { constructor(cb) { this.cb = cb; observers.push(this); } observe() {} unobserve() {} }
    const document = {
        visibilityState: visibility,
        getElementById: (id) => (id === 'offerwall-analytics' ? { textContent: JSON.stringify(ctx) }
            : id === 'offerwall-tracking' ? { textContent: '{}' } : null),
        querySelectorAll: (sel) => (sel === '.offer-card' ? cardEls : []),
        addEventListener(t, fn) { (docL[t] ||= []).push(fn); },
    };
    const window = {
        localStorage: local, sessionStorage: session, crypto: webcrypto,
        location: { search: '?' + (url.split('?')[1] || '') },
        performance: { getEntriesByType: () => [{ type: navType }] },
        IntersectionObserver: IO,
        jgTrack: collect(events, 'offerwall', clock),
        addEventListener(t, fn) { (winL[t] ||= []).push(fn); },
    };
    const c = contextFor(clock, window, document, { webdriver });
    vm.runInNewContext(ctxSrc, c);
    vm.runInNewContext(owSrc, c);
    if (loadTwice) { vm.runInNewContext(ctxSrc, c); vm.runInNewContext(owSrc, c); }
    (docL.DOMContentLoaded || []).forEach((fn) => fn());
    return {
        session,
        intersect(id, ratio) {
            observers.forEach((o) => o.cb([{ target: byId[id], isIntersecting: ratio > 0, intersectionRatio: ratio }]));
        },
        click(id, type = 'click') {
            (docL[type] || []).forEach((fn) => fn({ type, target: byId[id].cta, button: type === 'auxclick' ? 1 : 0 }));
        },
        setVisible(v) { document.visibilityState = v; (docL.visibilitychange || []).forEach((fn) => fn({})); },
        pageshow(persisted) { (winL.pageshow || []).forEach((fn) => fn({ persisted })); },
    };
}

const ow = (events) => events.filter((e) => e.name.startsWith('ow_'));
const named = (events, n) => events.filter((e) => e.name === n);
const query = (url) => Object.fromEntries(new URLSearchParams(url.split('?')[1] || ''));
const navRec = (local, id) => JSON.parse(local.getItem('jg_ow_nav_' + id) || 'null');
const terminals = (events, navId) => named(events, 'ow_handshake_result').filter((e) => !navId || e.props.navigation_id === navId);

function tyCtx(source, extra = {}) {
    return {
        site: 'jg_bid_on_calls', tracking_version: 'ow1',
        environment: 'production', environment_reason: '', scope: 'live', is_test: false, test_reason: '',
        routing_id: RID, state_status: 'session', state_reason: '', state_conflicts: '',
        routing_tier: 'decline', decline_eligible: true,
        source_campaign_id: source, source_campaign_status: 'verified', source_campaign_reason: '', source_campaign_claimed: '',
        decision_placement: 'thank_you_page', decision_placement_group: 'decline',
        placement: 'thank_you_decline_cta', placement_group: 'decline', placement_reason: '',
        offerwall_url: `offerwall.php?affid=777&oid=${source}&rid=${RID}&rs=signed`,
        ...extra,
    };
}
function owCtx(source, extra = {}) {
    return {
        site: 'jg_bid_on_calls', tracking_version: 'ow1',
        environment: 'production', environment_reason: '', scope: 'live', is_test: false, test_reason: '',
        routing_id: RID, routing_tier: 'decline', state_status: 'session', state_reason: '', state_conflicts: '',
        source_campaign_id: source, source_campaign_status: 'verified', source_campaign_reason: '', source_campaign_claimed: '',
        placement_group: 'decline', placement_reason: '',
        link_diag: { candidates: 4, rendered: 4, usable: 3, unusable: 1, hidden: 0, generated: 2, fallback: 1,
            affected: ['simple_money_points:unusable_generation_failed', 'usa_grants:fallback_generation_failed'],
            failures: ['simple_money_points:http_422', 'usa_grants:http_422'] },
        impression_rule: { min_ratio: 0.5, min_ms: 1000 },
        ...extra,
    };
}

/* Joint-key counts: impressions, total clicks, matched clicked displays,
   unmatched clicks, CTR = matched / impressions. */
function reconcile(events) {
    const keys = {};
    for (const e of ow(events)) {
        if (e.name !== 'ow_impression' && e.name !== 'ow_click') continue;
        const k = (keys[e.props.report_key] ||= { impressions: 0, clicks: 0, matched: 0, unmatched: 0, group: e.props.placement_group });
        if (e.name === 'ow_impression') k.impressions++;
        else {
            k.clicks++;
            if (e.props.first_matched_click) k.matched++;
            if (!e.props.impression_matched) k.unmatched++;
        }
    }
    for (const k of Object.values(keys)) k.ctr = k.impressions ? k.matched / k.impressions : null;
    return keys;
}

/* Every ow_* event of one journey agrees: is_test <-> scope in the key,
   tracking version, source campaign, routing id; placement_group is the
   key's group segment and placement its placement segment. */
function assertConsistent(events, label, want = {}) {
    for (const e of ow(events)) {
        const p = e.props;
        const [version, scope, source, , gp] = p.report_key.split('|');
        const [group, placement] = gp.split('.');
        assert.equal(typeof p.is_test, 'boolean', `${label}/${e.name}: is_test is a boolean`);
        assert.equal(scope, p.is_test ? 'test' : 'live', `${label}/${e.name}: is_test ${p.is_test} vs key scope ${scope}`);
        assert.equal(p.is_test, p.test_reason !== '', `${label}/${e.name}: test_reason present iff test`);
        assert.equal(version, p.tracking_version, `${label}/${e.name}: version`);
        assert.equal(source, p.source_campaign_id, `${label}/${e.name}: source`);
        assert.equal(group, p.placement_group, `${label}/${e.name}: group`);
        if (p.placement) assert.equal(placement, p.placement, `${label}/${e.name}: placement`);
        for (const [k, v] of Object.entries(want)) assert.equal(p[k], v, `${label}/${e.name}: ${k}`);
    }
}

const results = {};
let examples = null;

for (const source of ['1072']) {
    const r = (results[source] = {});

    // ---- 1. Eligible decline -> manual View offers (new tab) -> completed -> impressions -> clicks
    {
        const clock = makeClock();
        const local = makeStorage();
        const events = [];
        // This tab already auto-opened earlier (scenarios 2/3 cover that path).
        const tySession = makeStorage();
        tySession.setItem('jg_offerwall_opened_' + RID, '1');
        const ty = thankYou({ clock, local, ctx: tyCtx(source), events, session: tySession });
        const decision = named(events, 'ow_routing_decision');
        assert.equal(decision.length, 1, 'one routing decision');
        assert.equal(decision[0].props.decline_eligible, true);
        assert.equal(decision[0].props.placement, 'thank_you_page');
        assert.equal(decision[0].props.report_key, `ow1|live|${source}|offerwall|decline.thank_you_page`);

        const link = ty.els['view-offers'];
        const navId = link.getAttribute('data-nav-id');
        assert.match(navId, /^[a-f0-9]{16}$/);
        assert.equal(query(link.href).nav, navId);
        const openedHref = link.href;                     // what the browser navigates to
        link.fire('click');
        clock.advance(0);
        assert.notEqual(link.getAttribute('data-nav-id'), navId, 'id rotated after activation');
        assert.equal(navRec(local, navId).state, 'pending', 'pending record before the destination loads');
        clock.advance(400);                                 // new tab loads 400ms later
        const wall = offerwall({ clock, local, url: openedHref, ctx: owCtx(source), events });
        const act = named(events, 'ow_manual_activate');
        assert.equal(act.length, 1);
        assert.equal(act[0].props.navigation_id, navId);
        assert.equal(act[0].props.open_mode, 'new_tab');
        assert.equal(act[0].props.handshake, 'pending');
        const view = named(events, 'ow_view')[0];
        assert.equal(view.props.navigation_source, 'manual', 'destination classified manual');
        assert.equal(view.props.navigation_handshake, 'completed');
        assert.equal(view.props.navigation_id, navId);
        assert.equal(view.props.routing_id, RID);
        assert.equal(view.props.source_campaign_id, source);
        assert.equal(view.props.cards_usable, 3);
        assert.equal(view.props.links_failures, 'simple_money_points:http_422,usa_grants:http_422');
        assert.equal(navRec(local, navId).state, 'completed');
        const term = terminals(events, navId);
        assert.equal(term.length, 1, 'exactly one terminal outcome');
        assert.deepEqual([term[0].props.outcome, term[0].props.emitter, term[0].props.initiator, term[0].props.open_mode, term[0].props.elapsed_ms],
            ['completed', 'destination', 'manual', 'new_tab', 400]);

        clock.advance(5000);
        assert.equal(ty.els['view-offers-here'].hidden, true, 'completed: no same-tab fallback');
        assert.equal(terminals(events, navId).length, 1, 'the source never adds a second terminal');

        // Impression rule: 50% for 1s while visible.
        wall.intersect('lending_for_bad_credit', 0.6);
        clock.advance(999);
        assert.equal(named(events, 'ow_impression').length, 0, 'not before 1s');
        clock.advance(1);
        assert.equal(named(events, 'ow_impression').length, 1);
        wall.intersect('five_k_funds', 0.6);
        clock.advance(500);
        wall.intersect('five_k_funds', 0.3);           // left before 1s
        clock.advance(2000);
        assert.equal(named(events, 'ow_impression').length, 1, 'interrupted exposure is not an impression');
        wall.intersect('simple_money_points', 1);        // unusable card: never an impression
        clock.advance(2000);
        assert.equal(named(events, 'ow_impression').length, 1);

        wall.click('lending_for_bad_credit');
        wall.click('lending_for_bad_credit');              // repeat
        wall.click('five_k_funds');                         // before any impression
        wall.intersect('five_k_funds', 0.8);
        clock.advance(1000);
        wall.click('five_k_funds', 'auxclick');             // middle click after impression
        wall.click('five_k_funds');                         // repeat after the matched one
        wall.click('simple_money_points');                  // unusable: no CTA, no event
        wall.intersect('usa_grants', 0.9);
        clock.advance(1000);
        const clicks = named(events, 'ow_click');
        assert.deepEqual(clicks.map((c) => [c.props.decline_offer_id, c.props.click_seq, c.props.impression_matched, c.props.first_matched_click, c.props.trigger]), [
            ['lending_for_bad_credit', 1, true, true, 'click'],
            ['lending_for_bad_credit', 2, true, false, 'click'],
            ['five_k_funds', 1, false, false, 'click'],
            ['five_k_funds', 2, true, true, 'middle_click'],
            ['five_k_funds', 3, true, false, 'click'],
        ]);
        assert.equal(clicks[0].props.destination_offer_id, '96');
        assert.equal(clicks[0].props.report_key, `ow1|live|${source}|lending_for_bad_credit|decline.offerwall_main`);
        const rec = reconcile(events);
        const lend = rec[`ow1|live|${source}|lending_for_bad_credit|decline.offerwall_main`];
        const five = rec[`ow1|live|${source}|five_k_funds|decline.offerwall_main`];
        const grants = rec[`ow1|live|${source}|usa_grants|decline.offerwall_sponsored`];
        assert.deepEqual([lend.impressions, lend.clicks, lend.matched, lend.unmatched], [1, 2, 1, 0]);
        assert.deepEqual([five.impressions, five.clicks, five.matched, five.unmatched], [1, 3, 1, 1]);
        assert.deepEqual([grants.impressions, grants.clicks, grants.matched], [1, 0, 0]);
        const grantImp = named(events, 'ow_impression').find((e) => e.props.decline_offer_id === 'usa_grants');
        assert.equal(grantImp.props.link_source, 'configured_fallback');
        assert.equal(grantImp.props.destination_offer_id, undefined, 'fallback destination never claimed');
        // Site/campaign CTR is a ratio of sums, never an average of offer CTRs.
        const tot = Object.values(rec).reduce((a, k) => ({ i: a.i + k.impressions, m: a.m + k.matched }), { i: 0, m: 0 });
        assert.equal(tot.m / tot.i, 2 / 3);
        assertConsistent(events, `${source} manual`, { is_test: false, routing_id: RID });
        r['manual new tab -> completed -> impressions -> clicks'] = `ok (CTR ${tot.m}/${tot.i})`;

        assert.equal(named(events, 'ow_destination_init').length, 0, 'already auto-opened in this tab');

        // Refresh of the manual tab: same navigation, not a new activation or terminal.
        const reload = offerwall({ clock, local, url: `offerwall.php?rid=${RID}&nav=${navId}&nav_src=manual`, ctx: owCtx(source), events, session: wall.session, navType: 'reload' });
        const v3 = named(events, 'ow_view').at(-1);
        assert.equal(v3.props.navigation_source, 'manual');
        assert.equal(v3.props.navigation_entry, 'reload');
        assert.equal(v3.props.navigation_handshake, 'repeat');
        assert.notEqual(v3.props.offerwall_view_id, view.props.offerwall_view_id, 'a reload is a new display');
        assert.equal(named(events, 'ow_manual_activate').length, 1, 'no new activation on reload');
        assert.equal(terminals(events, navId).length, 1, 'no second terminal on reload');
        // Back/forward (bfcache restore): new display, impressions re-armed.
        reload.intersect('lending_for_bad_credit', 1);
        clock.advance(1000);
        const before = named(events, 'ow_impression').length;
        reload.pageshow(true);
        const v4 = named(events, 'ow_view').at(-1);
        assert.equal(v4.props.navigation_entry, 'back_forward');
        reload.intersect('lending_for_bad_credit', 1);
        clock.advance(1000);
        assert.equal(named(events, 'ow_impression').length, before + 1, 'restored display gets its own impression');
        // The same link opened in a second tab (copied / shared): a duplicate, not a navigation.
        offerwall({ clock, local, url: `offerwall.php?rid=${RID}&nav=${navId}&nav_src=manual`, ctx: owCtx(source), events });
        const dup = named(events, 'ow_view').at(-1);
        assert.deepEqual([dup.props.navigation_source, dup.props.navigation_reason, dup.props.navigation_handshake],
            ['unknown', 'navigation_already_used', 'duplicate']);
        assert.equal(terminals(events, navId).length, 1, 'duplicate tab adds no terminal');
        r['refresh / back / duplicate tab'] = 'ok';

        if (source === '1072') {
            examples = { manual_new_tab: ow(events).slice(0, 12).map(({ tab, name, props }) => ({ tab, name, props })) };
        }
    }

    // ---- 2. Automatic opening allowed: completed by the destination, classified auto
    {
        const clock = makeClock();
        const local = makeStorage();
        const events = [];
        const ty = thankYou({ clock, local, ctx: tyCtx(source), events,
            onOpen: (url) => offerwall({ clock, local, url, ctx: owCtx(source), events }) });
        clock.advance(1499);
        assert.equal(ty.opened.length, 0, 'waits 1.5s');
        clock.advance(1);
        const init = named(events, 'ow_destination_init');
        assert.equal(init.length, 1);
        assert.equal(init[0].props.handshake, 'pending');
        clock.advance(300);
        const view = named(events, 'ow_view')[0];
        assert.equal(view.props.navigation_source, 'auto');
        assert.equal(view.props.navigation_id, init[0].props.navigation_id, 'destination correlates to the init');
        clock.advance(6000);
        const term = terminals(events);
        assert.equal(term.length, 1);
        assert.deepEqual([term[0].props.outcome, term[0].props.emitter, term[0].props.initiator, term[0].props.navigation_id, term[0].props.routing_id],
            ['completed', 'destination', 'auto', init[0].props.navigation_id, RID]);
        assert.equal(ty.els['view-offers-here'].hidden, true);
        assert.equal(named(events, 'ow_manual_activate').length, 0, 'auto is never counted as manual');
        assert.equal(named(events, 'ow_auto_open_result').length, 0, 'replaced by ow_handshake_result');
        assertConsistent(events, `${source} auto`, { is_test: false });
        r['automatic opening'] = 'ok (completed)';
        if (source === '1072') examples.auto_completed = ow(events).slice(0, 4).map(({ tab, name, props }) => ({ tab, name, props }));
    }

    // ---- 3. Popup blocked -> blocked at once -> same-tab manual -> completed
    {
        const clock = makeClock();
        const local = makeStorage();
        const events = [];
        const ty = thankYou({ clock, local, ctx: tyCtx(source), events, popup: 'block' });
        clock.advance(1500);
        assert.equal(ty.opened.length, 1, 'auto-open attempted');
        const autoNav = query(ty.opened[0]).nav;
        assert.equal(query(ty.opened[0]).nav_src, 'auto');
        assert.equal(named(events, 'ow_destination_init')[0].props.handshake, 'blocked');
        const t1 = terminals(events, autoNav);
        assert.deepEqual([t1.length, t1[0].props.outcome, t1[0].props.outcome_reason, t1[0].props.emitter], [1, 'blocked', 'popup_blocked', 'source']);
        assert.equal(ty.els['view-offers-here'].hidden, false, 'same-tab link revealed immediately');
        assert.equal(ty.els['view-offers-status'].hidden, false);
        const here = ty.els['view-offers-here'];
        const navId = here.getAttribute('data-nav-id');
        here.fire('click');
        const act = named(events, 'ow_manual_activate').at(-1);
        assert.equal(act.props.open_mode, 'same_tab');
        // Same tab: the thank-you tab's sessionStorage carries over; this page is gone.
        offerwall({ clock, local, url: `offerwall.php?rid=${RID}&nav=${navId}&nav_src=manual`, ctx: owCtx(source), events, session: ty.session });
        assert.equal(named(events, 'ow_view').at(-1).props.navigation_source, 'manual');
        const t2 = terminals(events, navId);
        assert.deepEqual([t2.length, t2[0].props.outcome, t2[0].props.open_mode, t2[0].props.emitter], [1, 'completed', 'same_tab', 'destination']);
        assertConsistent(events, `${source} blocked`, { routing_id: RID });
        r['popup blocked -> same-tab manual'] = 'ok';
        if (source === '1072') examples.blocked_then_same_tab = ow(events).slice(0, 6).map(({ tab, name, props }) => ({ tab, name, props }));

        // Refreshing the thank-you page never auto-opens again for this routing id.
        clock.advance(10_000);
        ty.rerun();
        clock.advance(2000);
        assert.equal(ty.opened.length, 1);
        assert.equal(named(events, 'ow_routing_decision').length, 1, 'no second decision on refresh');
    }

    // ---- 4. Slow destination: timed_out by the source, then a late arrival (no second terminal)
    {
        const clock = makeClock();
        const local = makeStorage();
        const events = [];
        const ty = thankYou({ clock, local, ctx: tyCtx(source), events, loadDelay: 9000,
            onOpen: (url) => offerwall({ clock, local, url, ctx: owCtx(source), events }) });
        clock.advance(1500 + 5000);
        const navId = named(events, 'ow_destination_init')[0].props.navigation_id;
        const t = terminals(events, navId);
        assert.deepEqual([t.length, t[0].props.outcome, t[0].props.outcome_reason, t[0].props.emitter, t[0].props.elapsed_ms],
            [1, 'timed_out', 'no_destination_ack', 'source', 5000]);
        assert.equal(ty.els['view-offers-here'].hidden, false, 'timed out: fallback revealed');
        clock.advance(5000);                                  // the tab finally loads
        const v = named(events, 'ow_view')[0];
        assert.deepEqual([v.props.navigation_source, v.props.navigation_handshake], ['auto', 'late']);
        assert.equal(navRec(local, navId).state, 'late_completed');
        assert.equal(terminals(events, navId).length, 1, 'late arrival adds no terminal');
        r['slow destination -> timed_out + late'] = 'ok';
    }

    // ---- 5. Opened window closed before loading -> closed
    {
        const clock = makeClock();
        const local = makeStorage();
        const events = [];
        thankYou({ clock, local, ctx: tyCtx(source), events, popup: 'close', closeAfter: 800 });
        clock.advance(1500 + 1100);
        const t = terminals(events);
        assert.deepEqual([t.length, t[0].props.outcome, t[0].props.outcome_reason], [1, 'closed', 'window_closed']);
        clock.advance(10_000);
        assert.equal(terminals(events).length, 1);
        r['window closed'] = 'ok';
    }
}

// ---- Invalid sender / stale / malformed / direct navigation ----
{
    const cases = [
        // [name, url, ctx extra, pending record, source, reason, handshake, terminal outcome]
        ['direct (no state)', 'offerwall.php?affid=777', { routing_id: '', state_status: 'missing', placement_group: 'unclassified' }, null, 'direct', '', 'not_applicable', null],
        ['state but no nav id', `offerwall.php?rid=${RID}`, {}, null, 'unattributed', 'no_navigation_id', 'not_applicable', null],
        ['copied link', 'offerwall.php?nav=0000000000000001&nav_src=manual', {}, null, 'unknown', 'no_pending_navigation', 'invalid_state', null],
        ['expired', 'offerwall.php?nav=0000000000000002&nav_src=manual', {}, { rid: RID, src: 'manual', age: 11 * 60 * 1000 }, 'unknown', 'navigation_expired', 'invalid_state', 'invalid_state'],
        ['other submission', 'offerwall.php?nav=0000000000000003&nav_src=auto', {}, { rid: 'ffffffffffffffff', src: 'auto', age: 0 }, 'unknown', 'routing_mismatch', 'invalid_state', 'invalid_state'],
        ['forged source', 'offerwall.php?nav=0000000000000004&nav_src=manual', {}, { rid: RID, src: 'email', age: 0 }, 'unknown', 'bad_pending_source', 'invalid_state', 'invalid_state'],
        ['malformed', 'offerwall.php?nav=<x>&nav_src=manual', {}, null, 'unknown', 'malformed_navigation_id', 'invalid_state', null],
    ];
    for (const [name, url, extra, pending, src, reason, handshake, outcome] of cases) {
        const clock = makeClock();
        const local = makeStorage();
        const events = [];
        const nav = query(url).nav;
        if (pending) local.setItem('jg_ow_nav_' + nav, JSON.stringify({ rid: pending.rid, src: pending.src, mode: 'new_tab', ts: clock.now() - pending.age, state: 'pending' }));
        offerwall({ clock, local, url, ctx: owCtx('1072', extra), events });
        const v = named(events, 'ow_view')[0];
        assert.equal(v.props.navigation_source, src, name);
        assert.equal(v.props.navigation_reason, reason, name);
        assert.equal(v.props.navigation_handshake, handshake, name);
        const t = terminals(events);
        assert.equal(t.length, outcome ? 1 : 0, `${name}: terminal count`);
        if (outcome) {
            assert.deepEqual([t[0].props.outcome, t[0].props.outcome_reason, t[0].props.emitter], [outcome, reason, 'destination'], name);
            assert.equal(navRec(local, nav).state, 'invalid_state', `${name}: record settled`);
            // A second load of the same invalid navigation adds nothing.
            offerwall({ clock, local, url, ctx: owCtx('1072', extra), events });
            assert.equal(terminals(events).length, 1, `${name}: settled once`);
        }
    }
    results.navigation = { 'direct / unattributed / stale / expired / mismatch / forged / malformed': 'ok' };
}

// ---- Storage unavailable: not_applicable, navigation still works ----
{
    const clock = makeClock();
    const events = [];
    const ty = thankYou({ clock, local: brokenStorage(), ctx: tyCtx('1072'), events, popup: 'block' });
    const link = ty.els['view-offers'];
    assert.match(query(link.href).nav, /^[a-f0-9]{16}$/, 'link still primed');
    link.fire('click');
    const act = named(events, 'ow_manual_activate')[0];
    assert.equal(act.props.handshake, 'not_applicable');
    const t = terminals(events, act.props.navigation_id);
    assert.deepEqual([t.length, t[0].props.outcome, t[0].props.outcome_reason], [1, 'not_applicable', 'storage_unavailable']);
    clock.advance(1500);
    assert.equal(ty.opened.length, 1, 'auto-open still attempted');
    assert.equal(ty.els['view-offers-here'].hidden, false, 'blocked: fallback revealed');
    results.navigation['storage unavailable'] = 'ok';
}

// ---- Analytics failing or slow never blocks navigation ----
for (const mode of ['throws', 'absent']) {
    const clock = makeClock();
    const local = makeStorage();
    const events = [];
    const ty = thankYou({ clock, local, ctx: tyCtx('1072'), events, popup: 'block',
        failingAnalytics: mode === 'throws', noTracker: mode === 'absent' });
    clock.advance(1500);
    assert.equal(ty.opened.length, 1, `${mode}: auto-open attempted`);
    assert.equal(ty.els['view-offers-here'].hidden, false, `${mode}: fallback revealed`);
    const here = ty.els['view-offers-here'];
    const navId = here.getAttribute('data-nav-id');
    here.fire('click');
    assert.equal(navRec(local, navId).state, 'pending', `${mode}: record written before navigation`);
    offerwall({ clock, local, url: `offerwall.php?rid=${RID}&nav=${navId}&nav_src=manual`, ctx: owCtx('1072'), events });
    assert.equal(navRec(local, navId).state, 'completed', `${mode}: handshake completes without analytics on the source`);
    assert.equal(events.filter((e) => e.tab === 'thank_you').length, 0, `${mode}: nothing collected from the source`);
    results.navigation[`analytics ${mode}`] = 'ok';
}

// ---- Background tab: no display or impression until visible ----
{
    const clock = makeClock();
    const local = makeStorage();
    const events = [];
    local.setItem('jg_ow_nav_00000000000000aa', JSON.stringify({ rid: RID, src: 'auto', mode: 'auto', ts: clock.now(), state: 'pending' }));
    const wall = offerwall({ clock, local, url: 'offerwall.php?nav=00000000000000aa&nav_src=auto', ctx: owCtx('1072'), events, visibility: 'hidden' });
    assert.equal(navRec(local, '00000000000000aa').state, 'completed', 'handshake completes in a background tab');
    assert.equal(terminals(events).length, 1);
    wall.intersect('lending_for_bad_credit', 1);
    clock.advance(5000);
    assert.equal(named(events, 'ow_view').length, 0);
    assert.equal(named(events, 'ow_impression').length, 0);
    wall.setVisible('visible');
    assert.equal(named(events, 'ow_view').length, 1);
    clock.advance(1000);
    assert.equal(named(events, 'ow_impression').length, 1);
    wall.setVisible('hidden');
    wall.setVisible('visible');
    clock.advance(2000);
    assert.equal(named(events, 'ow_impression').length, 1, 'once per display');
    results.navigation['background tab'] = 'ok';
}

// ---- Test labeling: false / 0 / "false" / "0" and the reverse, end to end ----
{
    const flags = [
        [false, 'live', ''], [0, 'live', ''], ['false', 'live', ''], ['0', 'live', ''],
        [true, 'test', 'test_lead'], [1, 'test', 'test_lead'], ['true', 'test', 'test_lead'], ['1', 'test', 'test_lead'],
        [null, 'test', 'invalid_test_flag'], ['yes', 'test', 'invalid_test_flag'], [undefined, 'test', 'invalid_test_flag'],
    ];
    for (const [flag, scope, reason] of flags) {
        const clock = makeClock();
        const local = makeStorage();
        const events = [];
        // The server rendered the same flag on both pages; scope 'live' only for
        // a clean flag, so a mangled flag cannot ride on a live server scope.
        const serverScope = scope === 'live' ? 'live' : (reason === 'invalid_test_flag' ? 'live' : 'test');
        const extra = { is_test: flag, scope: serverScope, test_reason: reason === 'test_lead' ? 'test_lead' : '' };
        thankYou({ clock, local, ctx: tyCtx('1072', extra), events,
            onOpen: (url) => {
                const w = offerwall({ clock, local, url, ctx: owCtx('1072', extra), events });
                w.intersect('lending_for_bad_credit', 1);
            } });
        clock.advance(1500 + 300 + 1000);
        assert.ok(named(events, 'ow_impression').length >= 1, `flag ${JSON.stringify(flag)}: impression`);
        assert.ok(terminals(events).length === 1, `flag ${JSON.stringify(flag)}: terminal`);
        for (const e of ow(events)) {
            assert.equal(e.props.is_test, scope === 'test', `flag ${JSON.stringify(flag)} ${e.name}: is_test`);
            assert.equal(e.props.report_key.split('|')[1], scope, `flag ${JSON.stringify(flag)} ${e.name}: key scope`);
            assert.equal(e.props.test_reason, reason, `flag ${JSON.stringify(flag)} ${e.name}: reason`);
        }
        assertConsistent(events, `flag ${JSON.stringify(flag)}`);
    }
    // A nonproduction host (staging): server says test with a reason; every
    // event agrees, none says is_test=false.
    const clock = makeClock();
    const local = makeStorage();
    const events = [];
    const mis = { environment: 'nonproduction', environment_reason: 'host_not_production', scope: 'test', is_test: true, test_reason: 'environment_nonproduction' };
    thankYou({ clock, local, ctx: tyCtx('1072', mis), events,
        onOpen: (url) => { const w = offerwall({ clock, local, url, ctx: owCtx('1072', mis), events }); w.intersect('five_k_funds', 1); w.click('five_k_funds'); } });
    clock.advance(1500 + 300 + 1000);
    assert.ok(ow(events).length >= 5);
    assertConsistent(events, 'nonproduction host', { is_test: true, test_reason: 'environment_nonproduction', environment_reason: 'host_not_production' });
    // Server says live but the browser is automated: downgraded, never upgraded.
    const autoEvents = [];
    const clock2 = makeClock();
    const w2 = offerwall({ clock: clock2, local: makeStorage(), url: 'offerwall.php', ctx: owCtx('1072'), events: autoEvents, webdriver: true });
    w2.intersect('lending_for_bad_credit', 1);
    clock2.advance(1000);
    assertConsistent(autoEvents, 'webdriver', { is_test: true, test_reason: 'automation' });
    // Server says test; nothing in the browser can make it live.
    const upEvents = [];
    const w3 = offerwall({ clock: clock2, local: makeStorage(), url: 'offerwall.php', ctx: owCtx('1072', { scope: 'test', is_test: 'false', test_reason: '' }), events: upEvents });
    w3.intersect('lending_for_bad_credit', 1);
    clock2.advance(1000);
    assertConsistent(upEvents, 'server test scope', { is_test: true, test_reason: 'scope_not_live' });
    results.labeling = { 'false/0/"false"/"0" live; true/1/"true"/"1" test; invalid test; misconfigured env test': 'ok' };
}

// ---- Qualified / ineligible: decision only, own group, never an offerwall ----
{
    const clock = makeClock();
    const local = makeStorage();
    const events = [];
    const ty = thankYou({ clock, local, events, ctx: tyCtx('1072', {
        routing_tier: 'qualified', decline_eligible: false, decision_placement_group: 'qualified',
        placement_group: 'qualified', placement_reason: 'not_decline_eligible', offerwall_url: null }) });
    clock.advance(10_000);
    assert.equal(ty.opened.length, 0);
    assert.deepEqual(ow(events).map((e) => e.name), ['ow_routing_decision']);
    assert.equal(ow(events)[0].props.report_key, 'ow1|live|1072|offerwall|qualified.thank_you_page');
    // The string "false" is not eligibility either.
    const e2 = [];
    const ty2 = thankYou({ clock, local: makeStorage(), events: e2, ctx: tyCtx('1072', { decline_eligible: 'false' }) });
    clock.advance(10_000);
    assert.equal(ty2.opened.length, 0, '"false" never opens the offerwall');
    // Refresh: the same decision is not reported twice in a tab.
    ty.rerun();
    assert.equal(named(events, 'ow_routing_decision').length, 1);
    // Missing state: decision only, unclassified.
    const e3 = [];
    const ty3 = thankYou({ clock, local: makeStorage(), events: e3, ctx: tyCtx('unknown', {
        routing_id: '', state_status: 'missing', state_reason: 'no_routing_id', routing_tier: 'unknown', decline_eligible: false,
        source_campaign_status: 'unbound', decision_placement_group: 'unclassified', placement_group: 'unclassified', offerwall_url: null }) });
    clock.advance(10_000);
    assert.equal(ty3.opened.length, 0);
    assert.deepEqual(ow(e3).map((e) => [e.name, e.props.report_key]), [['ow_routing_decision', 'ow1|live|unknown|offerwall|unclassified.thank_you_page']]);
    results.groups = { 'qualified / missing decisions': 'ok' };
}

// ---- Placement separation: decline, qualified, unclassified never share keys ----
{
    const clock = makeClock();
    const events = [];
    const show = (ctx) => { const w = offerwall({ clock, local: makeStorage(), url: 'offerwall.php', events, ctx }); w.intersect('lending_for_bad_credit', 1); clock.advance(1000); return w; };
    show(owCtx('unknown', { routing_id: '', state_status: 'missing', source_campaign_status: 'unbound', placement_group: 'unclassified', placement_reason: 'routing_state_missing', source_campaign_claimed: '915' })).click('lending_for_bad_credit');
    show(owCtx('1072', { routing_tier: 'qualified', placement_group: 'qualified', placement_reason: 'not_decline_eligible' })).click('lending_for_bad_credit');
    show(owCtx('unknown', { source_campaign_status: 'missing', source_campaign_reason: 'no_affid' }));
    show(owCtx('1072', { source_campaign_status: 'derived', source_campaign_reason: 'oid_not_click_offer', source_campaign_claimed: '915' }));
    const rec = reconcile(events);
    assert.deepEqual(Object.keys(rec).sort(), [
        'ow1|live|1072|lending_for_bad_credit|decline.offerwall_main',         // bound decline, click offer 1072 (link said 915)
        'ow1|live|1072|lending_for_bad_credit|qualified.offerwall_main',       // qualified lead on the wall
        'ow1|live|unknown|lending_for_bad_credit|decline.offerwall_main',     // bound decline, no affid
        'ow1|live|unknown|lending_for_bad_credit|unclassified.offerwall_main', // direct visit
    ]);
    assert.equal(rec['ow1|live|1072|lending_for_bad_credit|qualified.offerwall_main'].clicks, 1);
    assert.equal(rec['ow1|live|1072|lending_for_bad_credit|decline.offerwall_main'].clicks, 0, 'qualified click never lands in decline');
    assert.equal(rec['ow1|live|unknown|lending_for_bad_credit|decline.offerwall_main'].clicks, 0, 'unclassified click never lands in decline');
    results.groups['decline / qualified / unclassified keys'] = 'ok';
}

// ---- Staging (staging.example.com): standard decline + handshake, test scope ----
// The contexts thank-you.php / offerwall.php render on the staging host
// (tools/test-decline-routing-pages.php asserts these server fields), with
// USA Grants refused for affiliate 1071 and therefore hidden.
results.staging = {};
{
    const STG = { environment: 'nonproduction', environment_reason: 'host_not_production', scope: 'test', is_test: true, test_reason: 'environment_nonproduction' };
    const stgDiag = { candidates: 4, rendered: 3, usable: 2, unusable: 2, hidden: 1, generated: 2, fallback: 0,
        affected: ['simple_money_points:unusable_generation_failed', 'usa_grants:hidden_affiliate_not_approved'],
        failures: ['simple_money_points:http_422', 'usa_grants:http_400_affiliate_not_approved'] };
    const stgCards = CARDS.filter((c) => c.id !== 'usa_grants');
    const stgOw = (source) => owCtx(source, { ...STG, link_diag: stgDiag });
    examples.staging = {};
    for (const source of ['1072']) {
        // Manual, new tab.
        {
            const clock = makeClock();
            const local = makeStorage();
            const events = [];
            const tySession = makeStorage();
            tySession.setItem('jg_offerwall_opened_' + RID, '1');
            const ty = thankYou({ clock, local, ctx: tyCtx(source, STG), events, session: tySession });
            const link = ty.els['view-offers'];
            const navId = link.getAttribute('data-nav-id');
            const href = link.href;
            link.fire('click');
            clock.advance(250);
            const wall = offerwall({ clock, local, url: href, ctx: stgOw(source), events, cards: stgCards });
            const view = named(events, 'ow_view')[0];
            assert.deepEqual([view.props.navigation_source, view.props.navigation_handshake, view.props.navigation_id, view.props.routing_id],
                ['manual', 'completed', navId, RID], `staging ${source}: manual completed and correlated`);
            assert.equal(view.props.placement_group, 'decline');
            assert.equal(view.props.placement, 'offerwall_page');
            assert.deepEqual([view.props.links_usable, view.props.links_unusable, view.props.links_hidden],
                [2, 2, 1], 'staging: link counts from the one resolved list');
            assert.ok(view.props.links_affected.includes('usa_grants:hidden_affiliate_not_approved'));
            assert.ok(view.props.links_failures.includes('usa_grants:http_400_affiliate_not_approved'));
            const term = terminals(events, navId);
            assert.deepEqual([term.length, term[0].props.outcome, term[0].props.emitter], [1, 'completed', 'destination']);
            wall.intersect('lending_for_bad_credit', 0.8);
            clock.advance(1000);
            wall.click('lending_for_bad_credit');
            clock.advance(6000);
            assert.equal(terminals(events, navId).length, 1, 'staging: one terminal outcome');
            for (const e of ow(events)) {
                assert.ok(e.props.report_key.startsWith(`ow1|test|${source}|`), `staging ${e.name}: test key ${e.props.report_key}`);
                assert.equal(e.props.environment, 'nonproduction');
            }
            assert.ok(!ow(events).some((e) => e.props.decline_offer_id === 'usa_grants'), 'staging: hidden card has no events');
            assertConsistent(events, `staging ${source} manual`, { is_test: true, routing_id: RID });
            results.staging[`${source} manual new tab`] = 'ok (completed)';
            if (source === '1072') examples.staging.manual_new_tab = ow(events).map(({ tab, name, props }) => ({ tab, name, props }));
        }
        // Automatic open allowed, then blocked -> same-tab manual.
        for (const popup of ['allow', 'block']) {
            const clock = makeClock();
            const local = makeStorage();
            const events = [];
            const ty = thankYou({ clock, local, ctx: tyCtx(source, STG), events, popup,
                onOpen: (url) => offerwall({ clock, local, url, ctx: stgOw(source), events, cards: stgCards }) });
            clock.advance(1500);
            const init = named(events, 'ow_destination_init')[0];
            if (popup === 'allow') {
                clock.advance(6000);
                const term = terminals(events, init.props.navigation_id);
                assert.deepEqual([term.length, term[0].props.outcome, term[0].props.initiator], [1, 'completed', 'auto'], `staging ${source}: auto completed`);
            } else {
                const t1 = terminals(events, init.props.navigation_id);
                assert.deepEqual([t1.length, t1[0].props.outcome], [1, 'blocked']);
                const here = ty.els['view-offers-here'];
                assert.equal(here.hidden, false, 'staging: same-tab fallback shown');
                const navId = here.getAttribute('data-nav-id');
                here.fire('click');
                offerwall({ clock, local, url: `offerwall.php?rid=${RID}&nav=${navId}&nav_src=manual`, ctx: stgOw(source), events, session: ty.session, cards: stgCards });
                const t2 = terminals(events, navId);
                assert.deepEqual([t2.length, t2[0].props.outcome, t2[0].props.open_mode], [1, 'completed', 'same_tab']);
                if (source === '1072') examples.staging.blocked_then_same_tab = ow(events).map(({ tab, name, props }) => ({ tab, name, props }));
            }
            assertConsistent(events, `staging ${source} ${popup}`, { is_test: true, routing_id: RID });
            results.staging[`${source} auto ${popup === 'allow' ? 'completed' : 'blocked -> same-tab manual'}`] = 'ok';
        }
    }
}

// ---- Duplicate script load binds once ----
{
    const clock = makeClock();
    const local = makeStorage();
    const events = [];
    const wall = offerwall({ clock, local, url: 'offerwall.php', ctx: owCtx('1072'), events, loadTwice: true });
    wall.click('lending_for_bad_credit');
    assert.equal(named(events, 'ow_view').length, 1);
    assert.equal(named(events, 'ow_click').length, 1);
    assert.equal(named(events, 'event_offer_click').length, 1, 'legacy click once too');
    const tyEvents = [];
    const ty = thankYou({ clock, local: makeStorage(), ctx: tyCtx('1072'), events: tyEvents, popup: 'block' });
    const c = contextFor(clock, ty.window, { getElementById: () => null }, {});
    vm.runInNewContext(tySrc, c);                        // second include on the same page
    clock.advance(2000);
    assert.equal(named(tyEvents, 'ow_routing_decision').length, 1);
    assert.equal(ty.opened.length, 1, 'one auto-open attempt');
    results.groups['duplicate initialization'] = 'ok';
}

// ---- No personal data in any example event ----
for (const list of [...Object.values(examples).filter(Array.isArray), ...Object.values(examples.staging)]) {
    for (const e of list) {
        const s = JSON.stringify(e.props);
        assert.ok(!/@|first_name|email|phone|dob|ef_transaction_id|tid9|rs=/.test(s), `PII-free: ${e.name}`);
    }
}

for (const [group, rows] of Object.entries(results)) {
    console.log(`${group}:`);
    for (const [k, v] of Object.entries(rows)) console.log(`  ${k}: ${v}`);
}
const at = process.argv.indexOf('--examples');
if (at !== -1) writeFileSync(process.argv[at + 1], JSON.stringify(examples, null, 2));
console.log('Offer navigation + analytics checks passed.');
