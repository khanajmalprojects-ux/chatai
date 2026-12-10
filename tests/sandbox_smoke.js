// Source-level smoke suite for the Coding Sandbox.
//
// The sandbox touches five files (migration, include, tools, API, page, JS).
// A PHP runtime is required to truly exercise it (tests/run.php covers the
// storage/validation logic), so this suite pins the *wiring* that breaks
// silently: a renamed tool, a lost context key, a page that forgets to load
// its script, an endpoint that returns model identity before a vote.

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

const sandboxInclude = read('includes/sandbox.php');
const tools = read('includes/tools.php');
const agent = read('includes/agent.php');
const api = read('api/sandbox.php');
const page = read('sandbox.php');
const shell = read('includes/shell.php');
const js = read('assets/sandbox.js');

console.log('\nsandbox: module + migration');
for (const fn of [
    'sandbox_normalize_path', 'sandbox_write', 'sandbox_read', 'sandbox_list_files',
    'sandbox_search', 'sandbox_validate_content', 'sandbox_validate_project',
    'sandbox_demo_build', 'sandbox_is_local', 'sandbox_agent_system_prompt',
    'sandbox_new_session'
]) {
    check(`includes/sandbox.php defines ${fn}()`, new RegExp(`function ${fn}\\s*\\(`).test(sandboxInclude));
}
check('migration exists', fs.existsSync(path.join(ROOT, 'migrations', '20261210_sandbox.sql')));
check('schema.sql mirrors sandbox tables', /CREATE TABLE IF NOT EXISTS sandbox_files/.test(read('schema.sql')));

console.log('\nsandbox: tool registry');
for (const tool of ['sb_write_file', 'sb_read_file', 'sb_list_dir', 'sb_search', 'sb_validate']) {
    check(`tools.php registers ${tool}`, new RegExp(`'${tool}' =>`).test(tools));
}
check('tools.php requires the sandbox module', /require_once __DIR__ \. '\/sandbox\.php'/.test(tools));
check('agent.php forwards tool_ctx', /tool_ctx/.test(agent));

console.log('\nsandbox: API');
check('API declares helper functions before any response', /sandbox_resolve_model/.test(api) && /sandbox_side_payload/.test(api));
check('API has a reveal path', /reveal/.test(api));
const buildResponse = api.slice(api.lastIndexOf('json_response(['));
check('build response is anonymous (no model identity)', !/['"]name['"]|model_a_id|model_b_id/.test(buildResponse));
check('build response carries sides', /['"]sides['"] => \['a' =>/.test(buildResponse));

console.log('\nsandbox: page + shell');
check('sandbox.php loads its script', /assets\/sandbox\.js/.test(page));
check('sandbox.php renders the composer', /id="sandbox-form"/.test(page));
check('sandbox.php renders two side panels', /data-side="a"/.test(page) && /data-side="b"/.test(page));
check('sidebar links the sandbox', /'sandbox' => \['href' => 'sandbox\.php'/.test(shell));

console.log('\nsandbox: agentic depth (memory + auto-verify)');
check('module defines project summary (memory)', /function sandbox_project_summary\s*\(/.test(sandboxInclude));
check('payload accepts a memory context', /function sandbox_side_payload\s*\(string \$session, string \$side, array \$model, string \$goal, \?string \$memory/.test(api));
check('memory is injected into the system prompt', /Project memory/.test(api));
check('payload appends an auto-verify step', /Auto-verify/.test(api));
check('payload returns a verify verdict', /'verify' =>/ .test(api));
check('API seeds memory from project summaries', /sandbox_project_summary\(\$sessionId/.test(api));
check('client renders a verify badge', /sb-verify/.test(js));

console.log(`\n${failures === 0 ? 'ALL PASS' : 'FAILURES'}  ${passes} passed, ${failures} failed\n`);
process.exit(failures === 0 ? 0 : 1);
