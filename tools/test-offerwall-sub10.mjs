import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

// assets/js/offerwall.js sets sub10 on click, on Everflow links only. Runs the
// real file against a minimal stubbed DOM.
const source = readFileSync('assets/js/offerwall.js', 'utf8');

function page(trackingJson) {
    const listeners = {};
    const document = {
        getElementById: id => (id === 'offerwall-tracking' && trackingJson !== undefined ? { textContent: trackingJson } : null),
        querySelectorAll: () => [],
        addEventListener(type, fn) { (listeners[type] ||= []).push(fn); },
    };
    vm.runInNewContext(source, { window: {}, document });
    listeners.DOMContentLoaded.forEach(fn => fn());
    return function activate(href, events = ['mousedown', 'click']) {
        const link = { href, closest: sel => (sel === 'a[href]' ? link : null) };
        for (const type of events) (listeners[type] || []).forEach(fn => fn({ target: link }));
        return link.href;
    };
}

const tagged = page(JSON.stringify({ sub10: '705_Green_Bamboo', domain: 'www.f0cg2trk.com' }));
const cases = [
    // Every Everflow link, whatever the offer or oid.
    ['https://www.f0cg2trk.com/2PLFG38/5Q9RM9/', 'https://www.f0cg2trk.com/2PLFG38/5Q9RM9/?sub10=705_Green_Bamboo'],
    ['https://www.f0cg2trk.com/X/Y/?oid=1067&sub9=1067_jg_email', 'https://www.f0cg2trk.com/X/Y/?oid=1067&sub9=1067_jg_email&sub10=705_Green_Bamboo'],
    ['https://WWW.F0CG2TRK.COM/X/', 'https://WWW.F0CG2TRK.COM/X/?sub10=705_Green_Bamboo'],
    ['https://f0cg2trk.com/X/', 'https://f0cg2trk.com/X/?sub10=705_Green_Bamboo'],
    // Stale and duplicate sub10 replaced; other params byte-for-byte; fragment kept.
    ['https://www.f0cg2trk.com/X/Y/?sub7=click%20%2B%2Fid&sub10=stale&sub8=1551&sub10=dup#frag',
     'https://www.f0cg2trk.com/X/Y/?sub7=click%20%2B%2Fid&sub8=1551&sub10=705_Green_Bamboo#frag'],
    ['https://www.f0cg2trk.com/X/?sub%31%30=encoded', 'https://www.f0cg2trk.com/X/?sub10=705_Green_Bamboo'],
    ['https://www.f0cg2trk.com/X/?sub100=keep&xsub10=keep', 'https://www.f0cg2trk.com/X/?sub100=keep&xsub10=keep&sub10=705_Green_Bamboo'],
    // Never on other links.
    ['http://www.f0cg2trk.com/X/', 'http://www.f0cg2trk.com/X/'],
    ['https://example.com/?sub10=keep', 'https://example.com/?sub10=keep'],
    ['https://www.f0cg2trk.com.evil.example/X/', 'https://www.f0cg2trk.com.evil.example/X/'],
    ['https://evil.example/?u=https://www.f0cg2trk.com/X/', 'https://evil.example/?u=https://www.f0cg2trk.com/X/'],
    ['https://www.jgwentworth.com/terms-use', 'https://www.jgwentworth.com/terms-use'],
];
for (const [href, want] of cases) assert.equal(tagged(href), want, href);
// Repeated activation (mousedown + click, or several clicks) never duplicates.
assert.equal(tagged('https://www.f0cg2trk.com/X/', ['mousedown', 'click', 'click']), 'https://www.f0cg2trk.com/X/?sub10=705_Green_Bamboo');
// Keyboard/touch (click only) and middle/right click (mousedown only) both tag.
assert.equal(tagged('https://www.f0cg2trk.com/X/', ['click']), 'https://www.f0cg2trk.com/X/?sub10=705_Green_Bamboo');
assert.equal(tagged('https://www.f0cg2trk.com/X/', ['mousedown']), 'https://www.f0cg2trk.com/X/?sub10=705_Green_Bamboo');

// Affid-only value.
assert.equal(page(JSON.stringify({ sub10: '705', domain: 'www.f0cg2trk.com' }))('https://www.f0cg2trk.com/X/'), 'https://www.f0cg2trk.com/X/?sub10=705');

// No value: stale sub10 removed from Everflow links only.
const untagged = page(JSON.stringify({ sub10: null, domain: 'www.f0cg2trk.com' }));
assert.equal(untagged('https://www.f0cg2trk.com/X/?a=1&sub10=stale#f'), 'https://www.f0cg2trk.com/X/?a=1#f');
assert.equal(untagged('https://www.f0cg2trk.com/X/?sub10=stale'), 'https://www.f0cg2trk.com/X/');
assert.equal(untagged('https://www.f0cg2trk.com/X/'), 'https://www.f0cg2trk.com/X/');
assert.equal(untagged('https://example.com/?sub10=keep'), 'https://example.com/?sub10=keep');

// Missing or broken data block: no errors, nothing changed.
assert.equal(page(undefined)('https://www.f0cg2trk.com/X/?sub10=s'), 'https://www.f0cg2trk.com/X/?sub10=s');
assert.equal(page('{not json')('https://www.f0cg2trk.com/X/?sub10=s'), 'https://www.f0cg2trk.com/X/?sub10=s');

console.log('assets/js/offerwall.js: sub10 on Everflow links only, stale values replaced or removed.');
