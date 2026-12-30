import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

/* includes/analytics.php's Umami beforeSend hook keeps an allowlist of URL
   params. Runs the real inline script; nothing is sent anywhere.

   node tools/test-umami-scrub.mjs */

const php = readFileSync('includes/analytics.php', 'utf8');
const script = /<script>([\s\S]*?)<\/script>/.exec(php)[1];
const window = {};
vm.runInNewContext(script, { window, location: { origin: 'https://jgdebtrelief.com' }, URL });
const send = (url, referrer = '') => window.jgUmamiBeforeSend('event', { url, referrer });

// The thank-you redirect as submit.php builds it (config ['redirect']['params']).
const ty = '/thank-you.php?debt_amount=10000&first_name=Jane&last_name=Doe&street=1+Main+St&city=Austin&state=TX'
    + '&zip=78701&date_of_birth=1980-01-01&email=jane%40example.com&phone=%2B15555550100&lead_id=501&total_debt=4200'
    + '&buyer=United&route=decline&decline=1&affid=777&oid=915&source_id=s1&ef_transaction_id=tid&sub1=ad1&sub7=pl'
    + '&lp_subid2=x&utm_source=facebook&utm_campaign=c1&gclid=g&fbclid=f&fbp=fb.1&fbc=fb.1.x'
    + '&client_ip_address=10.0.0.1&client_user_agent=UA&rid=a1b2c3d4e5f60718&rs=payload.sig&test=fmg_true';
const out = send(ty, 'https://jgdebtrelief.com' + ty);
const kept = [...new URL(out.url, 'https://x').searchParams.keys()];
assert.deepEqual(kept, ['route', 'decline', 'affid', 'oid', 'source_id', 'sub1', 'sub7', 'lp_subid2', 'utm_source', 'utm_campaign', 'rid']);
assert.ok(out.url.startsWith('/thank-you.php?'), 'path form kept');
assert.ok(out.referrer.startsWith('https://jgdebtrelief.com/thank-you.php?'), 'absolute form kept');
for (const secret of ['Jane', 'Doe', 'Main', 'example.com', '5555550100', '1980-01-01', '10.0.0.1', 'tid', 'fmg_true', 'payload.sig', 'lead_id', 'gclid', 'fbclid', 'fbp']) {
    assert.ok(!out.url.includes(secret) && !out.referrer.includes(secret), `dropped: ${secret}`);
}
// Prefill params from a referring site.
assert.equal(send('/?r_first_name=Jane&r_phone=5555550100&utm_source=x').url, '/?utm_source=x');
// Offerwall navigation params survive (nonpersonal ids).
assert.equal(send('/offerwall.php?rid=a1b2c3d4e5f60718&nav=0011223344556677&nav_src=auto').url,
    '/offerwall.php?rid=a1b2c3d4e5f60718&nav=0011223344556677&nav_src=auto');
// No query string: untouched.
assert.equal(send('/thank-you.php').url, '/thank-you.php');
console.log('includes/analytics.php: Umami URLs keep only allowlisted, nonpersonal params.');
