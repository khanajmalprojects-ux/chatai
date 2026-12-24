/*
 * WebMCP: expose a small set of read-only tools to in-browser agents.
 *
 * Registered on page load only when the browser provides navigator.modelContext.
 * The tools call the same public JSON endpoints the human UI already uses, so
 * no additional privileges are granted and no secrets are exposed.
 */
(function () {
    'use strict';

    var mc = typeof navigator !== 'undefined' ? navigator.modelContext : null;
    if (!mc || typeof mc.registerTool !== 'function') {
        return;
    }

    var origin = (typeof location !== 'undefined' && location.origin && location.origin !== 'null')
        ? location.origin
        : 'https://chataiopensource.com';

    function jsonResult(value) {
        return { content: [{ type: 'text', text: JSON.stringify(value) }] };
    }

    async function fetchJson(path) {
        var res = await fetch(origin + path, { headers: { 'Accept': 'application/json' } });
        if (!res.ok) {
            throw new Error('Request failed with HTTP ' + res.status);
        }
        return res.json();
    }

    var tools = [
        {
            name: 'list_models',
            description: 'List AI models available on chataiopensource.com with ratings and metadata.',
            inputSchema: {
                type: 'object',
                properties: {
                    arena: { type: 'string', description: 'Optional arena slug, for example text or code.' }
                }
            },
            execute: async function (input) {
                var arena = input && typeof input.arena === 'string' ? input.arena : '';
                var query = arena ? '?arena=' + encodeURIComponent(arena) : '';
                return jsonResult(await fetchJson('/api/models.php' + query));
            }
        },
        {
            name: 'get_leaderboard',
            description: 'Get the community Elo leaderboard for AI models on chataiopensource.com.',
            inputSchema: {
                type: 'object',
                properties: {
                    arena: { type: 'string', description: 'Optional arena slug, for example text or code.' },
                    limit: { type: 'integer', description: 'Maximum number of models to return.', minimum: 1, maximum: 100 }
                }
            },
            execute: async function (input) {
                var params = new URLSearchParams();
                if (input && typeof input.arena === 'string' && input.arena) {
                    params.set('arena', input.arena);
                }
                if (input && Number.isInteger(input.limit)) {
                    params.set('limit', String(input.limit));
                }
                var qs = params.toString();
                return jsonResult(await fetchJson('/api/leaderboard.php' + (qs ? '?' + qs : '')));
            }
        },
        {
            name: 'open_battle',
            description: 'Open a blind two-model battle with a prompt on chataiopensource.com.',
            inputSchema: {
                type: 'object',
                properties: {
                    prompt: { type: 'string', description: 'The prompt to send to two anonymous models.' }
                },
                required: ['prompt']
            },
            execute: async function (input) {
                var prompt = input && typeof input.prompt === 'string' ? input.prompt.trim() : '';
                if (!prompt) {
                    throw new Error('prompt is required');
                }
                return {
                    url: origin + '/index.php?prompt=' + encodeURIComponent(prompt),
                    content: [{ type: 'text', text: 'Open ' + origin + '/index.php and paste the prompt, or use this link: ' + origin + '/index.php?prompt=' + encodeURIComponent(prompt) }]
                };
            }
        }
    ];

    tools.forEach(function (tool) {
        try {
            mc.registerTool(tool);
        } catch (_) {
            /* A browser stub or an unsupported tool shape must not break the page. */
        }
    });
})();
