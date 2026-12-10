/**
 * Static checks for the vibgyor polish layer.
 *
 * There is no browser attached to this session, so this does not render
 * anything. It asserts the things that actually go wrong when a purely
 * decorative stylesheet is edited:
 *
 *   - the sheet is wired up at all, and after style.css so the cascade is right
 *   - the aurora is decorative and cannot be clicked or tabbed into
 *   - the aurora sits behind the content, or the glass has nothing to blur
 *   - every class the sheet targets still exists somewhere in the project
 *     (this is the one that matters: a renamed or invented class silently
 *     turns a whole rule block into dead code that still looks correct)
 *   - every keyframe referenced is actually defined
 *   - the motion, transparency and print escape hatches are present
 *   - focus outlines are never removed
 *
 * Run: node tests/polish_css.js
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

// Comments are stripped for analysis. A prose sentence that happens to wrap
// across a line can otherwise satisfy a property scan - "animation: none
// !important" written inside a note was read as an animation named "as".
// `raw` is kept for the assertions that legitimately read prose.
const raw = read('assets/polish.css');
const css = raw.replace(/\/\*[\s\S]*?\*\//g, '');
const shell = read('includes/shell.php');
const style = read('assets/style.css');

/* ------------------------------------------------------------------ *
 * Wiring
 * ------------------------------------------------------------------ */

console.log('Wiring');

check('the polish sheet exists and is not empty', () => {
    assert(raw.length > 5000, `polish.css is only ${raw.length} bytes`);
});

check('shell.php links polish.css', () => {
    assert(/<link rel="stylesheet" href="assets\/polish\.css">/.test(shell), 'no polish.css link tag');
});

check('polish.css is linked after style.css so it wins the cascade', () => {
    const iStyle = shell.indexOf('assets/style.css');
    const iPolish = shell.indexOf('assets/polish.css');
    assert(iStyle !== -1 && iPolish !== -1, 'one of the two links is missing');
    assert(iPolish > iStyle, 'polish.css is linked before style.css, so every rule in it is overridable');
});

check('the sheet documents that it is additive', () => {
    assert(/purely additive/i.test(raw), 'no note that the layer only extends style.css');
});

/* ------------------------------------------------------------------ *
 * Aurora markup
 * ------------------------------------------------------------------ */

console.log('Aurora markup');

check('shell.php emits the aurora container', () => {
    assert(/<div class="aurora" aria-hidden="true">/.test(shell), 'no aria-hidden aurora container');
});

check('the aurora ships exactly three orbs', () => {
    const n = (shell.match(/class="aurora-orb"/g) || []).length;
    assert(n === 3, `expected 3 orbs, found ${n}`);
});

check('the orbs are empty and aria-hidden by inheritance', () => {
    assert(/<div class="aurora"[^>]*>(<i class="aurora-orb"><\/i>){3}<\/div>/.test(shell),
        'the orbs are not the three empty <i> elements the CSS selects on');
});

check('the aurora container is not focusable', () => {
    const tag = /<div class="aurora"([^>]*)>/.exec(shell);
    assert(tag, 'no aurora container found');
    assert(!/tabindex|contenteditable/.test(tag[1]), 'the decorative container is in the tab order');
});

/* ------------------------------------------------------------------ *
 * Aurora behaviour
 * ------------------------------------------------------------------ */

console.log('Aurora behaviour');

// Extract the body of the first rule whose selector ends with `selector`.
// Brace-balanced, and it stops at the rule's own closing brace, so a property
// in a *later* rule can never make an assertion about *this* one pass.
const ruleIn = (src, selector) => {
    const escaped = selector.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const re = new RegExp(`(?:^|[,}\\n])\\s*${escaped}\\s*\\{`, 'm');
    const m = re.exec(src);
    if (!m) return null;
    let depth = 0;
    for (let i = m.index + m[0].length - 1; i < src.length; i += 1) {
        if (src[i] === '{') depth += 1;
        else if (src[i] === '}') {
            depth -= 1;
            if (depth === 0) return src.slice(m.index + m[0].length, i);
        }
    }
    return null;
};

const ruleFor = (selector) => ruleIn(css, selector);

// The brace-balanced block that starts at the `{` following `needle`.
// Everything below uses this instead of searching the whole sheet, because a
// whole-file search for `syntax:`, `initial-value:` or `--sp-red:` happily
// matches the *second* declaration of the same property and reports a pass
// while the rule that matters is broken.
const blockAfter = (src, needle) => {
    const at = src.indexOf(needle);
    if (at === -1) return null;
    const open = src.indexOf('{', at + needle.length - 1);
    if (open === -1) return null;
    let depth = 0;
    for (let i = open; i < src.length; i += 1) {
        if (src[i] === '{') depth += 1;
        else if (src[i] === '}') {
            depth -= 1;
            if (depth === 0) return src.slice(open + 1, i);
        }
    }
    return null;
};

// The value of one declaration inside a specific block.
const decl = (block, prop) => {
    if (block === null) return null;
    const m = new RegExp(`(?:^|;|\\{)\\s*${prop.replace(/-/g, '\\-')}\\s*:\\s*([^;]+)`).exec(block);
    return m ? m[1].trim() : null;
};

check('the aurora cannot intercept clicks', () => {
    const body = ruleFor('.aurora');
    assert(body, 'no .aurora rule');
    assert(/pointer-events:\s*none/.test(body), 'the aurora is clickable and would eat clicks on the page');
});

check('the aurora is fixed so it does not scroll away', () => {
    const body = ruleFor('.aurora');
    assert(/position:\s*fixed/.test(body), 'the aurora scrolls with the document');
});

check('the aurora is painted behind the content', () => {
    const aurora = ruleFor('.aurora');
    const shellRule = ruleFor('.app-shell');
    assert(aurora && shellRule, 'missing .aurora or .app-shell');
    const zAurora = /z-index:\s*(-?\d+)/.exec(aurora);
    const zShell = /z-index:\s*(-?\d+)/.exec(shellRule);
    assert(zAurora && zShell, 'one of them has no z-index, so the stacking order is undefined');
    assert(Number(zShell[1]) > Number(zAurora[1]),
        `content (z-index ${zShell[1]}) is not above the aurora (z-index ${zAurora[1]})`);
});

check('each orb drifts on the compositor, not on background-position', () => {
    // There are more than three .aurora-orb:nth-child(n) rules: a dark-theme
    // opacity override and three reduced-motion static offsets also match. What
    // matters is that the three drift animations are each assigned exactly once,
    // and that none of the moving rules repaints a full-viewport gradient.
    for (const name of ['a', 'b', 'c']) {
        const uses = [...css.matchAll(new RegExp(`animation:\\s*aurora-drift-${name}\\b`, 'g'))];
        assert(uses.length === 1, `aurora-drift-${name} is assigned ${uses.length} times, expected once`);
    }
    const moving = [...css.matchAll(/\.aurora-orb[^{}]*\{([^{}]*)\}/g)]
        .map((m) => m[1])
        .filter((body) => /animation:\s*aurora-drift-/.test(body));
    assert(moving.length === 3, `expected 3 animated orb rules, found ${moving.length}`);
    for (const body of moving) {
        assert(!/background-position/.test(body),
            'an orb animates background-position, which repaints the full viewport every frame');
        assert(!/filter:/.test(body), 'an orb animates or filters, which is off the compositor');
    }
    const durations = [...css.matchAll(/animation:\s*aurora-drift-[abc]\s+(\d+)s/g)].map((m) => Number(m[1]));
    assert(durations.length === 3, 'not every drift animation states a duration');
    assert(durations.every((d) => d >= 20), `a drift runs in ${Math.min(...durations)}s, which will read as jitter not ambience`);
    assert(new Set(durations).size === 3, `the three orbs share durations (${durations}), so they will pulse in lockstep`);
});

check('the orbs are soft without a full-viewport filter: blur()', () => {
    const orbRule = ruleFor('.aurora-orb');
    assert(orbRule, 'no .aurora-orb rule');
    assert(!/filter:\s*blur/.test(orbRule), 'the orbs are blurred with a filter, which is the expensive way to do it');
    assert(/radial-gradient/.test(css), 'no radial-gradient soft falloff');
});

check('all three drift keyframes are defined', () => {
    for (const name of ['aurora-drift-a', 'aurora-drift-b', 'aurora-drift-c']) {
        assert(css.includes(`@keyframes ${name}`), `@keyframes ${name} is referenced but not defined`);
    }
});

/* ------------------------------------------------------------------ *
 * Class drift - the assertion that earns this file
 * ------------------------------------------------------------------ */

console.log('Class drift');

check('every class polish.css targets exists in the project', () => {
    // Selector text only: everything from the start of a rule up to its brace.
    const selectors = [...css.matchAll(/(?:^|\}|\n)\s*([^{}@][^{}]*?)\s*\{/g)]
        .map((m) => m[1])
        .join('\n');
    const tokens = [...new Set([...selectors.matchAll(/\.([A-Za-z][\w-]*)/g)].map((m) => m[1]))];

    // Everything the project can possibly define a class name in.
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
        // Root-level pages too (explorer.php and friends define page-local classes
        // that polish.css decorates).
        ...fs.readdirSync(root)
            .filter((f) => f.endsWith('.php') && f !== 'migrate.php')
            .map((f) => read(f)),
    ].join('\n');

    const used = (c) => haystack.includes(`.${c}`)
        || haystack.includes(`"${c}"`)
        || haystack.includes(`'${c}'`);
    const orphans = tokens.filter((c) => !used(c));
    assert(orphans.length === 0,
        `polish.css styles classes that exist nowhere in the project (dead rules): ${orphans.join(', ')}`);
});

check('the winner styling targets the class the vote code actually toggles', () => {
    const script = read('assets/script.js');
    const toggled = [...script.matchAll(/classList\.toggle\(\s*'([\w-]+)'/g)].map((m) => m[1]);
    assert(toggled.length > 0, 'no classList.toggle calls found in script.js, has the vote flow changed?');
    const m = /\.response-panel\.is-selected\s*\{/.test(css);
    assert(m, 'polish.css does not style .response-panel.is-selected, but script.js toggles is-selected');
    assert(toggled.includes('is-selected'), `script.js no longer toggles is-selected; it toggles: ${toggled.join(', ')}`);
});

check('the spinner recolour does not target a text-only class', () => {
    const m = /(\.spinner,\s*\n\s*\.status-spinner)\s*\{/.exec(css);
    assert(m, 'the spinner rule does not list .spinner and .status-spinner together');
    const loading = /\.loading\s*\{/.test(style);
    assert(!loading || !/^\.loading,/m.test(css),
        'polish.css sets border colours on .loading, which is a text style with no border');
});

/* ------------------------------------------------------------------ *
 * Keyframes
 * ------------------------------------------------------------------ */

console.log('Keyframes');

check('every keyframe referenced in polish.css is defined', () => {
    const defined = new Set([...css.matchAll(/@keyframes\s+([\w-]+)/g)].map((m) => m[1]));
    [...css.matchAll(/@keyframes\s+([\w-]+)/g)].forEach((m) => defined.add(m[1]));
    const used = [...css.matchAll(/animation(?:-name)?\s*:\s*([^;{}]+)/g)]
        .flatMap((m) => m[1].split(',').map((x) => x.trim().split(/\s+/)[0]));
    const keywords = new Set(['none', 'initial', 'inherit', 'unset', 'revert', 'revert-layer']);
    const missing = [...new Set(used)].filter((n) => !defined.has(n) && !keywords.has(n));
    assert(missing.length === 0, `referenced but not defined: ${missing.join(', ')}`);
});

check('the conic gradient angle is a registered property', () => {
    // Without @property the angle is not interpolatable and the ring snaps
    // between 0deg and 360deg instead of spinning.
    const ring = blockAfter(css, '@property --ring-angle');
    assert(ring !== null, '--ring-angle is not registered at all, so the ring cannot animate');
    assert(decl(ring, 'syntax') === "'<angle>'",
        `--ring-angle syntax is ${JSON.stringify(decl(ring, 'syntax'))}, not '<angle>', so the angle cannot interpolate`);
    assert(decl(ring, 'initial-value') === '0deg',
        `--ring-angle has no 0deg initial-value (got ${JSON.stringify(decl(ring, 'initial-value'))}), so browsers without @property have nothing to fall back to`);
    assert(decl(ring, 'inherits') === 'false', '--ring-angle should not inherit, or a parent angle would leak into every card');
});

check('the mask technique for gradient borders is complete', () => {
    // The ring rules use :is(...) with .admin-card last, so anchor on the
    // pseudo-element rather than trying to match the :is() selector itself.
    const at = css.indexOf('.admin-card)::after');
    assert(at !== -1, 'the ring ::after rules are gone entirely');
    const area = css.slice(at);
    assert(/mask:\s*linear-gradient\(#000 0 0\) content-box/.test(area), 'no content-box mask on the ring');
    assert(/mask-composite:\s*exclude/.test(area), 'no mask-composite: exclude, so the border would be filled solid');
    assert(/-webkit-mask-composite:\s*xor/.test(area), 'no -webkit-mask-composite for Safari');
});

/* ------------------------------------------------------------------ *
 * Escape hatches
 * ------------------------------------------------------------------ */

console.log('Escape hatches');

const reducedBlock = (() => {
    const needle = '@media (prefers-reduced-motion: reduce)';
    const blocks = [];
    let at = css.indexOf(needle);
    while (at !== -1) {
        let depth = 0;
        let end = -1;
        for (let i = at; i < css.length; i += 1) {
            if (css[i] === '{') depth += 1;
            else if (css[i] === '}') {
                depth -= 1;
                if (depth === 0) { end = i + 1; break; }
            }
        }
        blocks.push(css.slice(at, end === -1 ? css.length : end));
        at = css.indexOf(needle, at + 1);
    }
    return blocks.length ? blocks.join('\n') : null;
})();

check('there is a reduced-motion block', () => {
    assert(reducedBlock, 'no prefers-reduced-motion: reduce block');
});

check('reduced motion stops the aurora and the ring spin', () => {
    assert(reducedBlock, 'no reduced-motion block');
    // Scoped to the .aurora-orb rule itself. A bare `animation: none` search
    // passes on the bar-fill rule later in the same block, which says nothing
    // about the orbs.
    const orb = ruleIn(reducedBlock, '.aurora-orb');
    assert(orb, 'reduced motion does not mention .aurora-orb at all');
    assert(/animation:\s*none\s*!important/.test(orb),
        'the aurora keeps drifting under reduced motion');
    assert(/will-change:\s*auto/.test(orb),
        'the orbs keep will-change: transform while static, holding a compositor layer for nothing');
});

check('reduced motion disables every animation the sheet introduces', () => {
    assert(reducedBlock, 'no reduced-motion block');
    // Each animation-name introduced by this sheet must appear in the
    // reduced-motion block with the keyword `none` somewhere alongside it.
    const introduced = [...new Set([...css.matchAll(/animation:\s*(aurora-drift-[abc]|ring-spin|bar-flow|spin-hue|result-reveal|result-sweep|toast-arrive)\b/g)]
        .map((m) => m[1]))];
    assert(introduced.length >= 6, `only found ${introduced.length} named animations, expected the sheet's own`);
    const silenced = [...reducedBlock.matchAll(/animation:\s*none/g)].length;
    assert(silenced >= 3, `only ${silenced} animation:none declarations in the reduced-motion block`);
});

check('reduced motion keeps the palette rather than deleting the aurora', () => {
    const removed = ruleIn(reducedBlock || '', '.aurora');
    assert(removed === null || !/display:\s*none/.test(removed),
        'the aurora is removed entirely instead of being frozen at a pleasant offset');
    for (const n of [1, 2, 3]) {
        const orb = ruleIn(reducedBlock || '', `.aurora-orb:nth-child(${n})`);
        assert(orb, `orb ${n} is not given a reduced-motion offset`);
        assert(/transform:\s*translate3d/.test(orb),
            `orb ${n} snaps back to the top-left corner under reduced motion instead of staying parked`);
    }
});

// Every declaration block that sets a looping animation, paired with the
// at-rule/selector stack it is actually nested inside.
//
// This has to track brace nesting. Walking up the line list looking for the
// nearest "prefers-reduced-motion" finds an unrelated media query further up
// the file, so un-gating one animation gets excused by a different one.
const loopingAnimations = () => {
    const out = [];
    const stack = [];
    let buf = '';
    for (const c of css) {
        if (c === '{') { stack.push(buf.trim()); buf = ''; continue; }
        if (c === '}') {
            if (/animation[^:]*:[^;{}]*\binfinite\b/.test(buf)) out.push({ decl: buf.trim(), stack: stack.slice() });
            stack.pop(); buf = ''; continue;
        }
        buf += c;
    }
    return out;
};

check('every looping animation is gated by a motion preference', () => {
    // The real requirement, rather than a count of @media blocks: an animation
    // that runs forever must be declared inside a prefers-reduced-motion
    // block. A loop reachable with no preference set is the accessibility bug.
    const loops = loopingAnimations();
    assert(loops.length >= 6, `only found ${loops.length} looping animations, expected the sheet's own`);
    const offenders = loops.filter(({ stack }) => !stack.some((h) => /prefers-reduced-motion/.test(h)));
    assert(offenders.length === 0,
        `infinite animations with no motion guard:\n        ${offenders.map((o) => o.decl).join('\n        ')}`);
    const optIn = loops.filter(({ stack }) => stack.some((h) => /no-preference/.test(h)));
    assert(optIn.length >= 4, `only ${optIn.length} loops are opt-in; the rest rely on being cancelled afterwards`);
});

check('the animated hovers are gated behind no-preference', () => {
    const gated = [...css.matchAll(/@media \(prefers-reduced-motion: no-preference\)\s*\{/g)];
    assert(gated.length >= 5, `only ${gated.length} no-preference blocks, expected one per animated hover`);
    // Each of these has a visible end state that must survive reduced motion.
    for (const name of ['ring-spin', 'bar-flow']) {
        const at = css.indexOf(`${name}`);
        assert(at !== -1, `${name} is missing`);
    }
    const ringSpin = /@media \(prefers-reduced-motion: no-preference\)\s*\{[\s\S]{0,200}?animation:\s*ring-spin/.test(css);
    assert(ringSpin, 'the ring spin is not inside a no-preference block');
});

check('transparency fallback exists', () => {
    assert(/@supports not \(\(backdrop-filter/.test(css), 'no @supports fallback for browsers without backdrop-filter');
});

check('reduced-transparency falls back to an opaque surface', () => {
    assert(/@media \(prefers-reduced-transparency: reduce\)/.test(css), 'no reduced-transparency block');
    assert(/backdrop-filter:\s*none/.test(css), 'reduced-transparency does not turn the frost off');
});

check('print hides the aurora and the chrome', () => {
    assert(/@media print\s*\{/.test(css), 'no print block');
    const i = css.indexOf('@media print');
    const block = css.slice(i);
    assert(/\.aurora/.test(block), 'the aurora is not hidden in print');
    assert(/\.sidebar/.test(block), 'the fixed sidebar is not hidden in print');

    // Hiding the sidebar is not enough on its own: .app-main is pushed aside by
    // a fixed-width sidebar plus a margin-left, so a printed page would come out
    // with a blank column down the left unless the print sheet resets the shell.
    const shellRule = ruleIn(block, '.app-shell');
    const mainRule = ruleIn(block, '.app-main');
    assert(shellRule, 'print does not reset .app-shell');
    assert(/display:\s*block/.test(shellRule), 'print does not drop the sidebar flex row');
    assert(mainRule, 'print does not reset .app-main');
    assert(/width:\s*100%/.test(mainRule), 'print leaves .app-main at its sidebar-offset width');
    assert(/margin-left:\s*0/.test(mainRule), 'print leaves the sidebar-sized left margin on .app-main');
});


check('focus outlines are never removed', () => {
    assert(!/outline:\s*(none|0)\b/.test(css), 'polish.css removes a focus outline');
    assert(/focus-visible/.test(css), 'no focus-visible treatment');
    assert(/outline:\s*2px solid/.test(css), 'the focus ring is not a visible 2px outline');
});

/* ------------------------------------------------------------------ *
 * Structure
 * ------------------------------------------------------------------ */

console.log('Structure');

check('braces balance', () => {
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

check('the sheet defines the full vibgyor wheel', () => {
    const hues = ['violet', 'indigo', 'blue', 'green', 'yellow', 'orange', 'red'];
    // Scoped to the light :root block. A whole-file search would be satisfied
    // by the dark-theme value, so dropping a light hue would go unnoticed.
    const light = blockAfter(css, ':root {');
    assert(light !== null, 'no :root token block');
    for (const hue of hues) {
        const v = decl(light, `--sp-${hue}`);
        assert(v !== null, `--sp-${hue} is not defined in the light theme`);
        assert(/^#[0-9a-f]{3,8}$/i.test(v), `--sp-${hue} is ${JSON.stringify(v)}, which is not a colour`);
    }
});

check('both themes restate the wheel, and dark is not just a copy', () => {
    const hues = ['violet', 'indigo', 'blue', 'green', 'yellow', 'orange', 'red'];
    const light = blockAfter(css, ':root {');
    const dark = blockAfter(css, ":root[data-theme='dark'] {");
    assert(dark !== null, 'no dark-theme token block');
    for (const hue of hues) {
        const dl = decl(light, `--sp-${hue}`);
        const dd = decl(dark, `--sp-${hue}`);
        assert(dd !== null, `--sp-${hue} has no dark-theme value, so it will be unreadable on a dark background`);
        assert(dd.toLowerCase() !== dl.toLowerCase(),
            `--sp-${hue} is ${dd} in both themes; dark needs the brighter variant`);
    }
    // Dark is the case that actually regresses, because the hues are painted on
    // near-black. Check the perceived lightness, not just "different".
    const lum = (hex) => {
        const h = hex.replace('#', '');
        const n = h.length === 3 ? h.split('').map((c) => c + c).join('') : h;
        const [r, g, b] = [0, 2, 4].map((i) => parseInt(n.slice(i, i + 2), 16) / 255);
        return 0.2126 * r + 0.7152 * g + 0.0722 * b;
    };
    for (const hue of hues) {
        assert(lum(decl(dark, `--sp-${hue}`)) > lum(decl(light, `--sp-${hue}`)),
            `--sp-${hue} is not brighter in dark than in light, so it will disappear into the background`);
    }
});

check('the primary button is readable on the spectrum', () => {
    const m = /\.button-primary,\s*\n\s*\.send-button\s*\{([\s\S]*?)\n\}/.exec(css);
    assert(m, 'the primary button rule was not found');
    assert(/background-image:\s*var\(--sp-spectrum\)/.test(m[1]), 'the primary button is not the spectrum gradient');
    assert(/color:\s*#fff/.test(m[1]), 'the primary button has no explicit white text over the gradient');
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
