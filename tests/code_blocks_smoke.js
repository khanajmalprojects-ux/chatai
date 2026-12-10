// Source-level smoke suite for the upgraded code blocks (nice code cards).
//
// Renderer changes live in assets/response.js (renderCodeBlock); the look lives
// in assets/polish.css. Static checks cover: language extraction, the header /
// copy button structure, and that every new class is real (quoted in the JS,
// so the polish_css dead-selector guard stays satisfied).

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

const r = read('assets/response.js');
const css = read('assets/polish.css');

console.log('\ncode blocks: renderer');
check('renderCodeBlock is defined', /const renderCodeBlock\s*=\s*\(/.test(r));
check('language is extracted from the fence', /langMatch/.test(r) && /renderCodeBlock\(root, code, lang\)/.test(r));
check('the code card wrapper is built', /className = 'code-block'/.test(r));
check('the header carries the language label', /className = 'code-lang'/.test(r));
check('the header carries a copy button', /className = 'code-copy'/.test(r));
check('copy writes the raw code', /clipboard\.writeText\(codeText\)/.test(r));
check('copy confirms with a label swap', /'Copied'/.test(r));

console.log('\ncode blocks: style');
check('polish.css styles the card', /\.code-block\s*\{/.test(css));
check('polish.css styles the header', /\.code-block-header\s*\{/.test(css));
check('polish.css styles the language label', /\.code-lang\s*\{/.test(css));
check('polish.css styles the copy button', /\.code-copy\s*\{/.test(css));
check('the block scrolls horizontally', /\.code-block pre\s*\{[\s\S]*?overflow-x:\s*auto/.test(css));
check('code uses a monospace stack', /ui-monospace, SFMono-Regular/.test(css));

console.log(`\ncode blocks: ${passes} passed, ${failures} failed\n`);
process.exit(failures ? 1 : 0);
