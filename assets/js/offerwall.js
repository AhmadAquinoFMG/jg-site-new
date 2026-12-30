(function () {
    'use strict';
    if (window.__jgOfferwall) return;       // never bind listeners twice
    window.__jgOfferwall = true;

    function eventProps(card) {
        return {
            offer_id: card.getAttribute('data-offer-id') || '',
            offer_name: card.getAttribute('data-offer-name') || '',
            offer_position: Number(card.getAttribute('data-offer-position') || 0),
            is_sponsored: card.getAttribute('data-offer-sponsored') === 'true'
        };
    }

    function track(name, props) {
        if (typeof window.jgTrack === 'function') window.jgTrack(name, props || {});
    }

    /* sub10 = "<affid>_<partner name>" (offerwall.php, #offerwall-tracking) on
       every https link to the Everflow tracking domain, whatever the offer or
       oid. Replaces any existing sub10; with no value, strips a stale one.
       Other query params are left byte-for-byte as they were. */
    var tracking = {};
    function readTracking() {
        var el = document.getElementById('offerwall-tracking');
        try { tracking = (el && JSON.parse(el.textContent)) || {}; } catch (e) { tracking = {}; }
    }

    function isEverflowLink(href) {
        var domain = String(tracking.domain || '').toLowerCase().replace(/^www\./, '');
        var match = /^https:\/\/([^\/?#:]+)(?::443)?(?:[\/?#]|$)/i.exec(href);
        if (!domain || !match) return false;
        var host = match[1].toLowerCase();
        return host === domain || host === 'www.' + domain;
    }

    function setSub10(link) {
        var href = link.href;
        if (typeof href !== 'string' || !isEverflowLink(href)) return;

        var hashAt = href.indexOf('#');
        var hash = hashAt === -1 ? '' : href.slice(hashAt);
        var rest = hashAt === -1 ? href : href.slice(0, hashAt);
        var queryAt = rest.indexOf('?');
        var path = queryAt === -1 ? rest : rest.slice(0, queryAt);
        var params = (queryAt === -1 ? '' : rest.slice(queryAt + 1)).split('&').filter(function (param) {
            var key = param.split('=')[0];
            try { key = decodeURIComponent(key); } catch (e) { /* keep raw key */ }
            return param !== '' && key !== 'sub10';
        });
        if (typeof tracking.sub10 === 'string' && tracking.sub10 !== '') {
            params.push('sub10=' + encodeURIComponent(tracking.sub10));
        }
        link.href = path + (params.length ? '?' + params.join('&') : '') + hash;
    }

    function onLinkActivate(event) {
        var link = event.target && event.target.closest && event.target.closest('a[href]');
        if (link) setSub10(link);
    }

    document.addEventListener('DOMContentLoaded', function () {
        readTracking();
        // Capture phase, before navigation. mousedown also covers middle- and
        // right-click "open in new tab"; click covers keyboard and touch.
        document.addEventListener('mousedown', onLinkActivate, true);
        document.addEventListener('click', onLinkActivate, true);

        var cards = Array.prototype.slice.call(document.querySelectorAll('.offer-card'));
        track('event_view_offerwall', { offer_count: cards.length });

        if ('IntersectionObserver' in window) {
            var observer = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (!entry.isIntersecting) return;
                    track('event_offer_impression', eventProps(entry.target));
                    observer.unobserve(entry.target);
                });
            }, { threshold: 0.5 });
            cards.forEach(function (card) { observer.observe(card); });
        }

        document.addEventListener('click', function (event) {
            var link = event.target.closest && event.target.closest('[data-offer-cta]');
            if (!link) return;
            var card = link.closest('.offer-card');
            if (!card) return;

            var props = eventProps(card);
            props.cta_text = link.getAttribute('data-cta-text') || '';
            track('event_offer_click', props);
        });

        offerAnalytics();
    });

    /* ------------------------------------------------------------------
       Offer analytics v1 (docs/offer-analytics.md). The legacy events above
       stay for bin/funnel-slack-report.php; the two streams overlap and must
       never be summed. Context: #offerwall-analytics (offerwall.php).

       ow_view        once per display, only while the tab is visible
       ow_impression  once per display per usable card: >= min_ratio of the
                      card in the viewport for >= min_ms continuously, tab
                      visible. Never derived from pageviews or card counts.
       ow_click       every CTA activation, repeats included, flagged with
                      impression_matched and first_matched_click (both per
                      offer + placement within the display).
       ow_handshake_result  the terminal outcome of the thank-you navigation,
                      when THIS load settled it (completed / invalid_state).
       Test vs live, is_test and report keys: assets/js/offer-context.js.
       ------------------------------------------------------------------ */
    var NAV_TTL_MS = 10 * 60 * 1000;

    function store(kind) {
        var s = null;
        try { s = window[kind]; } catch (e) { s = null; }
        return {
            get: function (k) { try { return s ? s.getItem(k) : null; } catch (e) { return null; } },
            set: function (k, v) { try { if (s) s.setItem(k, v); } catch (e) { /* ignore */ } },
            remove: function (k) { try { if (s) s.removeItem(k); } catch (e) { /* ignore */ } }
        };
    }

    function newId() {
        var bytes = [];
        var buf = typeof Uint8Array === 'function' ? new Uint8Array(8) : null;
        try { window.crypto.getRandomValues(buf); bytes = Array.prototype.slice.call(buf); } catch (e) {
            for (var i = 0; i < 8; i++) bytes.push(Math.floor(Math.random() * 256));
        }
        return bytes.map(function (b) { return (b < 16 ? '0' : '') + b.toString(16); }).join('');
    }

    function queryParam(name) {
        var search = (window.location && window.location.search) || '';
        var parts = search.replace(/^\?/, '').split('&');
        for (var i = 0; i < parts.length; i++) {
            var kv = parts[i].split('=');
            if (kv[0] === name) { try { return decodeURIComponent(kv[1] || ''); } catch (e) { return ''; } }
        }
        return '';
    }

    function navigationEntry() {
        try {
            var entry = window.performance.getEntriesByType('navigation')[0];
            if (entry && entry.type) return entry.type;          // navigate | reload | back_forward | prerender
        } catch (e) { /* older browsers */ }
        return 'unknown';
    }

    /* Destination half of the handshake (protocol: assets/js/offer-context.js,
       docs/offer-analytics.md). manual / auto only from a record the thank-you
       page wrote for THIS routing_id; the URL's nav_src is a claim and decides
       nothing.

         source        direct        no nav id and no routing state
                       unattributed  no nav id but a trusted routing state (the
                                     wall was reached without the handshake,
                                     e.g. JS had not primed the link yet)
                       manual / auto a validated record
                       unknown       anything that failed validation (reason)
         handshake     completed | late | repeat | duplicate | invalid_state |
                       not_applicable
         terminal      set when THIS load settled a pending record: the caller
                       emits ow_handshake_result for it. */
    function classifyNavigation(ctx) {
        var C = window.jgOfferContext;
        var localStore = null;
        try { localStore = window.localStorage; } catch (e) { localStore = null; }
        var session = store('sessionStorage');
        var entry = navigationEntry();
        var navId = queryParam('nav');
        var claimed = queryParam('nav_src');
        var result = { id: '', source: 'direct', reason: '', entry: entry, claimed: claimed, handshake: 'not_applicable', terminal: null };
        function fail(reason, handshake) { result.source = 'unknown'; result.reason = reason; result.handshake = handshake; return result; }

        if (navId === '') {
            if (ctx.routing_id) { result.source = 'unattributed'; result.reason = 'no_navigation_id'; }
            return result;
        }
        if (!/^[a-f0-9]{16}$/.test(navId)) return fail('malformed_navigation_id', 'invalid_state');
        result.id = navId;

        // Same tab, same navigation again (refresh, back/forward): the source
        // already established, never a second activation or terminal event.
        var seen = session.get('jg_ow_seen_' + navId);
        if (seen === 'manual' || seen === 'auto') {
            result.source = seen;
            result.entry = entry === 'navigate' ? 'repeat' : entry;
            result.handshake = 'repeat';
            return result;
        }

        var rec = C.nav.read(localStore, navId);
        if (!rec) return fail('no_pending_navigation', 'invalid_state');   // other browser context, cleared, copied link
        var mode = rec.mode || (rec.src === 'auto' ? 'auto' : 'new_tab');
        var settle = function (reason) {
            if (C.nav.transition(localStore, navId, 'pending', 'invalid_state', Date.now())) {
                result.terminal = { outcome: 'invalid_state', reason: reason, initiator: rec.src, mode: mode, ts: rec.ts };
            }
            return fail(reason, 'invalid_state');
        };
        if (!(Date.now() - (rec.ts || 0) <= NAV_TTL_MS)) return settle('navigation_expired');
        if (!ctx.routing_id || rec.rid !== ctx.routing_id) return settle('routing_mismatch');
        if (rec.src !== 'manual' && rec.src !== 'auto') return settle('bad_pending_source');

        if (C.nav.transition(localStore, navId, 'pending', 'completed', Date.now())) {
            result.handshake = 'completed';
            result.terminal = { outcome: 'completed', reason: '', initiator: rec.src, mode: mode, ts: rec.ts };
        } else if (C.nav.transition(localStore, navId, ['timed_out', 'blocked', 'closed'], 'late_completed', Date.now())) {
            result.handshake = 'late';                 // source already sent its terminal outcome
        } else {
            return fail('navigation_already_used', 'duplicate');   // a second tab on the same link
        }
        result.source = rec.src;
        session.set('jg_ow_seen_' + navId, rec.src);
        return result;
    }

    function offerAnalytics() {
        var C = window.jgOfferContext;
        if (!C) return;                                 // offer-context.js missing: no ow_* events
        var el = document.getElementById('offerwall-analytics');
        var ctx = null;
        try { ctx = (el && JSON.parse(el.textContent)) || null; } catch (e) { ctx = null; }
        if (!ctx) return;

        var norm = C.normalize(ctx, typeof navigator !== 'undefined' ? navigator : null);
        var scope = norm.scope;
        var rule = ctx.impression_rule || { min_ratio: 0.5, min_ms: 1000 };
        var nav = classifyNavigation(ctx);
        var cards = Array.prototype.slice.call(document.querySelectorAll('.offer-card'));
        var usable = cards.filter(function (c) { return c.getAttribute('data-offer-usable') === 'true'; });

        var view = null;
        var observer = null;

        function visible() { return document.visibilityState === undefined || document.visibilityState === 'visible'; }

        function common(extra) {
            var p = {
                site: ctx.site,
                tracking_version: ctx.tracking_version,
                environment: norm.environment,
                environment_reason: norm.environment_reason,
                is_test: norm.is_test,
                test_reason: norm.test_reason,
                routing_id: ctx.routing_id || '',
                navigation_id: nav.id,
                navigation_source: nav.source,
                navigation_entry: nav.entry,
                offerwall_view_id: view ? view.id : '',
                source_campaign_id: ctx.source_campaign_id,
                source_campaign_status: ctx.source_campaign_status
            };
            for (var k in extra) if (Object.prototype.hasOwnProperty.call(extra, k)) p[k] = extra[k];
            return p;
        }

        function cardProps(card) {
            var offer = card.getAttribute('data-offer-id') || '';
            var placement = card.getAttribute('data-placement') || '';
            var dest = card.getAttribute('data-destination-offer-id') || '';
            var group = card.getAttribute('data-placement-group') || 'unclassified';
            var p = {
                decline_offer_id: offer,
                placement: placement,
                placement_group: group,
                offer_position: Number(card.getAttribute('data-offer-position') || 0),
                link_source: card.getAttribute('data-link-source') || '',
                report_key: C.reportKey(ctx.tracking_version, scope, ctx.source_campaign_id, offer, group, placement)
            };
            if (dest !== '') p.destination_offer_id = dest;
            return p;
        }

        /* Impressions and click matching are per offer AND placement within one
           display: the same offer in two placements is two displays. */
        function displayKey(card) {
            return (card.getAttribute('data-offer-id') || '') + '|' + (card.getAttribute('data-placement') || '');
        }

        function clearTimers() {
            if (!view) return;
            for (var id in view.timers) if (Object.prototype.hasOwnProperty.call(view.timers, id)) clearTimeout(view.timers[id]);
            view.timers = {};
        }

        function arm(card) {
            var id = displayKey(card);
            if (card.getAttribute('data-offer-usable') !== 'true') return;   // no CTA, no impression
            if (!view || !view.sent || view.impressed[id] || view.timers[id] || !visible()) return;
            view.timers[id] = setTimeout(function () {
                delete view.timers[id];
                if (!view.inView[id] || !visible() || view.impressed[id]) return;
                view.impressed[id] = true;
                track('ow_impression', common(cardProps(card)));
            }, rule.min_ms);
        }

        function disarm(card) {
            var id = displayKey(card);
            if (view && view.timers[id]) { clearTimeout(view.timers[id]); delete view.timers[id]; }
        }

        function sendView() {
            if (!view || view.sent || !visible()) return;
            view.sent = true;
            var d = ctx.link_diag || {};
            track('ow_view', common({
                placement: 'offerwall_page',
                placement_group: ctx.placement_group,
                placement_reason: ctx.placement_reason || '',
                routing_tier: ctx.routing_tier || 'unknown',
                state_status: ctx.state_status,
                state_reason: ctx.state_reason || '',
                state_conflicts: ctx.state_conflicts || '',
                source_campaign_reason: ctx.source_campaign_reason || '',
                source_campaign_claimed: ctx.source_campaign_claimed || '',
                navigation_reason: nav.reason,
                navigation_claimed: nav.claimed,
                navigation_handshake: nav.handshake,
                // Counted from the cards actually on the page...
                cards_rendered: cards.length,
                cards_usable: usable.length,
                // ...and from the server's link resolution (candidates before
                // hiding), so the two can be reconciled.
                links_candidates: d.candidates || 0,
                links_rendered: d.rendered || 0,
                links_usable: d.usable || 0,
                links_unusable: d.unusable || 0,
                links_hidden: d.hidden || 0,
                links_generated: d.generated || 0,
                links_fallback: d.fallback || 0,
                links_affected: (d.affected || []).join(',').slice(0, 450),
                links_failures: (d.failures || []).join(',').slice(0, 450),
                impression_support: !!observer,
                report_key: C.reportKey(ctx.tracking_version, scope, ctx.source_campaign_id, 'offerwall', ctx.placement_group, 'offerwall_page')
            }));
            usable.forEach(function (card) { if (view.inView[displayKey(card)]) arm(card); });
        }

        function startView() {
            clearTimers();
            view = { id: newId(), sent: false, impressed: {}, inView: view ? view.inView : {}, timers: {}, clicks: {}, matched: {} };
            sendView();
        }

        if (typeof window.IntersectionObserver === 'function') {
            observer = new window.IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    var id = displayKey(entry.target);
                    var inside = entry.isIntersecting && entry.intersectionRatio >= rule.min_ratio;
                    view.inView[id] = inside;
                    if (inside) arm(entry.target); else disarm(entry.target);
                });
            }, { threshold: [0, rule.min_ratio, 1] });
        }

        // Terminal handshake outcome, when this load settled a pending record
        // (classifyNavigation). Sent once: a reload finds the record settled.
        if (nav.terminal) {
            track('ow_handshake_result', common({
                initiator: nav.terminal.initiator,
                open_mode: nav.terminal.mode,
                outcome: nav.terminal.outcome,
                outcome_reason: nav.terminal.reason,
                emitter: 'destination',
                elapsed_ms: Math.max(0, Date.now() - (nav.terminal.ts || Date.now())),
                placement: 'offerwall_page',
                placement_group: ctx.placement_group,
                report_key: C.reportKey(ctx.tracking_version, scope, ctx.source_campaign_id, 'offerwall', ctx.placement_group, 'offerwall_page')
            }));
        }

        startView();
        if (observer) usable.forEach(function (card) { observer.observe(card); });

        document.addEventListener('visibilitychange', function () {
            if (!visible()) { clearTimers(); return; }
            if (!view.sent) { sendView(); return; }
            usable.forEach(function (card) { if (view.inView[displayKey(card)]) arm(card); });
        });

        // bfcache restore: a new display of the same page, impressions re-armed.
        window.addEventListener('pageshow', function (event) {
            if (!event.persisted) return;
            nav.entry = 'back_forward';
            startView();
        });
        window.addEventListener('pagehide', clearTimers);

        function onCta(event) {
            if (event.type === 'auxclick' && event.button !== 1) return;
            var link = event.target && event.target.closest && event.target.closest('[data-offer-cta]');
            var card = link && link.closest('.offer-card');
            if (!card || card.getAttribute('data-offer-usable') !== 'true') return;
            var id = displayKey(card);
            view.clicks[id] = (view.clicks[id] || 0) + 1;
            var matched = !!view.impressed[id];
            var firstMatched = matched && !view.matched[id];
            if (firstMatched) view.matched[id] = true;
            var p = cardProps(card);
            p.click_seq = view.clicks[id];
            p.impression_matched = matched;
            p.first_matched_click = firstMatched;
            p.trigger = event.type === 'auxclick' ? 'middle_click' : 'click';
            track('ow_click', common(p));
        }
        document.addEventListener('click', onCta);
        document.addEventListener('auxclick', onCta);
    }
}());
