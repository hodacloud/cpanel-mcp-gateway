# Shared hosting limitations

Shared hosting is a restricted environment. These are the limits that affect the gateway and what it does about them.

| Limitation | Effect | What the gateway does |
|---|---|---|
| No long-running processes | PHP requests are killed after `max_execution_time` (often 30-60 s) and by the host's process killers | Every tool finishes within one request. Commands run synchronously with a timeout; there are no background jobs. `get_command_status` only returns stored results |
| No server-sent events / streaming | Many hosts buffer output (gzip, LiteSpeed cache, ModSecurity) | Responses are plain JSON, never an SSE stream. `GET /mcp` returns 405 |
| `proc_open` often disabled | Terminal impossible | Terminal tools are hidden automatically; the System page lists the missing functions |
| No root/sudo, no package installs | Only binaries the host provides | `list_allowed_commands` reports which ones exist |
| CLI PHP may differ from web PHP | `php -v` may show another version | Set the PHP binary path in Terminal settings |
| `open_basedir` | PHP cannot see paths outside the allowed list | Roots outside `open_basedir` are refused at creation with a clear message |
| `post_max_size`, `upload_max_filesize`, `memory_limit` | Large uploads fail before the gateway sees them | Limits are shown in System; base64 overhead is ~33 %. Typical safe upload size is a few MiB |
| `Authorization` header stripped by some CGI setups | 401 "Missing bearer token" | `.htaccess` restores it; URL token mode as last resort |
| ModSecurity / WAF rules | Requests containing code (for example writing a PHP file) may be blocked with 403/406 before reaching PHP | Ask the host to whitelist the endpoint, or use smaller/other payloads |
| No OAuth server | Claude.ai / ChatGPT connectors cannot use header tokens | URL token mode, with its risks documented |
| Process visibility | Other processes and system metrics are hidden | `get_process_info` reports only the current PHP worker |
| No `chmod`/`chown` tool | Permissions can be read, not changed | Intentional: changing permissions is a common way to break shared hosting accounts |
| File locking on NFS-backed homes | `flock` may be advisory or slow | SQLite driver is preferred when available; JSON writes are still atomic via rename |
| Symbolic links | Hosts with `SymLinksIfOwnerMatch` | The gateway never follows links outside a root, regardless of web server settings |
| Disk quota | Writes fail when the quota is full | Errors are reported as tool errors; `get_disk_usage` shows usage and free space when allowed |

## What was tested where

- The automated tests were run on Windows with PHP 8.2.36 (development machine). The repository's GitHub Actions workflow runs the same suite on Ubuntu with PHP 8.2, 8.3, 8.4 and 8.5, where real symbolic links are used; see the Actions tab for its results. On Windows, symbolic link tests use directory junctions, because creating symlinks needs extra privileges there.
- The HTTP tests use PHP's built-in web server with a router that mimics `public/.htaccess`. Apache/LiteSpeed `.htaccess` behaviour itself (rewrites, `Authorization` passing, deny rules) is **not** exercised by the automated tests; it follows standard cPanel configuration.
- The MCP clients listed in [MCP_CLIENTS.md](MCP_CLIENTS.md) are not run by the tests; their configuration follows their documentation.

See [TEST_REPORT.md](TEST_REPORT.md) for the latest run.
