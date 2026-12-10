/**
 * Static checks for the responsive layer (assets/responsive.css).
 *
 * There is no browser attached to this session, so nothing here renders. It
 * asserts the properties a viewport stylesheet silently loses:
 *
 *   - the sheet is wired after polish.css, and every rule in it lives inside
 *     a media/feature query (a bare rule would restyle desktop too)
 *   - the viewport floor covers 280px-class foldables, without breaking
 *     sticky headers (overflow-x: clip, never hidden)
 *   - form fields cannot trigger iOS auto-zoom on phones
 *   - coarse pointers get real touch targets
 *   - touch screens do not get stuck hover states
 *   - short landscape screens get their chrome trimmed
 *   - every class the sheet targets still exists somewhere in the project
 *     (a renamed class turns a whole breakpoint into dead code that still
 *     looks correct - the same failure mode tests/polish_css.js guards)
 *
 * Run: node tests/responsive_css.js
 */
const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..');
const read = (p) => fs.readFileSync(path.join(root, p), 'utf8');

let passed = 0;
const failures = [];

const check = (label, fn) => {
    try {
        fn();
        passed += 1;
        console.log(`  PASS  ${label}`);
    } catch (err) {
        failures.push(label);
        console.log(`  FAIL  ${label}`);
        console.log(`        ${err.message.split('\n')[0]}`);
    }
};

const assert = (cond, msg) => {
    if (!cond) throw new Error(msg);
};

const raw = read('assets/responsive.css');
const css = raw.replace(/\/\*[\s\S]*?\*\//g, '');
const shell = read('includes/shell.php');
const style = read('assets/style.css');

// Split the sheet into top-level blocks: [header, body] where header is
// `@media ...` / `@supports ...` or a bare selector list.
const blocks = (() => {
    const out = [];
    let header = '';
    let depth = 0;
    let start = 0;
    for (let i = 0; i < css.length; i += 1) {
        if (css[i] === '{') {
            if (depth === 0) {
                header = css.slice(start, i).trim();
                start = i + 1;
            }
            depth += 1;
        } else if (css[i] === '}') {
            depth -= 1;
            if (depth === 0) {
                out.push({ header, body: css.slice(start, i) });
                start = i + 1;
            }
        }
    }
    return out;
})();

const inQuery = (re) => blocks.filter((b) => re.test(b.header));

/* ------------------------------------------------------------------ *
 * Wiring
 * ------------------------------------------------------------------ */

console.log('Wiring');

check('the responsive sheet exists and is not empty', () => {
    assert(raw.length > 2000, `responsive.css is only ${raw.length} bytes`);
});

check('shell.php links responsive.css after polish.css', () => {
    const iStyle = shell.indexOf('assets/style.css');
    const iPolish = shell.indexOf('assets/polish.css');
    const iResp = shell.indexOf('assets/responsive.css');
    assert(iResp !== -1, 'no responsive.css link tag');
    assert(iStyle !== -1 && iPolish !== -1, 'style.css or polish.css link is missing');
    assert(iResp > iPolish && iPolish > iStyle, 'stylesheet order must be style.css, polish.css, responsive.css');
});

check('the sheet documents that it is additive', () => {
    assert(/purely additive/i.test(raw), 'no note that the layer only extends inside queries');
});

check('every rule lives inside a media or feature query', () => {
    // Two page-level guards are global by design: the viewport floor and the
    // sideways-scroll clip must apply at every width, including desktop.
    // Anything else outside a query restyles desktop too, so the allowlist is
    // exact: html/body, min-width and overflow-x only.
    const bare = blocks.filter((b) => !/^@/.test(b.header));
    for (const b of bare) {
        assert(/^(html,\s*body|body,\s*html)$/.test(b.header),
            `rule outside any query on ${b.header.slice(0, 60)} restyles desktop too`);
        const decls = b.body.split(';').map((d) => d.trim().split(':')[0]).filter(Boolean);
        for (const d of decls) {
            assert(d === 'min-width' || d === 'overflow-x',
                `global ${d} on the page is not one of the two environmental guards`);
        }
    }
    assert(bare.length > 0, 'the viewport floor and scroll guard are gone entirely');
});

check('no !important escape hatches', () => {
    assert(!/!important/.test(css), 'the layer overrides with !important, which the next layer cannot beat');
});

check('the viewport meta is a responsive one', () => {
    assert(/name="viewport"[^>]*width=device-width/.test(shell), 'viewport meta does not set device-width');
    assert(/name="viewport"[^>]*initial-scale=1/.test(shell), 'viewport meta does not set initial-scale=1');
});

/* ------------------------------------------------------------------ *
 * Viewport floor
 * ------------------------------------------------------------------ */

console.log('Viewport floor');

check('the floor covers 280px-class foldables', () => {
    const floors = [...css.matchAll(/(?:html|body)[^{]*\{[^}]*min-width:\s*(\d+)px/g)]
        .map((m) => Number(m[1]));
    assert(floors.length > 0, 'no min-width floor on html/body');
    assert(Math.max(...floors) <= 280, `the widest floor is ${Math.max(...floors)}px, above the 280px foldables`);
});

check('sideways scroll is clipped, not hidden', () => {
    assert(/overflow-x:\s*clip/.test(css), 'no overflow-x: clip guard on the page');
    // overflow-x: hidden on html/body creates a scroll container and breaks
    // position: sticky (the mobile header). clip trims without containing.
    const hiddenOnPage = [...css.matchAll(/(html|body)[^{]*\{[^}]*overflow-x:\s*hidden/g)];
    assert(hiddenOnPage.length === 0, 'overflow-x: hidden on the page would break the sticky mobile header');
});

check('no bare 100vw widths (scrollbar overflow)', () => {
    const bad = [...css.matchAll(/width:\s*100vw\s*;/g)];
    assert(bad.length === 0, 'width: 100vw overflows wherever a scrollbar is present; use 100% or min()/calc()');
});

/* ------------------------------------------------------------------ *
 * Forms on phones
 * ------------------------------------------------------------------ */

console.log('Forms');

check('text fields cannot trigger iOS auto-zoom', () => {
    const small = blocks.filter((b) => /max-width:\s*7\d0px/.test(b.header));
    assert(small.length > 0, 'no phone-width block at all');
    const sets16 = small.some((b) => /(input|select|textarea)[\s\S]{0,400}font-size:\s*16px/.test(b.body));
    assert(sets16, 'no phone block sets form fields to 16px, so iOS Safari zooms on focus and never zooms back');
});

check('the 16px floor does not restyle desktop', () => {
    const sets16Outside = blocks.some((b) => !/max-width/.test(b.header) && /font-size:\s*16px/.test(b.body));
    assert(!sets16Outside, 'a 16px font rule applies outside a small-screen query');
});

check('checkboxes, radios and sliders keep their size', () => {
    const m = /input:not\(\[type='checkbox'\]\)[\s\S]{0,200}?:not\(\[type='range'\]\)/.test(css);
    assert(m, 'the font rule does not exclude checkbox/radio/range inputs');
});

/* ------------------------------------------------------------------ *
 * Touch targets
 * ------------------------------------------------------------------ */

console.log('Touch targets');

check('there is a coarse-pointer block', () => {
    assert(inQuery(/pointer:\s*coarse/).length > 0, 'no (pointer: coarse) block');
});

check('icon buttons reach 40px on touch', () => {
    const coarse = inQuery(/pointer:\s*coarse/).map((b) => b.body).join('\n');
    const icon = /\.icon-button\s*\{[^}]*?(?:width|min-width):\s*(\d+)px/.exec(coarse);
    assert(icon && Number(icon[1]) >= 40, 'icon buttons stay at mouse size on touch');
    const send = /\.send-button\s*\{[^}]*?width:\s*(\d+)px/.exec(coarse);
    assert(send && Number(send[1]) >= 40, 'the send button stays at mouse size on touch');
});

check('navigation and tabs are tappable on touch', () => {
    const coarse = inQuery(/pointer:\s*coarse/).map((b) => b.body).join('\n');
    assert(/\.sidebar-link\s*\{[^}]*min-height:\s*44px/.test(coarse), 'sidebar links are under 44px on touch');
    assert(/\.page-tab\s*\{[^}]*min-height:\s*44px/.test(coarse), 'tabs are under 44px on touch');
});

/* ------------------------------------------------------------------ *
 * Hover on touch
 * ------------------------------------------------------------------ */

console.log('Hover on touch');

check('there is a hover:none block', () => {
    assert(inQuery(/hover:\s*none/).length > 0, 'no (hover: none) block');
});

check('sticky hover lifts are cancelled on touch', () => {
    // Scoped to each selector on purpose: the card group and the vote button
    // each carry their own lift, and an unscoped search for "a :hover rule
    // with transform: none" is satisfied by whichever one was not broken.
    const flat = inQuery(/hover:\s*none/).map((b) => b.body).join('\n');
    assert(/:is\([^)]*\)[^{]*:hover\s*\{[^}]*transform:\s*none/.test(flat), 'card hover lift persists on touch');
    assert(/\.vote-button[^{]*:hover\s*\{[^}]*transform:\s*none/.test(flat), 'vote button lift persists on touch');
});

check('the spectrum ring does not stick on tap', () => {
    // Two sheens, two assertions: the card ring and the vote-button sheen
    // each set opacity: 0, and one must not excuse the other.
    const flat = inQuery(/hover:\s*none/).map((b) => b.body).join('\n');
    assert(/:is\([^)]*\)[^{]*:hover::after\s*\{[^}]*opacity:\s*0/.test(flat), 'the card gradient ring stays lit after a tap');
    assert(/\.vote-button[^{]*:hover::after\s*\{[^}]*opacity:\s*0/.test(flat), 'the vote-button sheen stays lit after a tap');
});

check('no :hover rule escapes the hover:none block', () => {
    const outside = blocks.filter((b) => !/hover:\s*none/.test(b.header) && /:hover/.test(b.body));
    assert(outside.length === 0,
        `:hover outside (hover: none) sticks on touch: ${outside.map((b) => b.header.slice(0, 50)).join(' | ')}`);
});

/* ------------------------------------------------------------------ *
 * Short landscape
 * ------------------------------------------------------------------ */

console.log('Short landscape');

check('short landscape screens get trimmed chrome', () => {
    const land = inQuery(/max-height:[^{]*orientation:\s*landscape/);
    assert(land.length > 0, 'no short-landscape block');
    const body = land.map((b) => b.body).join('\n');
    assert(/\.search-dialog\s*\{[^}]*margin-top:\s*4vh/.test(body), 'the dialog keeps its 12vh offset on a 360px-tall screen');
    assert(/\.page-hero h1\s*\{[^}]*font-size:\s*26px/.test(body), 'hero type is not stepped down in landscape');
});

/* ------------------------------------------------------------------ *
 * Tables and trims
 * ------------------------------------------------------------------ */

console.log('Tables and trims');

check('dense tables swipe less on phones', () => {
    const small = inQuery(/max-width:\s*560px/);
    assert(small.length > 0, 'no 560px block');
    const body = small.map((b) => b.body).join('\n');
    assert(/\.data-table[^{]*\{[^}]*font-size:\s*0\.8125rem/.test(body), 'table type is not stepped down on phones');
    assert(/padding:\s*8px 10px/.test(body), 'table cells keep desktop padding on phones');
});

check('the table wrapper still scrolls in the base sheet', () => {
    // This layer tightens cells; it must never remove the scroll that makes
    // wide tables reachable. Guard the base rule against a bad edit.
    assert(/\.table-wrapper[^{]*\{[^}]*overflow-x:\s*auto/.test(style), '.table-wrapper lost overflow-x: auto in style.css');
});

check('cards give padding back on phones', () => {
    const small = inQuery(/max-width:\s*560px/).map((b) => b.body).join('\n');
    assert(/\.admin-card[^{]*\{[^}]*padding:\s*16px/.test(small), 'cards keep 1.5rem padding on a 320px screen');
});

check('hero type steps down on small screens', () => {
    // The clamp lives in the 560 block and cascades to 360 and below; what
    // the 360 block itself must do is compact spacing, not redeclare type.
    const small = inQuery(/max-width:\s*560px/).map((b) => b.body).join('\n');
    assert(/\.page-hero h1\s*\{[^}]*clamp\(26px/.test(small), 'hero type keeps its 32px floor on small screens');
    assert(/\.battle-landing > h1\s*\{[^}]*clamp\(28px/.test(small), 'landing type keeps its 40px floor on small screens');
    const tiny = inQuery(/max-width:\s*360px/);
    assert(tiny.length > 0, 'no 360px micro-breakpoint');
    const tinyBody = tiny.map((b) => b.body).join('\n');
    assert(/\.battle-workspace[^{]*\{[^}]*padding-(right|left):\s*10px/.test(tinyBody), 'page padding is not tightened under 360px');
    assert(/\.vote-button\s*\{[^}]*min-height:\s*52px/.test(tinyBody), 'vote buttons keep full height under 360px');
});

/* ------------------------------------------------------------------ *
 * Class drift
 * ------------------------------------------------------------------ */

console.log('Class drift');

check('every class responsive.css targets exists in the project', () => {
    const selectors = blocks.map((b) => b.header).join('\n')
        + blocks.map((b) => b.body).join('\n');
    const tokens = [...new Set([...selectors.matchAll(/\.([A-Za-z][\w-]*)/g)].map((m) => m[1]))];
    // The sheet under test is deliberately NOT in the haystack: it trivially
    // contains every class it styles, so including it lets a dead selector
    // excuse itself. Classes the sheet itself introduces (the aurora) are
    // used from markup, so a quoted mention in PHP/JS counts as a use.
    const haystack = [
        style,
        ...fs.readdirSync(path.join(root, 'assets'))
            .filter((f) => f.endsWith('.js'))
            .map((f) => read(`assets/${f}`)),
        ...fs.readdirSync(path.join(root, 'includes'))
            .filter((f) => f.endsWith('.php'))
            .map((f) => read(`includes/${f}`)),
        ...fs.readdirSync(root)
            .filter((f) => f.endsWith('.php'))
            .map((f) => read(f)),
    ].join('\n');
    const used = (c) => haystack.includes(`.${c}`)
        || haystack.includes(`"${c}"`)
        || haystack.includes(`'${c}'`);
    const orphans = tokens.filter((c) => !used(c));
    assert(orphans.length === 0,
        `responsive.css styles classes that exist nowhere in the project (dead breakpoints): ${orphans.join(', ')}`);
});

check('focus outlines are never removed', () => {
    assert(!/outline:\s*(none|0)\b/.test(css), 'responsive.css removes a focus outline');
});

/* ------------------------------------------------------------------ *
 * Structure
 * ------------------------------------------------------------------ */

console.log('Structure');

check('braces balance', () => {
    assert(blocks.length > 0, 'no top-level blocks parsed at all');
    let depth = 0;
    for (const ch of css) {
        if (ch === '{') depth += 1;
        if (ch === '}') depth -= 1;
        assert(depth >= 0, 'a closing brace arrives before its opener');
    }
    assert(depth === 0, `${depth} block(s) left unclosed`);
});

check('parentheses balance', () => {
    let depth = 0;
    for (const ch of css) {
        if (ch === '(') depth += 1;
        if (ch === ')') depth -= 1;
    }
    assert(depth === 0, `${depth} paren(s) left unclosed`);
});

/* ------------------------------------------------------------------ */

console.log();
if (failures.length === 0) {
    console.log(`All ${passed} assertions passed.`);
    process.exit(0);
} else {
    console.log(`${passed} passed, ${failures.length} FAILED:`);
    failures.forEach((f) => console.log(`  - ${f}`));
    process.exit(1);
}
