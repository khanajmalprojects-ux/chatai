// Source-level smoke suite for the persistent-chat Workspace.
//
// Threads span five files (migration, include, API, page, JS). PHP logic is
// exercised in tests/run.php; this suite pins the wiring that would break
// silently: a missing helper, a page that forgets its script, an endpoint that
// never declares its response helpers before a json_response() exit, etc.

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

const threadsInclude = read('includes/threads.php');
const api = read('api/threads.php');
const page = read('workspace.php');
const js = read('assets/workspace.js');
const shell = read('includes/shell.php');

console.log('\nthreads: module + migration');
for (const fn of [
    'threads_create', 'threads_list', 'threads_get', 'threads_messages',
    'threads_append', 'threads_set_title', 'threads_delete'
]) {
    check(`includes/threads.php defines ${fn}()`, new RegExp(`function ${fn}\\s*\\(`).test(threadsInclude));
}
const migration = read('migrations/20261211_threads.sql');
check('migration exists', fs.existsSync(path.join(ROOT, 'migrations', '20261211_threads.sql')));
check('schema.sql mirrors threads tables', /CREATE TABLE IF NOT EXISTS thread_messages/.test(read('schema.sql')));
check('append caps content via clean_text', /clean_text\(\$content, 60000\)/.test(threadsInclude));
check('delete cascades via FK', /ON DELETE CASCADE/.test(migration));

console.log('\nthreads: API');
check('API requires the threads module', /require_once __DIR__ \. '\/\.\.\/includes\/threads\.php'/.test(api));
check('API has a list path', /list/.test(api));
check('API has a single-thread path', /\?id/.test(api));
for (const action of ['create', 'log', 'title', 'delete']) {
    check(`API handles action "${action}"`, new RegExp(`case '${action}'`).test(api));
}
check('API validates thread existence before logging', /threads_get\(\$threadId\) === null/.test(api));

console.log('\nthreads: page + shell');
check('workspace.php loads its script', /assets\/workspace\.js/.test(page));
check('workspace.php has model selects', /ws-model-a/.test(page) && /ws-model-b/.test(page));
check('workspace.php has a composer', /ws-form/.test(page));
check('workspace.php has a threads rail', /thread-list/.test(page));
check('shell sidebar lists the workspace', /'workspace' => \['href' => 'workspace\.php'/.test(shell));

console.log('\nthreads: client wiring');
check('workspace.js calls the threads API', /api\/threads\.php/.test(js));
check('workspace.js streams via apiFetchStream', /apiFetchStream/.test(js));
check('workspace.js renders markdown via fillResponsePanel', /fillResponsePanel/.test(js));
check('workspace.js logs assistant messages with model labels', /logMessage\('assistant'/.test(js));
check('workspace.js auto-titles new threads', /autoTitle/.test(js));
check('workspace.js auto-scrolls the timeline', /scrollTimeline/.test(js) && /scrollTo/.test(js));
check('assistant bubbles have no dead color parameter', !/\brenderAssistantBubble\(\s*side,\s*color/.test(js));
check('workspace.js never sends a vote / Elo path', !/api\/vote\.php|winner_id/.test(js));

console.log(`\nthreads: ${passes} passed, ${failures} failed`);
process.exit(failures ? 1 : 0);
