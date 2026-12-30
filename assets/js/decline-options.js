/* Thank-you page: routing decision event, automatic offerwall opening and the
   manual "View offers" action. Context comes from #ow-routing (thank-you.php),
   rendered from the server's routing state — never from the URL. Needs
   assets/js/offer-context.js (loaded just before this file).

   Navigation handshake (docs/offer-analytics.md; record format in
   offer-context.js):
     1. Before any offerwall navigation a 'pending' record is written to
        localStorage under the navigation_id, and the source event fires:
        ow_destination_init (automatic) or ow_manual_activate (View offers).
     2. The offerwall validates the record (routing_id, age, source) and moves
        it to 'completed' — or 'invalid_state' — emitting the terminal
        ow_handshake_result itself. That also covers same-tab navigation,
        where this page is gone by then.
     3. For new-tab navigation this page watches the record. If it is still
        'pending' when the wait ends, this page moves it to 'timed_out' (or
        'closed' when the opened window closed first) and emits the terminal
        event. A blocked automatic open is known at once: window.open returned
        no window -> 'blocked'.
     4. Anything short of completion reveals the same-tab link, so the visitor
        can always reach the offers; manual navigation is never disabled.

   Exactly one terminal ow_handshake_result per navigation_id: only the side
   that moves the record out of 'pending' sends it. Analytics is
   fire-and-forget; nothing waits on it before navigating. */
(function () {
    'use strict';
    if (window.__jgDeclineOptions) return;      // never bind listeners twice
    var C = window.jgOfferContext;
    if (!C) return;                             // offer-context.js missing: no ow_* events
    window.__jgDeclineOptions = true;

    var NAV_TTL_MS = 10 * 60 * 1000;
    var ACK_WAIT_MS = 4000;
    var AUTO_ACK_WAIT_MS = 5000;
    var AUTO_OPEN_DELAY_MS = 1500;

    function readJson(id) {
        var el = document.getElementById(id);
        try { return (el && JSON.parse(el.textContent)) || null; } catch (e) { return null; }
    }

    function storage(kind) {
        var s = null;
        try { s = window[kind]; } catch (e) { s = null; }
        return {
            raw: s,
            get: function (k) { try { return s ? s.getItem(k) : null; } catch (e) { return null; } },
            set: function (k, v) { try { if (!s) return false; s.setItem(k, v); return true; } catch (e) { return false; } },
            remove: function (k) { try { if (s) s.removeItem(k); } catch (e) { /* ignore */ } },
            keys: function () {
                var out = [];
                try { for (var i = 0; s && i < s.length; i++) out.push(s.key(i)); } catch (e) { /* ignore */ }
                return out;
            }
        };
    }
    var local = storage('localStorage');
    var session = storage('sessionStorage');

    function newId() {
        var bytes = new Uint8Array(8);
        try { window.crypto.getRandomValues(bytes); } catch (e) {
            for (var i = 0; i < 8; i++) bytes[i] = Math.floor(Math.random() * 256);
        }
        return Array.prototype.map.call(bytes, function (b) { return (b < 16 ? '0' : '') + b.toString(16); }).join('');
    }

    function track(name, props) {
        try { if (typeof window.jgTrack === 'function') window.jgTrack(name, props); } catch (e) { /* never block */ }
    }

    function withNav(url, navId, src) {
        var hashAt = url.indexOf('#');
        var hash = hashAt === -1 ? '' : url.slice(hashAt);
        var rest = hashAt === -1 ? url : url.slice(0, hashAt);
        var q = rest.indexOf('?');
        var path = q === -1 ? rest : rest.slice(0, q);
        var params = (q === -1 ? '' : rest.slice(q + 1)).split('&').filter(function (p) {
            var k = p.split('=')[0];
            return p !== '' && k !== 'nav' && k !== 'nav_src';
        });
        params.push('nav=' + navId, 'nav_src=' + src);
        return path + '?' + params.join('&') + hash;
    }

    var ctx = readJson('ow-routing');
    if (!ctx) return;

    var norm = C.normalize(ctx, typeof navigator !== 'undefined' ? navigator : null);

    function props(extra, placement, group) {
        var p = {
            site: ctx.site,
            tracking_version: ctx.tracking_version,
            environment: norm.environment,
            environment_reason: norm.environment_reason,
            is_test: norm.is_test,
            test_reason: norm.test_reason,
            routing_id: ctx.routing_id || '',
            source_campaign_id: ctx.source_campaign_id,
            source_campaign_status: ctx.source_campaign_status,
            decline_offer_id: 'offerwall',
            placement: placement,
            placement_group: group,
            report_key: C.reportKey(ctx.tracking_version, norm.scope, ctx.source_campaign_id, 'offerwall', group, placement)
        };
        for (var k in extra) if (Object.prototype.hasOwnProperty.call(extra, k)) p[k] = extra[k];
        return p;
    }
    function ctaProps(extra) { return props(extra, ctx.placement, ctx.placement_group); }

    /* ---- routing decision: once per routing_id per tab (a refresh is not a
       second decision). Without a trusted state there is no id to dedupe on.
       Reported on the page placement, grouped by the routing outcome. */
    var decisionKey = 'jg_ow_rd_' + (ctx.routing_id || '');
    if (!ctx.routing_id || session.get(decisionKey) !== '1') {
        if (ctx.routing_id) session.set(decisionKey, '1');
        track('ow_routing_decision', props({
            routing_tier: ctx.routing_tier,
            decline_eligible: C.strictBool(ctx.decline_eligible) === true,
            state_status: ctx.state_status,
            state_reason: ctx.state_reason || '',
            state_conflicts: ctx.state_conflicts || '',
            source_campaign_reason: ctx.source_campaign_reason || '',
            source_campaign_claimed: ctx.source_campaign_claimed || ''
        }, ctx.decision_placement || 'thank_you_page', ctx.decision_placement_group || 'unclassified'));
    }

    if (C.strictBool(ctx.decline_eligible) !== true || !ctx.offerwall_url || !ctx.routing_id) return;

    function prune() {
        var now = Date.now();
        local.keys().forEach(function (k) {
            if (k.indexOf(C.nav.prefix) !== 0 && k.indexOf('jg_ow_ack_') !== 0) return;   // ack: pre-v2 keys
            var ts = 0;
            try { var v = JSON.parse(local.get(k)); ts = typeof v === 'number' ? v : (v && v.ts) || 0; } catch (e) { ts = 0; }
            if (now - ts > NAV_TTL_MS) local.remove(k);
        });
    }

    function registerPending(navId, src, mode) {
        prune();
        if (!local.raw) return false;
        return C.nav.write(local.raw, navId, { rid: ctx.routing_id, src: src, mode: mode, ts: Date.now(), state: 'pending' });
    }

    function terminal(navId, initiator, mode, outcome, reason, startedAt) {
        track('ow_handshake_result', ctaProps({
            navigation_id: navId,
            initiator: initiator,
            open_mode: mode,
            outcome: outcome,
            outcome_reason: reason || '',
            emitter: 'source',
            elapsed_ms: Math.max(0, Date.now() - startedAt)
        }));
    }

    /* Watch a new-tab navigation until the offerwall settles it or the wait
       ends. done(true) once completed by the destination, done(false)
       otherwise. Emits the terminal event only if THIS call ends 'pending'. */
    function watch(navId, initiator, mode, waitMs, win, done) {
        var startedAt = Date.now();
        var finished = false;
        var poll, timer;
        function finish(ok) {
            if (finished) return;
            finished = true;
            clearInterval(poll);
            clearTimeout(timer);
            window.removeEventListener('storage', onStorage);
            done(ok);
        }
        function check(final) {
            if (finished) return;
            var rec = C.nav.read(local.raw, navId);
            if (rec && rec.state !== 'pending') {          // settled by the destination
                finish(rec.state === 'completed' || rec.state === 'late_completed');
                return;
            }
            var closed = false;
            try { closed = !!(win && win.closed); } catch (e) { closed = false; }
            if (closed || final) {
                var outcome = closed ? 'closed' : 'timed_out';
                if (!rec) {
                    terminal(navId, initiator, mode, 'timed_out', 'record_unavailable', startedAt);
                } else if (C.nav.transition(local.raw, navId, 'pending', outcome, Date.now())) {
                    terminal(navId, initiator, mode, outcome, closed ? 'window_closed' : 'no_destination_ack', startedAt);
                } else {                                   // settled between read and write
                    var again = C.nav.read(local.raw, navId);
                    finish(!!again && (again.state === 'completed' || again.state === 'late_completed'));
                    return;
                }
                finish(false);
            }
        }
        function onStorage(e) { if (e && e.key === C.nav.prefix + navId) check(false); }
        window.addEventListener('storage', onStorage);
        poll = setInterval(function () { check(false); }, 250);
        timer = setTimeout(function () { check(true); }, waitMs);
    }

    var button = document.getElementById('view-offers');
    var here = document.getElementById('view-offers-here');
    var status = document.getElementById('view-offers-status');

    function reveal(message) {
        if (status) { status.textContent = message; status.hidden = false; }
        if (here) here.hidden = false;
    }

    // Each link always holds a fresh navigation id, so middle-click / new-tab
    // opens carry one too; it is rotated after every activation.
    function prime(link) {
        if (!link) return;
        var id = newId();
        link.setAttribute('data-nav-id', id);
        link.href = withNav(ctx.offerwall_url, id, 'manual');
    }

    function onActivate(event) {
        if (event.type === 'auxclick' && event.button !== 1) return;
        var link = event.currentTarget;
        var navId = link.getAttribute('data-nav-id');
        var mode = link.getAttribute('data-ow-open') === 'same_tab' ? 'same_tab' : 'new_tab';
        var startedAt = Date.now();
        var stored = registerPending(navId, 'manual', mode);
        track('ow_manual_activate', ctaProps({
            navigation_id: navId,
            open_mode: mode,
            trigger: event.type === 'auxclick' ? 'middle_click' : 'click',
            handshake: stored ? 'pending' : 'not_applicable'
        }));
        setTimeout(function () { prime(link); }, 0);   // after the browser read href
        if (!stored) {
            // No shared record: the destination cannot confirm this navigation.
            terminal(navId, 'manual', mode, 'not_applicable', 'storage_unavailable', startedAt);
            return;
        }
        if (mode === 'new_tab') {
            watch(navId, 'manual', mode, ACK_WAIT_MS, null, function (ok) {
                if (!ok) reveal('If your offers did not open in a new tab, open them here instead.');
            });
        }
        // same_tab: this page is leaving; the offerwall settles the record.
    }

    [button, here].forEach(function (link) {
        if (!link) return;
        prime(link);
        link.addEventListener('click', onActivate);
        link.addEventListener('auxclick', onActivate);
    });

    /* ---- automatic opening: once per routing_id per tab. If the flag cannot
       be stored, skip it rather than reopen on every refresh. Opened without
       the 'noopener' feature so a blocked popup is detectable (window.open
       then returns null); opener is cleared on the new window right away. */
    var openedKey = 'jg_offerwall_opened_' + ctx.routing_id;
    setTimeout(function () {
        if (session.get(openedKey) === '1' || !session.set(openedKey, '1')) return;
        var navId = newId();
        var startedAt = Date.now();
        var stored = registerPending(navId, 'auto', 'auto');
        var win = null;
        try { win = window.open(withNav(ctx.offerwall_url, navId, 'auto'), '_blank'); } catch (e) { win = null; }
        if (win) { try { win.opener = null; } catch (e) { /* cross-origin: ignore */ } }

        track('ow_destination_init', ctaProps({
            navigation_id: navId,
            open_mode: 'auto',
            handshake: !stored ? 'not_applicable' : (win ? 'pending' : 'blocked')
        }));

        if (!stored) {
            terminal(navId, 'auto', 'auto', 'not_applicable', 'storage_unavailable', startedAt);
            if (!win) reveal('Your offers may not have opened automatically. Select View offers to see them.');
            return;
        }
        if (!win) {
            if (C.nav.transition(local.raw, navId, 'pending', 'blocked', Date.now())) {
                terminal(navId, 'auto', 'auto', 'blocked', 'popup_blocked', startedAt);
            }
            reveal('Your offers may not have opened automatically. Select View offers to see them.');
            return;
        }
        watch(navId, 'auto', 'auto', AUTO_ACK_WAIT_MS, win, function (ok) {
            if (!ok) reveal('Your offers may not have opened automatically. Select View offers to see them.');
        });
    }, AUTO_OPEN_DELAY_MS);
}());
