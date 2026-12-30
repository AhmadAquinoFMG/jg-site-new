/* Offer analytics context, shared by assets/js/decline-options.js (thank-you)
   and assets/js/offerwall.js. Loaded right before either of them.

   The server decides test vs live once (offer_analytics_context() in
   includes/routing-state.php) and renders scope, is_test and test_reason into
   the page. This file only normalises what it was given:

     - flags are parsed strictly: true / 1 / "1" / "true" and false / 0 / "0" /
       "false". Anything else is invalid, never truthy-guessed ("false" is a
       non-empty string and would be truthy in plain JavaScript).
     - scope is 'live' only when the server said live, the environment is
       production and the flag is a valid false. Missing or invalid context is
       'test', never clean live traffic.
     - the browser may only downgrade: an automated browser (navigator.webdriver)
       turns live into test with test_reason 'automation'. It never upgrades.
     - is_test is always exactly scope === 'test', so an event's is_test and its
       report key can never disagree.

   report_key: "<version>|<live|test>|<source>|<offer>|<group>.<placement>"
   (offer_report_key() in includes/routing-state.php). */
(function (root) {
    'use strict';
    if (root.jgOfferContext) return;

    function strictBool(v) {
        if (v === true || v === 1 || v === '1' || v === 'true') return true;
        if (v === false || v === 0 || v === '0' || v === 'false') return false;
        return null;
    }

    function clean(v) {
        return String(v === undefined || v === null || v === '' ? 'unknown' : v).replace(/[^A-Za-z0-9_-]/g, '_');
    }

    function reportKey(version, scope, source, offer, group, placement) {
        return [clean(version), scope === 'live' ? 'live' : 'test', clean(source), clean(offer),
            clean(group) + '.' + clean(placement)].join('|');
    }

    /* -> { environment, environment_reason, scope, is_test, test_reason } */
    function normalize(ctx, navigator) {
        ctx = ctx || {};
        var flag = strictBool(ctx.is_test);
        var environment = typeof ctx.environment === 'string' && ctx.environment ? ctx.environment : 'unknown';
        var serverReason = typeof ctx.test_reason === 'string' ? ctx.test_reason : '';
        var automation = !!(navigator && navigator.webdriver === true);
        var reason;

        if (flag === null) reason = 'invalid_test_flag';
        else if (flag === true) reason = serverReason || 'test_flag';
        else if (ctx.scope !== 'live') reason = serverReason || 'scope_not_live';
        else if (environment !== 'production') reason = 'environment_' + environment;
        else if (automation) reason = 'automation';
        else reason = '';

        return {
            environment: environment,
            environment_reason: typeof ctx.environment_reason === 'string' ? ctx.environment_reason : '',
            scope: reason === '' ? 'live' : 'test',
            is_test: reason !== '',
            test_reason: reason
        };
    }

    /* ---- Navigation handshake record (docs/offer-analytics.md) ----------
       localStorage jg_ow_nav_<navigation_id> = { rid, src, mode, ts, state }
       written by the thank-you page BEFORE it navigates, shared with the
       offerwall tab (same origin; sessionStorage is not shared across tabs).

       state  pending -> completed       offerwall validated it in time
              pending -> timed_out       no destination within the wait
              pending -> blocked         window.open returned no window
              pending -> closed          the opened window closed first
              pending -> invalid_state   offerwall found it but it failed
                                         validation (other routing id, ...)
              timed_out|blocked|closed -> late_completed
                                         the destination arrived after all

       Whoever moves a record out of 'pending' emits the one terminal
       ow_handshake_result for that navigation_id; nobody else does. */
    var NAV_PREFIX = 'jg_ow_nav_';

    function readNav(store, id) {
        var raw = null;
        try { raw = store.getItem(NAV_PREFIX + id); } catch (e) { return null; }
        if (!raw) return null;
        try {
            var rec = JSON.parse(raw);
            return rec && typeof rec === 'object' ? rec : null;
        } catch (e) { return null; }
    }

    function writeNav(store, id, rec) {
        try { store.setItem(NAV_PREFIX + id, JSON.stringify(rec)); return true; } catch (e) { return false; }
    }

    /* Move the record from one of `from` (string or list) to `to`; true when
       this call made the move. Read-check-write: two tabs racing inside one
       event-loop turn is the only way both could win. */
    function transitionNav(store, id, from, to, now) {
        var rec = readNav(store, id);
        var allowed = typeof from === 'string' ? [from] : from;
        if (!rec || allowed.indexOf(rec.state) === -1) return false;
        rec.state = to;
        rec.at = now;
        return writeNav(store, id, rec);
    }

    root.jgOfferContext = {
        strictBool: strictBool, clean: clean, reportKey: reportKey, normalize: normalize,
        nav: { prefix: NAV_PREFIX, read: readNav, write: writeNav, transition: transitionNav }
    };
}(typeof window !== 'undefined' ? window : this));
