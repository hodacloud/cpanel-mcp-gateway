# CPanel MCP Gateway

An MCP (Model Context Protocol) server written in plain PHP for **cPanel shared hosting**. It lets AI clients such as Claude Code, Cursor or VS Code manage the files of your hosting account, and optionally run a small allowlist of commands, over **Streamable HTTP** with **Bearer tokens**.

No SSH, no Node.js, no Composer and no root access are needed: upload one ZIP in cPanel File Manager, extract it, open the web installer and follow 10 steps.

```
AI client  ──HTTPS + Bearer token──►  https://mcp.example.com/mcp  ──►  your files in /home/USER/...
                                         (PHP 8.2+, this gateway)
```

## Features

| Area | What you get |
|---|---|
| Protocol | JSON-RPC 2.0 over Streamable HTTP (`POST /mcp`), stateless, no PHP sessions. Revisions `2025-03-26`, `2025-06-18`, `2025-11-25` (initialize handshake) and `2026-07-28` (per-request, `server/discover`). |
| Authentication | Several API tokens, each with a name, per-root permissions, optional expiry and its own rate limit. Only an HMAC of each token is stored; the raw value is shown once. |
| File tools | 14 tools plus `list_roots`: list, read, write (atomic), upload, download, copy, move, delete, search, create/delete directory, info, disk usage, permissions. |
| Roots | You decide which directories are reachable (for example `public_html`), with separate read / write / upload / download / delete / execute switches and size limits. |
| Terminal | Optional and off by default. Allowlisted commands only (`ls`, `grep`, `php -l`, ...), no shell, timeouts and output limits. Turns itself off when the host disables `proc_open`. |
| Admin panel | Dashboard, Tokens, Roots, Terminal, Security, Logs, System. Session hardening, CSRF protection, Argon2id/bcrypt passwords, login lockout. |
| Security | HTTPS enforcement, Origin and Host checks (DNS rebinding), IP allowlists, rate limits, request size limits, path traversal and symlink escape protection, audit log. |
| Storage | SQLite when available, otherwise JSON files with `flock` and atomic writes. Log rotation. |

## Requirements

- PHP **8.2 or newer** (tested on 8.2; the CI workflow covers 8.2 to 8.5 on Linux)
- Extensions: `json`, `mbstring`, `hash`, `session` (always), `pdo_sqlite` (optional), `fileinfo` (recommended), `curl` (optional, for the endpoint self-test)
- Apache or LiteSpeed with `mod_rewrite` and `.htaccess` (standard on cPanel)
- An HTTPS certificate (AutoSSL is fine)

The installer checks all of this for you in steps 1 to 4.

## Quick install

1. Download `cpanel-mcp-gateway-1.0.0.zip` from the [Releases](../../releases) page.
2. In cPanel, create a subdomain such as `mcp.example.com` and set its **document root** to `cpanel-mcp-gateway/public` (outside `public_html`).
3. In **File Manager**, upload the ZIP to your home directory and choose **Extract**.
4. Open `https://mcp.example.com/installer/` and complete the 10 steps. Copy the token shown in step 7: it is displayed only once.
5. Connect your client (see below).

Step by step with screenshots-free instructions: [docs/CPANEL_INSTALL.md](docs/CPANEL_INSTALL.md). Generic install: [docs/INSTALL.md](docs/INSTALL.md). راهنمای فارسی: [docs/fa/INSTALL_FA.md](docs/fa/INSTALL_FA.md).

## Connecting a client

The endpoint is `https://mcp.example.com/mcp` and every request carries `Authorization: Bearer <token>`.

**Claude Code**

```bash
claude mcp add --transport http cpanel https://mcp.example.com/mcp --header "Authorization: Bearer mcpgw_YOUR_TOKEN"
```

**Cursor / VS Code / other clients with HTTP + headers** (`mcp.json` style):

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

| Client | Works? | How |
|---|---|---|
| Claude Code | Yes | `claude mcp add --transport http ... --header` |
| Cursor | Yes | `url` + `headers` in `mcp.json` |
| VS Code (GitHub Copilot agent mode) | Yes | `"type": "http"`, `url`, `headers` in `.vscode/mcp.json` |
| Gemini CLI | Yes | `httpUrl` + `headers` in `settings.json` |
| Claude.ai / Claude Desktop custom connectors | Only with URL token mode | These connectors expect OAuth and cannot send a custom header. Enable "URL token" in Security and use `https://mcp.example.com/mcp/<token>` |
| ChatGPT connectors | Only with URL token mode | Same reason as above |
| stdio-only clients | No | This is an HTTP server. A local stdio-to-HTTP bridge would be needed |

Details, caveats and exact config files for each client: [docs/MCP_CLIENTS.md](docs/MCP_CLIENTS.md).

## Tools

| Tool | Permission | Description |
|---|---|---|
| `list_roots` | any | Roots this token can use and its permissions on each |
| `list_files` | read | Directory listing, optionally recursive |
| `read_file` | read | Text or base64, with offset/length |
| `write_file` | write | Atomic write, `overwrite` / `create` / `append`, optional `expected_sha256` |
| `upload_file` | upload | Base64 upload with extension and size checks |
| `download_file` | download | Inline base64 resource or single-use link (5 minutes) |
| `copy_file` | write | File or directory, within or across roots |
| `move_file` | write | Move or rename |
| `delete_file` | delete | One file or symlink |
| `search_files` | read | By name glob and/or content |
| `create_directory` | write | Optionally recursive |
| `delete_directory` | delete | Roots and the home directory are protected |
| `get_file_info` | read | Size, times, MIME, SHA-256 |
| `get_disk_usage` | read | Bounded scan plus free space |
| `get_file_permissions` | read | Octal and symbolic mode, owner, group |
| `execute_command` | execute + terminal | One allowlisted command, no shell |
| `get_command_status` | execute + terminal | Stored result of an earlier command |
| `list_allowed_commands` | execute + terminal | What is allowed and available |
| `get_php_info` | system info | PHP version, extensions, limits |
| `get_process_info` | system info | The current PHP worker |

Arguments, results and limits for every tool: [docs/TOOLS_REFERENCE.md](docs/TOOLS_REFERENCE.md).

## Security in short

- Tokens are 256-bit random values, stored as HMAC-SHA256 and compared with `hash_equals`.
- A token only sees the roots you grant it, and only with the permissions both the root and the token allow.
- Paths are checked lexically and again after `realpath`, so `../` and symlinks cannot leave a root.
- Executable files (`.php`, `.phtml`, `.htaccess`, ...) cannot be written or uploaded unless you allow it per root.
- Error messages never show absolute server paths or raw tokens.

Read [SECURITY.md](SECURITY.md) before going live, and [docs/LIMITATIONS.md](docs/LIMITATIONS.md) for what shared hosting cannot do.

## Documentation

| Document | Content |
|---|---|
| [docs/INSTALL.md](docs/INSTALL.md) | Installation on any Apache/LiteSpeed host |
| [docs/CPANEL_INSTALL.md](docs/CPANEL_INSTALL.md) | cPanel walkthrough |
| [docs/fa/INSTALL_FA.md](docs/fa/INSTALL_FA.md) | راهنمای نصب فارسی |
| [docs/MCP_CLIENTS.md](docs/MCP_CLIENTS.md) | Client configuration |
| [docs/TOOLS_REFERENCE.md](docs/TOOLS_REFERENCE.md) | Every tool and its arguments |
| [SECURITY.md](SECURITY.md) | Threat model, hardening checklist, reporting |
| [docs/TROUBLESHOOTING.md](docs/TROUBLESHOOTING.md) | Common errors and fixes |
| [docs/LIMITATIONS.md](docs/LIMITATIONS.md) | Shared hosting limits |
| [docs/TEST_REPORT.md](docs/TEST_REPORT.md) | Latest test run |
| [CHANGELOG.md](CHANGELOG.md) | Release notes |

## Development

```bash
php tests/run.php            # full test suite, no Composer needed
php tests/run.php Security   # only classes matching "Security"
php tools/build.php          # builds dist/cpanel-mcp-gateway-<version>.zip
```

Local server for trying it out: `php -S 127.0.0.1:8080 -t public tests/Support/router.php`, then open `http://127.0.0.1:8080/installer/` (HTTPS is not required on localhost).

## License

MIT, see [LICENSE](LICENSE).
