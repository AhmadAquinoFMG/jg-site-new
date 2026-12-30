<?php
declare(strict_types=1);

$cfg = require __DIR__ . '/config.php';
require __DIR__ . '/includes/assets.php';
$offerwall = require __DIR__ . '/includes/offerwall-campaigns.php';
$e = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/* ---------------------------------------- routing state + bound attribution
   ?rid= (+ ?rs=) names the submission that opened this wall
   (includes/routing-state.php). With a trusted state, its attribution is the
   one the page acts on — CTA subs, sub10, the source-offer filter — and any
   different URL value is ignored and reported as a conflict. Without one
   (direct visit, expired, tampered) the URL values are used as before but the
   visit is analytics-unclassified: it never counts toward decline CTR. The
   cards themselves are the same either way. */
require_once __DIR__ . '/includes/routing-state.php';
$routingResolved = routing_state_resolve($_GET, $_SESSION, $cfg, time());
$routingState = $routingResolved['state'];
$attr = $_GET;
if ($routingState !== null) {
    $boundKeys = $routingResolved['status'] === 'session'
        ? offerwall_attribution_keys()
        : ['affid', 'oid', 'ef_transaction_id'];
    foreach ($boundKeys as $key) {
        $attr[$key] = (string) ($routingState['attribution'][$key] ?? '');
    }
    unset($attr['transaction_id']);   // the bound ef_transaction_id is the click
}
$routingConflicts = $routingState !== null ? routing_state_conflicts($routingState, $_GET) : [];

$oid = is_string($attr['oid'] ?? null) ? trim($attr['oid']) : '';
$campaigns = array_values(array_filter(
    $offerwall['campaigns'],
    static fn(array $campaign): bool => ($campaign['enabled'] ?? true) !== false
        && (!isset($campaign['source_offer_ids']) || in_array($oid, $campaign['source_offer_ids'], true))
));

/* ---------------------------------------- student-loan card (conditional)
   Shown only to a lead Equifax found a student-loan balance for that was NOT
   already sold to the student buyer (lead_routing_decision()'s student_offer).

   The routing state is authoritative: its student_offer is the permission to
   render the card, and the session copy also holds the balance. The signed URL
   copy carries the permission but not the balance, so the ?student_debt=
   display hint supplies the number there. With no trusted state, the URL hint
   alone decides, as before — but never the session-wide student_debt key, which
   a different submission in this browser may have written.

   The card promises nothing conditional. Someone can append
   ?student_debt=999999 and see it; what they get is a card and a number in a
   sentence, no eligibility, no rate, no pricing. Never let this value reach
   anything that decides an outcome — and note it is deliberately excluded from
   offerwall_attribution_keys(), so no partner CTA can interpolate it. */
$urlStudentDebt = max(0, (int) ($_GET['student_debt'] ?? 0));
if ($routingState !== null) {
    $studentDebt = !$routingState['student_offer'] ? 0
        : ($routingResolved['status'] === 'session' ? (int) ($routingState['student_debt'] ?? 0) : $urlStudentDebt);
} else {
    $studentDebt = $urlStudentDebt;
}
$studentCampaigns = $studentDebt > 0 ? ($offerwall['student_campaigns'] ?? []) : [];

/* Partner CTA links may carry {placeholder} tokens named after any attribution
   key decline_offerwall_url() carries onto this page's URL (see
   offerwall_attribution_keys()). {transaction_id} is an alias for Everflow's
   ef_transaction_id. Values are URL-encoded; a token with no value becomes
   empty rather than reaching the partner as literal "{sub2}". */
$ctaTokens = [];
foreach (offerwall_attribution_keys() as $key) {
    $ctaTokens['{' . $key . '}'] = $attr[$key] ?? '';
}
$ctaTokens['{transaction_id}'] = $attr['ef_transaction_id'] ?? $attr['transaction_id'] ?? '';
$fillCta = static function (string $url) use ($ctaTokens, $cfg, $attr): string {
    $url = strtr($url, array_map(static fn($v): string => rawurlencode(trim((string) $v)), $ctaTokens));
    return decline_offerwall_cta_url($url, $attr, $cfg['everflow']);
};

/* Campaigns tagged with an Everflow offer id get a tracking link generated for
   affiliate 1071 (OFFERWALL_EF_AFFILIATE_ID), never the visitor's ?affid=.
   Anything everflow_tracking_link() can't produce keeps its static cta_link;
   cards that opt in can display an unavailable status when no link is found.
   The visitor's publisher rides sub10 instead, set by offerwall.js.
   Annotated first, so the diagnostics see the candidates the filter drops. */
require_once __DIR__ . '/includes/logger.php';
require_once __DIR__ . '/includes/everflow.php';
logger($cfg);   // honour LOG_DIR / LOG_LEVEL, as submit.php does
$candidates       = everflow_offerwall_annotate($campaigns, $cfg['everflow']);
$studentCandidates = everflow_offerwall_annotate($studentCampaigns, $cfg['everflow']);
$campaigns         = everflow_offerwall_renderable($candidates);
$studentCampaigns  = everflow_offerwall_renderable($studentCandidates);
$linkDiag          = everflow_offerwall_link_diagnostics(array_merge($candidates, $studentCandidates));
if ($linkDiag['affected'] !== []) {
    app_log('warning', 'offerwall', 'offer_links_degraded', $linkDiag);
}

$affid = is_string($attr['affid'] ?? null) ? $attr['affid'] : '';
$tracking = [
    'sub10' => everflow_offerwall_sub10($affid, $cfg['everflow']),
    'domain' => (string) ($cfg['everflow']['domain'] ?? 'www.f0cg2trk.com'),
];

$inSponsoredSection = static fn(array $campaign): bool => !empty($campaign['sponsored'])
    && ($campaign['sponsored_section'] ?? true);
usort($campaigns, static fn(array $a, array $b): int => $inSponsoredSection($a) <=> $inSponsoredSection($b));

/* ---------------------------------------- offer analytics (docs/offer-analytics.md)
   Nonpersonal context for assets/js/offerwall.js. The source campaign counts
   only when bound to a trusted routing state; a URL-only claim is reported as
   source_campaign_claimed and the key uses 'unknown'. */
$oa = $cfg['offer_analytics'] ?? [];
$owScope = offer_analytics_context((string) ($_SERVER['HTTP_HOST'] ?? ''), $cfg, $routingState, $_GET);
$owPageGroup = offer_placement_group('offerwall_page', $routingState, $routingResolved['status']);
$owContext = [
    'site' => (string) ($oa['site'] ?? ''),
    'tracking_version' => (string) ($oa['tracking_version'] ?? 'ow1'),
    'environment' => $owScope['environment'],
    'environment_reason' => $owScope['environment_reason'],
    'scope' => $owScope['scope'],
    'is_test' => $owScope['is_test'],
    'test_reason' => $owScope['test_reason'],
    'routing_id' => $routingState['routing_id'] ?? '',
    'routing_tier' => $routingState['tier'] ?? 'unknown',
    'state_status' => $routingResolved['status'],
    'state_reason' => $routingResolved['reason'],
    'state_conflicts' => implode(',', $routingConflicts),
    'source_campaign_id' => $routingState['source_campaign_id'] ?? 'unknown',
    'source_campaign_status' => $routingState['source_campaign_status'] ?? 'unbound',
    'source_campaign_reason' => $routingState['source_campaign_reason'] ?? 'no_routing_state',
    // Bound state: the oid the inbound link claimed when it is not the click
    // offer. No state: what the URL alone would resolve to (never reported as
    // the source).
    'source_campaign_claimed' => $routingState !== null
        ? (string) ($routingState['source_campaign_claimed'] ?? '')
        : routing_source_campaign($_GET, $cfg['everflow'])['id'],
    'placement_group' => $owPageGroup['group'],
    'placement_reason' => $owPageGroup['reason'],
    'link_diag' => $linkDiag,
    'impression_rule' => ['min_ratio' => 0.5, 'min_ms' => 1000],
];
$cardData = static function (array $campaign, string $placement) use ($e, $routingState, $routingResolved): string {
    $group = offer_placement_group($placement, $routingState, $routingResolved['status']);
    $usable = trim((string) ($campaign['cta_link'] ?? '')) !== '';
    return ' data-placement="' . $e($placement) . '"'
        . ' data-placement-group="' . $e($group['group']) . '"'
        . ' data-destination-offer-id="' . $e($campaign['destination_offer_id'] ?? '') . '"'
        . ' data-link-source="' . $e($campaign['link_source'] ?? '') . '"'
        . ' data-offer-usable="' . ($usable ? 'true' : 'false') . '"';
};
header('Content-Type: text/html; charset=UTF-8');
?>
<!DOCTYPE html>
<html lang="en-US">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>More Financial Options | <?= $e($cfg['brand']['name']) ?></title>
    <meta name="description" content="Explore additional financial options that may fit your needs.">
    <link rel="icon" type="image/png" href="assets/img/jg-icon.png?v=<?= $e($cfg['asset_version']) ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= $e(asset_min('assets/css/style.css')) ?>?v=<?= $e($cfg['asset_version']) ?>">
    <link rel="stylesheet" href="assets/css/offerwall.css?v=9">
    <?php include __DIR__ . '/includes/analytics.php'; ?>
    <?php include __DIR__ . '/includes/tiktok.php'; ?>
    <?php include __DIR__ . '/includes/track.php'; ?>
</head>
<body class="offerwall-page">
    <?php include __DIR__ . '/includes/header.php'; ?>

    <main>
        <section class="offerwall-hero" aria-labelledby="offerwall-title">
            <div class="offerwall-shell">
                <div class="offerwall-kicker">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>
                    Your request has been received
                </div>
                <?php if ($studentCampaigns !== []): ?>
                    <h1 id="offerwall-title">You may have student loan options</h1>
                    <p>Based on your credit file you carry about
                        <strong>$<?= $e(number_format($studentDebt)) ?></strong> in student loans.
                        Federal repayment programs may be able to help.</p>
                <?php else: ?>
                    <h1 id="offerwall-title">Check out other options that may fit your needs</h1>
                    <p>You may still be eligible for alternative financial products below.</p>
                <?php endif; ?>
                <div class="offerwall-note">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20Z"/><path d="M12 16v-4M12 8h.01"/></svg>
                    <span>No impact to your credit score. Checking options is free and does not obligate you to enroll.</span>
                </div>
            </div>
        </section>

        <section class="offerwall-options" aria-label="Alternative financial offers">
            <div class="offerwall-shell">
                <div class="offer-list">
                    <?php $sponsoredStarted = false; ?>
                    <?php foreach ($campaigns as $position => $campaign): ?>
                        <?php if ($inSponsoredSection($campaign) && !$sponsoredStarted): $sponsoredStarted = true; ?>
                            <p class="sponsored-label">Sponsored alternatives</p>
                        <?php endif; ?>
                        <article class="offer-card"
                                 data-offer-id="<?= $e($campaign['id']) ?>"
                                 data-offer-name="<?= $e($campaign['name']) ?>"
                                 data-offer-position="<?= $position + 1 + ($position > 0 ? count($studentCampaigns) : 0) ?>"
                                 data-offer-sponsored="<?= !empty($campaign['sponsored']) ? 'true' : 'false' ?>"
                                 <?= $cardData($campaign, $inSponsoredSection($campaign) ? 'offerwall_sponsored' : 'offerwall_main') ?>>
                            <div class="offer-logo">
                                <img src="<?= $e($campaign['logo']) ?>"
                                     alt="<?= $e($campaign['name']) ?> logo"
                                     width="160" height="90" loading="lazy">
                            </div>
                            <div class="offer-card__body">
                                <h2><?= $e($campaign['name']) ?></h2>
                                <p><?= $e($campaign['description']) ?></p>
                                <ul>
                                    <?php foreach ($campaign['benefits'] as $benefit): ?>
                                        <li><?= $e($benefit) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                                <?php if (!empty($campaign['sponsored']) && !$inSponsoredSection($campaign)): ?>
                                    <small class="offer-card__sponsorship">Sponsored</small>
                                <?php endif; ?>
                            </div>
                            <div class="offer-card__action">
                                <?php if (trim((string) ($campaign['cta_link'] ?? '')) !== ''): ?>
                                <a class="offer-button"
                                   href="<?= $e($fillCta((string) ($campaign['cta_link'] ?? ''))) ?>"
                                   data-offer-cta
                                   data-cta-text="<?= $e($campaign['cta_text']) ?>"
                                   rel="nofollow sponsored">
                                    <span><?= $e($campaign['cta_text']) ?></span>
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                                </a>
                                <?php else: ?>
                                <span class="offer-card__unavailable">Temporarily unavailable</span>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php if ($position === 0): ?>
                    <?php foreach ($studentCampaigns as $studentPosition => $campaign): ?>
                        <article class="offer-card offer-card--student"
                                 data-offer-id="<?= $e($campaign['id']) ?>"
                                 data-offer-name="<?= $e($campaign['name']) ?>"
                                 data-offer-position="<?= $studentPosition + 2 ?>"
                                 data-offer-sponsored="false"
                                 <?= $cardData($campaign, 'offerwall_student') ?>>
                            <div class="offer-logo">
                                <img src="<?= $e($campaign['logo']) ?>"
                                     alt="<?= $e($campaign['name']) ?> logo"
                                     width="160" height="90" loading="lazy">
                            </div>
                            <div class="offer-card__body">
                                <h2><?= $e($campaign['name']) ?></h2>
                                <p><?= $e($campaign['description']) ?></p>
                                <ul>
                                    <?php foreach (array_slice($campaign['benefits'], 0, 3) as $benefit): ?>
                                        <li><?= $e($benefit) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                            <div class="offer-card__action">
                                <a class="offer-button"
                                   href="<?= $e($fillCta((string) ($campaign['cta_link'] ?? ''))) ?>"
                                   data-offer-cta
                                   data-cta-text="<?= $e($campaign['cta_text']) ?>"
                                   rel="nofollow sponsored">
                                    <span><?= $e($campaign['cta_text']) ?></span>
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 18 6-6-6-6"/></svg>
                                </a>
                            </div>
                        </article>
                    <?php endforeach; ?>
                    <?php endif; ?>
                    <?php endforeach; ?>
                </div>

                <p class="offerwall-disclaimer">JG Wentworth is not the lender or provider of the offers shown above. Selecting an option takes you to a third-party website. Eligibility, rates, terms, and availability are determined by each provider.</p>
            </div>
        </section>
    </main>

    <?php include __DIR__ . '/includes/footer.php'; ?>
    <script type="application/json" id="offerwall-tracking"><?= json_encode($tracking, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?></script>
    <script type="application/json" id="offerwall-analytics"><?= json_encode($owContext, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) ?></script>
    <script src="assets/js/offer-context.js?v=1"></script>
    <script src="assets/js/offerwall.js?v=4"></script>
</body>
</html>
