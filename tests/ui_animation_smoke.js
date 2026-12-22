// Source-level smoke suite for UI animations.
//
// Pins the wiring that would break silently: missing keyframes, missing
// classes, missing JS hooks, missing reduced-motion media query, and CSS
// size drift beyond the 2 KB budget.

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

const lumenCss = read('assets/lumen-apply.css');
const appJs = read('assets/app.js');

console.log('\nui-animation: CSS keyframes');
for (const keyframe of [
    'battle-fade-in',
    'battle-slide-in',
    'ripple',
    'theme-morph',
    'toast-in',
    'toast-out',
]) {
    check(`lumen-apply.css defines @keyframes ${keyframe}`, new RegExp(`@keyframes\\s+${keyframe}\\s*\\{`).test(lumenCss));
}

console.log('\nui-animation: CSS classes');
for (const cls of [
    'battle-card-enter',
    'battle-card-enter-active',
    'ripple-active',
    'theme-morph',
    'toast',
    'toast.dismiss',
]) {
    check(`lumen-apply.css defines .${cls}`, new RegExp(`\\.${cls.replace('.', '\\.')}\\s*\\{`).test(lumenCss));
}

console.log('\nui-animation: reduced-motion media query');
check('lumen-apply.css has prefers-reduced-motion media query', /prefers-reduced-motion:\s*reduce/.test(lumenCss));
check('lumen-apply.css disables animations under reduced motion', /animation-duration:\s*0s/.test(lumenCss));
check('lumen-apply.css disables transitions under reduced motion', /transition-duration:\s*0s/.test(lumenCss));

console.log('\nui-animation: JS hooks');
check('app.js adds reduced-motion class to <html>', /reduced-motion/.test(appJs));
check('app.js adds battle-card-enter class', /battle-card-enter/.test(appJs));
check('app.js adds theme-morph class', /theme-morph/.test(appJs));

console.log('\nui-animation: CSS size budget');
const lumenCssBytes = Buffer.byteLength(lumenCss, 'utf8');
console.log(`  lumen-apply.css size: ${lumenCssBytes} bytes`);
// Check diff size by comparing to git HEAD
const { execSync } = require('child_process');
try {
    const diffOutput = execSync('git diff HEAD -- assets/lumen-apply.css', { cwd: ROOT, encoding: 'utf8' });
    const addedLines = diffOutput.split('\n').filter(l => l.startsWith('+') && !l.startsWith('+++')).length;
    const removedLines = diffOutput.split('\n').filter(l => l.startsWith('-') && !l.startsWith('---')).length;
    const diffBytes = Buffer.byteLength(diffOutput, 'utf8');
    console.log(`  git diff size: ${diffBytes} bytes (${addedLines} added, ${removedLines} removed)`);
    check('lumen-apply.css diff under 2 KB budget', diffBytes <= 2048, `${diffBytes} bytes`);
} catch (_) {
    // Fallback: check total size if git not available
    check('lumen-apply.css under 2 KB budget (fallback)', lumenCssBytes <= 2048, `${lumenCssBytes} bytes`);
}

console.log(`\nui-animation: ${passes} passed, ${failures} failed`);
process.exit(failures ? 1 : 0);
