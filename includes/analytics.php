<?php
/**
 * Umami analytics tag. Renders the tracking script only when a website ID is
 * configured (config.php → ['umami']), so local/dev runs stay clean.
 *
 * Funnel events are named after the DATA THEY COLLECT, never the step's position,
 * so a name survives steps being inserted, moved or removed:
 *
 *   event_view_landing, event_choice_<field>,
 *   event_engage_<field>, event_*_click             index.php
 *   event_view_<field>, event_<field>_complete,
 *   event_abandon_<field>, event_resume_<field>,
 *   event_submit_attempt, event_address_resolved    assets/js/funnel.js
 *   event_view_thank_you, event_call_click          thank-you.php
 *
 * bin/funnel-slack-report.php reads exactly these names — rename on one side and
 * the Slack digest silently reports zeroes.
 *
 * NOTE the `defer` below: window.umami does not exist while a page's classic
 * scripts run, so load-time events must go through window.jgTrack
 * (includes/track.php), which every page includes right after this one.
 *
 * $cfg is provided by the including page.
 */
$umami = $cfg['umami'] ?? [];
if (empty($umami['website_id']) || empty($umami['src'])) {
    return; // analytics disabled
}
$e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
?>
<script>
    /* Umami beforeSend hook: an ALLOWLIST of query params survives on every URL
       the tracker reports (page url and referrer); everything else is dropped.
       thank-you.php's URL carries the lead's name, email, phone, address, DOB,
       IP and user agent for CallGrid; a denylist would let any new one through. Also dropped: click ids (gclid, fbclid,
       ...), ef_transaction_id, lead_id, the signed routing token (rs) and the
       QA ?test= token. Kept: campaign/source params Umami reports on, plus the
       nonpersonal routing/navigation ids. */
    window.jgUmamiBeforeSend = function (type, payload) {
        var KEEP = /^(utm_[a-z]+|affid|oid|source_id|sub(10|[1-9])|lp_subid[1-6]|route|decline|rid|nav|nav_src)$/;
        function scrub(u) {
            if (!u || u.indexOf('?') === -1) return u;
            try {
                var abs = new URL(u, location.origin);
                var drop = [];
                abs.searchParams.forEach(function (v, k) { if (!KEEP.test(k)) drop.push(k); });
                drop.forEach(function (k) { abs.searchParams.delete(k); });
                // Umami reports the url as a path; keep the shape it was given.
                return /^https?:/i.test(u) ? abs.toString() : abs.pathname + abs.search + abs.hash;
            } catch (e) { return u.split('?')[0]; }
        }
        if (payload) {
            payload.url = scrub(payload.url);
            payload.referrer = scrub(payload.referrer);
        }
        return payload;
    };
</script>
<script defer src="<?= $e($umami['src']) ?>"
        data-website-id="<?= $e($umami['website_id']) ?>"
        data-before-send="jgUmamiBeforeSend"></script>
