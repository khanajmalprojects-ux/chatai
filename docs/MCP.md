# MCP Server — chataiopensource

`mcp-server/index.php` is a Model Context Protocol (MCP) server over Streamable
HTTP. It exposes the arena's core capabilities as JSON-RPC 2.0 tools so an MCP
client (e.g. Claude Desktop, Cursor, or any MCP-compatible host) can list models,
read the leaderboard, create battles, vote, run agents, build sandboxes, and
route prompts.

## Endpoint

```
POST /mcp
Content-Type: application/json
Authorization: Bearer <mcp-key>
```

`/mcp` routes through the root `mcp.php` wrapper to `mcp-server/index.php`.
The `mcp-server/` directory itself is blocked from direct web access.

Single JSON-RPC 2.0 response per request. `initialize`, `tools/list`, and
`tools/call` are the supported methods.

## Authentication

Every MCP call requires a bearer key in the `Authorization` header:

```
Authorization: Bearer <key>
```

Keys are validated against `includes/api_keys.php`. Missing or invalid keys
return `401`.

## Tool permission map

| Tool | Scope | Purpose |
| --- | --- | --- |
| `list_models` | read | List models with optional filters (arena, license, max price, min context). |
| `leaderboard` | read | Elo + Bradley-Terry ratings with 95% bootstrap CI for an arena. |
| `model_route` | read | Route a prompt to the best available model. |
| `battle` | write | Create a blind battle between two models. Returns `battle_id`. |
| `vote` | write | Record a vote on a battle. Updates Elo ratings. |
| `agent_run` | write | Run an autonomous tool-using agent on a goal. |
| `sandbox_build` | write | Create a coding sandbox session with two agents. |

## Per-key quotas

Each MCP key has a daily call limit (default 1000 calls/day, configurable via
`CHATAIOPS_MCP_DAILY_CALLS`). Quotas reset at UTC midnight. Exceeding the quota
returns a JSON-RPC error.

## Origin policy

Requests carry an `Origin` header. Allowed origins are configured via
`CHATAIOPS_MCP_ORIGIN` (comma-separated). When unset, all origins are allowed
(local dev). Disallowed origins return `403`.

## Limits

- Request size: 1 MB maximum (`413`).
- Execution time per tool call: 30 seconds maximum (configurable via
  `CHATAIOPS_MCP_EXECUTION_TIMEOUT`).
- Audit log: tool calls are logged without secrets.

## Tools

### `list_models`

List models with optional filters.

```
{
  "arena": "text",          // optional arena slug
  "license": "MIT",         // optional license substring
  "max_price": 0.5,         // optional max blended price per 1M tokens
  "min_context": 4096       // optional min context length in tokens
}
```

### `leaderboard`

Get Elo + Bradley-Terry ratings with 95% bootstrap CI for an arena.

```
{
  "arena": "text",   // optional arena slug; omit for global
  "category": "overall" // optional category slug
}
```

### `battle`

Create a blind battle between two models. Returns `battle_id`.

```
{
  "prompt": "Explain quantum computing in one paragraph.",
  "model_a_id": 1,   // optional; random if omitted
  "model_b_id": 2,   // optional; random if omitted
  "arena": "text"    // optional; default "text"
}
```

### `vote`

Record a vote on a battle. Updates Elo ratings.

```
{
  "battle_id": 42,
  "winner": "a"      // "a", "b", "tie", or "both_bad"
}
```

### `agent_run`

Run an autonomous tool-using agent on a goal.

```
{
  "prompt": "Research solid-state batteries for EVs.",
  "model_id": 1,     // optional; best available if omitted
  "max_steps": 5     // optional; default 5, max 15
}
```

### `sandbox_build`

Create a coding sandbox session with two agents.

```
{
  "prompt": "Build a todo app in React.",
  "model_a_id": 1,   // optional
  "model_b_id": 2    // optional
}
```

### `model_route`

Route a prompt to the best available model.

```
{
  "prompt": "Write a Python function to parse CSV.",
  "arena": "text"    // optional; default "text"
}
```

## Errors

JSON-RPC 2.0 error codes:

| Code | Meaning |
| --- | --- |
| -32700 | Parse error (invalid JSON) |
| -32600 | Invalid request |
| -32601 | Method not found / unknown tool |
| -32602 | Invalid params |
| -32000 | Server error (auth, origin, quota, permission) |

HTTP status codes are also set: `400`, `401`, `403`, `413`, `404`.

## Example

```bash
curl -X POST https://chataiopensource.com/mcp \
  -H "Content-Type: application/json" \
  -H "Authorization: Bearer <mcp-key>" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}'
```

## Security notes

- Bearer key required on all calls; no unauthenticated access.
- Per-tool read/write scopes enforced server-side.
- Per-key daily quotas prevent abuse.
- Origin policy restricts cross-origin callers.
- Request size and execution time capped.
- Audit log records calls without secrets.
