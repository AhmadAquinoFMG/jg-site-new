<?php
/**
 * Site header: centered logo with a thin underline, plus a click-to-call CTA
 * pinned top right with the CTA number (['brand']['cta_phone'], falling back
 * to ['brand']['phone']) on every page that uses this header. $cfg from the page.
 *
 * CallGrid swaps the number for a pooled one per visitor when
 * ['callgrid']['header_source_id'] is set; on thank-you.php that also swaps the
 * CALL NOW button, which carries the same number. A page can still opt out with
 * $headerCallgrid = false; whenever header tracking is off, data-no-dni keeps any
 * other CallGrid instance off this number.
 *
 * Includes share the page's scope, so every variable here is $header-prefixed:
 * thank-you.php keeps the routed buyer's number in $ctaPhone / $ctaTel.
 */
$brand          = $cfg['brand'];
$headerCtaPhone = (string) ($brand['cta_phone'] ?? $brand['phone'] ?? '');
$headerCtaTel   = '';
if ($headerCtaPhone !== '') {
    $headerDigits = preg_replace('/\D/', '', $headerCtaPhone);
    $headerCtaTel = strlen($headerDigits) === 10 ? '+1' . $headerDigits
            : (strlen($headerDigits) === 11 && $headerDigits[0] === '1' ? '+' . $headerDigits : $headerDigits);
}
$headerCg   = $cfg['callgrid'] ?? [];
$headerCgOn = ($headerCallgrid ?? true) && $headerCtaPhone !== ''
    && !empty($headerCg['enabled']) && ($headerCg['organization_id'] ?? '') !== ''
    && ($headerCg['header_source_id'] ?? '') !== '';
?>
<header class="site-header">
    <div class="header-inner">
        <a class="logo" href="index.php" aria-label="<?= htmlspecialchars($brand['name']) ?>">
            <img src="<?= htmlspecialchars($brand['logo_header']) ?>"
                 alt="<?= htmlspecialchars($brand['name']) ?> logo" width="200" height="44" fetchpriority="high">
        </a>
        <?php if ($headerCtaPhone !== ''): ?>
        <a class="header-cta"<?= $headerCgOn ? '' : ' data-no-dni' ?> href="tel:<?= htmlspecialchars($headerCtaTel) ?>">
            <svg class="header-cta-icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">
                <path fill="currentColor" d="M6.62 10.79a15.05 15.05 0 0 0 6.59 6.59l2.2-2.2a1 1 0 0 1 1.02-.24c1.12.37 2.33.57 3.57.57a1 1 0 0 1 1 1V20a1 1 0 0 1-1 1A17 17 0 0 1 3 4a1 1 0 0 1 1-1h3.5a1 1 0 0 1 1 1c0 1.25.2 2.45.57 3.57a1 1 0 0 1-.25 1.02l-2.2 2.2z"/>
            </svg>
            <span class="header-cta-text">
                <span class="header-cta-label">Speak with a debt specialist</span>
                <span class="header-cta-number"><?= htmlspecialchars($headerCtaPhone) ?></span>
            </span>
        </a>
        <?php endif; ?>
    </div>
</header>
<?php if ($headerCgOn): ?>
<script>
    // After window load: attribution.js has repaired the query string by then,
    // and the SDK stays out of the page's first paint. Until a number is
    // assigned (or if none is free) the button dials its own number.
    window.addEventListener('load', function () {
        if (document.querySelector('script[src*="callgrid.com"]')) return;
        var tags = {};
        try {
            // Attribution only: the offerwall URL also carries the lead's details.
            var params = new URLSearchParams(location.search);
            ['affid', 'oid', 'source_id', 'sub1', 'sub2', 'sub3', 'sub4', 'sub5', 'sub6', 'sub7',
             'sub8', 'sub9', 'sub10', 'uid', 'ef_transaction_id', 'utm_source', 'utm_medium',
             'utm_campaign', 'utm_term', 'utm_content'].forEach(function (name) {
                var value = (params.get(name) || '').trim();
                if (value) tags[name] = value.slice(0, 255);
            });
        } catch (e) { tags = {}; }
        var script = document.createElement('script');
        script.src = <?= json_encode($headerCg['src'], JSON_UNESCAPED_SLASHES) ?>;
        script.dataset.organizationId = <?= json_encode($headerCg['organization_id']) ?>;
        script.dataset.campaignSourceId = <?= json_encode($headerCg['header_source_id']) ?>;
        // Swap this number only, never the footer's or a partner's.
        script.dataset.targetPhoneNumber = <?= json_encode($headerCtaTel) ?>;
        script.dataset.tags = JSON.stringify(tags);
        script.async = true;
        document.head.appendChild(script);
    });
</script>
<?php endif; ?>
