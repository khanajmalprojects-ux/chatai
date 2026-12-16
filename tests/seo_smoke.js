// Source-level smoke suite for the SEO / crawler bundle (Round 4 growth).
//
// These files are static and hand-maintained, so a source suite fully covers
// them: the sitemap must list every canonical public page (including the newer
// workspace and sandbox pages), robots.txt must keep search crawlers off the
// admin/API/upload surface, and ads.txt must exist with exactly one authorized
// seller line (placeholder until the real publisher id lands).

const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..');
let passes = 0;
let failures = 0;
const check = (label, ok, detail) => {
    if (ok) {
        passes++;
        console.log(`  PASS  ${label}`);
    } else {
        failures++;
        console.log(`  FAIL  ${label}${detail !== undefined ? `  -> ${detail}` : ''}`);
    }
};
const read = (file) => fs.readFileSync(path.join(ROOT, file), 'utf8');

const sitemap = read('sitemap.xml');
const robots = read('robots.txt');
const ads = read('ads.txt');

console.log('\nseo: sitemap');
check('sitemap is present', fs.existsSync(path.join(ROOT, 'sitemap.xml')));
check('sitemap is well-formed urlset', /<urlset[^>]*>[\s\S]*<\/urlset>/.test(sitemap) && (sitemap.match(/<url>/g) || []).length >= 15);
for (const page of ['index.php', 'workspace.php', 'sandbox.php', 'leaderboard.php', 'blog.php', 'faq.php', 'support.php']) {
    check(`sitemap lists ${page}`, sitemap.includes(`/${page}</loc>`));
}
check('sitemap excludes admin', !sitemap.includes('/admin.php</loc>'));
check('sitemap uses the canonical domain', sitemap.includes('https://chataiopensource.com/index.php'));

console.log('\nseo: robots.txt');
check('robots is present', fs.existsSync(path.join(ROOT, 'robots.txt')));
check('robots allows crawling', /^User-agent: \*\s*Allow: \/$/m.test(robots));
check('robots blocks /api/', /Disallow: \/api\//m.test(robots));
check('robots blocks admin', /Disallow: \/admin\.php/m.test(robots));
check('robots blocks uploads', /Disallow: \/uploads\//m.test(robots));
check('robots points at the sitemap', /Sitemap: https:\/\/chataiopensource\.com\/sitemap\.xml/m.test(robots));

console.log('\nseo: ads.txt');
check('ads.txt is present', fs.existsSync(path.join(ROOT, 'ads.txt')));
const sellerLines = ads.split('\n').map((l) => l.trim()).filter((l) => l && !l.startsWith('#'));
check('ads.txt declares the loaded network', /monetag\.com/.test(ads));
check('ads.txt declares no removed network', !/nap5k\.com/.test(ads));
check('ads.txt has one seller line per network', sellerLines.length === 1);
check('seller lines use DIRECT relationships', sellerLines.every((l) => /\bDIRECT\b/.test(l)));
check('publisher ids are flagged for replacement', /<[^>]*PUBLISHER_ID[^>]*>/.test(ads));

console.log(`\nseo: ${passes} passed, ${failures} failed\n`);
process.exit(failures ? 1 : 0);
