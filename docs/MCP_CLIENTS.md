# Connecting MCP clients

| | |
|---|---|
| Endpoint | `https://mcp.example.com/mcp` (or `https://example.com/<folder>/mcp` when installed inside `public_html`) |
| Transport | Streamable HTTP, `POST` only, JSON responses (no SSE stream) |
| Authentication | `Authorization: Bearer mcpgw_...` |
| Protocol revisions | `2025-03-26`, `2025-06-18`, `2025-11-25`, `2026-07-28` |

> **How this page was verified.** The gateway's protocol behaviour (handshake, version negotiation, headers, errors, every tool) is covered by the automated tests in `tests/`, which talk to it over real HTTP. The client configurations below follow each client's own documentation at the time of writing; the clients themselves are not run in CI. If a client changes its config format, its documentation wins.

## Compatibility

| Client | Status | Notes |
|---|---|---|
| Claude Code | Supported | Remote HTTP server with a custom header |
| Cursor | Supported | `url` + `headers` |
| VS Code (Copilot agent mode) | Supported | `type: "http"` + `headers` |
| Gemini CLI | Supported | `httpUrl` + `headers` |
| Windsurf, Cline, Continue, and other clients that accept an HTTP URL **and** custom headers | Expected to work | Same settings: URL + Authorization header |
| Claude.ai / Claude Desktop "custom connectors" | Only in URL token mode | Connectors support OAuth or no authentication; they cannot send a static Bearer header. This gateway does not implement OAuth |
| ChatGPT connectors / developer mode | Only in URL token mode | Same reason |
| Clients that only support stdio (local command) | Not supported | Would need a third-party stdio-to-HTTP bridge running on your computer |
| Clients that require SSE (`GET` stream, the old 2024-11-05 HTTP+SSE transport) | Not supported | The gateway answers `GET /mcp` with 405, which is allowed by the Streamable HTTP specification |

## Claude Code

```bash
claude mcp add --transport http cpanel https://mcp.example.com/mcp \
  --header "Authorization: Bearer mcpgw_YOUR_TOKEN"
```

Add `--scope user` to make it available in every project, or `--scope project` to write it to `.mcp.json` (do not commit a real token; use an environment variable):

```json
{
  "mcpServers": {
    "cpanel": {
      "type": "http",
      "url": "https://mcp.example.com/mcp",
      "headers": { "Authorization": "Bearer ${CPANEL_MCP_TOKEN}" }
    }
  }
}
```

Check with `claude mcp list` and, inside Claude Code, `/mcp`.

## Cursor

`~/.cursor/mcp.json` (global) or `.cursor/mcp.json` (project):

```json
{
  "mcpServers": {
    "cpanel": {
      "url": "https://mcp.example.com/mcp",
      "headers": { "Authorization": "Bearer mcpgw_YOUR_TOKEN" }
    }
  }
}
```

## VS Code

`.vscode/mcp.json`:

```json
{
  "inputs": [
    { "type": "promptString", "id": "cpanel-token", "description": "CPanel MCP token", "password": true }
  ],
  "servers": {
    "cpanel": {
      "type": "http",
      "url": "https://mcp.example.com/mcp",
      "headers": { "Authorization": "Bearer ${input:cpanel-token}" }
    }
  }
}
```

## Gemini CLI

`~/.gemini/settings.json`:

```json
{
  "mcpServers": {
    "cpanel": {
      "httpUrl": "https://mcp.example.com/mcp",
      "headers": { "Authorization": "Bearer mcpgw_YOUR_TOKEN" }
    }
  }
}
```

## Claude.ai, Claude Desktop and ChatGPT connectors (URL token mode)

These products add remote MCP servers as "connectors" and authenticate with OAuth. Since this gateway uses static tokens, the only way to connect them is to put the token in the URL:

1. Admin panel → **Security** → enable **Allow token in URL** → Save.
2. Admin panel → **Tokens** → create a token just for this connector, with the smallest roots/permissions and an expiry date.
3. In the connector settings, use `https://mcp.example.com/mcp/mcpgw_YOUR_TOKEN` as the URL and leave OAuth fields empty.

Risks: the URL (and therefore the token) can be kept in the product's settings, in proxy logs and in your web server's raw access log. Revoke the token as soon as you stop using it. See [SECURITY.md](../SECURITY.md#url-token-mode).

These connectors reach your server from the provider's cloud, so an **IP allowlist** on the MCP endpoint will block them unless you add the provider's published IP ranges.

## Testing with curl

```bash
curl -s https://mcp.example.com/mcp \
  -H "Authorization: Bearer mcpgw_YOUR_TOKEN" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json, text/event-stream" \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"curl","version":"1"}}}'
```

Then list tools (legacy revisions send the negotiated version in a header):

```bash
curl -s https://mcp.example.com/mcp \
  -H "Authorization: Bearer mcpgw_YOUR_TOKEN" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json, text/event-stream" \
  -H "MCP-Protocol-Version: 2025-06-18" \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/list"}'
```

The admin panel's **System** page has a button that runs the same checks from the server.

## Protocol notes for client developers

- **Stateless.** No `Mcp-Session-Id` is issued; every request is authenticated on its own. Requests can go to any PHP worker.
- **Legacy revisions** (`2025-03-26`, `2025-06-18`, `2025-11-25`): `initialize` negotiates the version (the server answers with the highest version it supports if the requested one is unknown). Later requests should send `MCP-Protocol-Version`; when it is absent, `2025-03-26` is assumed as the specification requires. JSON-RPC batches are accepted only for `2025-03-26`.
- **Modern revision** (`2026-07-28`): no handshake. Each request carries `params._meta["io.modelcontextprotocol/protocolVersion"]` and the `MCP-Protocol-Version`, `Mcp-Method` and `Mcp-Name` headers. `server/discover` returns capabilities. A header that does not match the body gives error `-32020` (HTTP 400); an unsupported version gives `-32022` with `data.supported` and `data.requested`.
- Notifications (no `id`) receive `202 Accepted` with an empty body.
- `structuredContent` is included in tool results for `2025-06-18` and later.
- `GET` and `DELETE` on `/mcp` return `405`.
- Rate limit headers: `X-RateLimit-Limit`, `X-RateLimit-Remaining`, and `Retry-After` on 429.
