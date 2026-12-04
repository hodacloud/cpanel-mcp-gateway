# Troubleshooting

Start with the admin panel: **System** → "Test MCP endpoint" → **Run test** runs `initialize`, `tools/list` and `list_roots` against your own URL and shows what failed. **Logs** shows every refused request with its reason.

## HTTP errors from `/mcp`

| Status | JSON-RPC message | Cause | Fix |
|---|---|---|---|
| 401 | `Missing bearer token` | The `Authorization` header did not reach PHP | See "Authorization header is lost" below |
| 401 | `Invalid token` | Wrong, truncated or deleted token | Copy the whole value starting with `mcpgw_`; create a new token if lost |
| 401 | `Token expired` / `Token revoked` | | Create a new token or edit the expiry |
| 403 | `HTTPS is required` | Request over plain HTTP | Use `https://`. Behind Cloudflare or a proxy, add its addresses to **Trusted proxies** |
| 403 | `Host not allowed` | DNS rebinding protection: the host name is not in **Allowed hosts** | Security → add the host name (for example a new domain alias) |
| 403 | `Origin not allowed` | A browser-based client sent an `Origin` header | Security → add that origin to **Allowed origins** |
| 403 | `IP address not allowed` | IP allowlist is set | Add the client's IP or clear the list |
| 405 | `Method not allowed: use POST` | `GET`/`DELETE`, or a client that expects the old SSE transport | Use a Streamable HTTP client |
| 406 | `Client must accept application/json` | `Accept` header lacks `application/json` | Send `Accept: application/json, text/event-stream` |
| 413 | `Request body too large` | Over `max_request_bytes` | Raise the limit, or upload in smaller pieces |
| 415 | `Content-Type must be application/json` | | |
| 429 | `Rate limit exceeded` | Too many calls per minute for this token | Wait `Retry-After` seconds or raise the token's limit |
| 429 | `Too many failed authentication attempts` | 20 bad tokens per minute from one IP | Fix the client's token and wait a minute |
| 400 | `Unsupported protocol version` (-32022) | Client asked for a revision this server does not speak | Update the client or check `data.supported` |
| 503 | `Gateway is not installed yet` | Installer not finished | Open `/installer/` |
| 500 | `Internal error` | PHP error | See `storage/logs/php-error.log` |

## Authorization header is lost

Some Apache CGI/FastCGI setups drop the `Authorization` header. The shipped `public/.htaccess` already passes it to PHP in two ways (`RewriteRule ... E=HTTP_AUTHORIZATION` and `SetEnvIf`), and the gateway also reads `REDIRECT_HTTP_AUTHORIZATION`. If it still fails:

1. Check that `public/.htaccess` was extracted (File Manager → Settings → **Show hidden files**).
2. Ask your host whether `mod_rewrite` / `mod_setenvif` are enabled.
3. As a last resort, enable URL token mode (see [SECURITY.md](../SECURITY.md#url-token-mode)).

## "404 Not Found" for `/mcp`

`.htaccess` is not applied. Show hidden files in File Manager and confirm `public/.htaccess` exists. The endpoint also works without rewriting as `https://host/mcp.php`.

## Installer problems

| Symptom | Fix |
|---|---|
| "Installation in progress" (another browser session started it) | Continue in that browser, or delete `storage/data/installer.claim` in File Manager and reload |
| Step 4: not writable | File Manager → select `config` and `storage` → **Permissions** 755. Never 777 |
| Step 5: "Cannot create ..." | Create the directory in File Manager first, then retry |
| Step 9 HTTP test fails but in-process test passes | Usually missing HTTPS certificate, a firewall/ModSecurity rule, or a lost Authorization header. Finish the installer and use **System → Run test** after fixing |
| `/installer/` still reachable after finishing | It is locked by `storage/data/installed.lock` and shows "already installed". Delete `public/installer/` in File Manager anyway |

## Forgotten admin password

There is no e-mail reset. Whoever can create files in your account can reset it:

1. File Manager → open the storage directory (default `cpanel-mcp-gateway/storage/data/`, or the one chosen in installer step 5).
2. Create an empty file named `RESET_ADMIN`.
3. Open `/admin/`: a form asks for a new username and password.
4. The file is deleted after a successful reset.

Login lockout (5 failed attempts) expires after 15 minutes.

## Tool errors

| Message | Meaning |
|---|---|
| `Unknown root "..."` | Root name typo, root disabled, or not granted to this token. Call `list_roots` |
| `This token does not have "write" permission on root "..."` | The root or the token lacks that permission |
| `Path escapes the root directory` | A symbolic link or junction pointing outside the root |
| `Parent directory references ("..") are not allowed` / `Only paths relative to the root are accepted` | Use paths relative to the root |
| `Access to ".ssh" is blocked by policy` | Denied name (`.ssh`, `.my.cnf`, ...) |
| `This location belongs to the gateway and is protected` | The gateway's own files inside a root |
| `Creating executable or server-config files ...` | `.php`, `.htaccess` etc. Enable "Allow executable files" on the root if you really want this |
| `File changed since it was read (sha256 mismatch)` | Someone else changed the file; read it again |
| `File is binary; use encoding "base64"` | |
| `Upload exceeds the limit of ...` | Raise the root's upload limit; also check PHP `post_max_size` |

## Terminal

| Symptom | Cause |
|---|---|
| Terminal tools are not listed | Terminal disabled, token lacks terminal access, no root with `execute`, or the host disables `proc_open` (System page shows which functions are missing) |
| `available: false` in `list_allowed_commands`, or `"grep" is not installed or not accessible on this host` | The host does not provide that program, or `open_basedir` hides it |
| `php -v` shows a different version than the website | The CLI binary differs from the web PHP. Set **PHP binary** in Terminal settings, e.g. `/opt/cpanel/ea-php82/root/usr/bin/php` |
| Status `timeout` | Raise the timeout (max 60 s by default) or narrow the command (`find -maxdepth`, `grep --include`) |
| Pipes, `*`, `>` do nothing | By design: there is no shell |

## Where are the logs?

- Audit log: admin → **Logs** (stored as JSON Lines in `storage/logs/audit.log`, rotated to `audit.log.1` ... at 5 MiB, 5 files kept).
- PHP errors: `storage/logs/php-error.log`.
- Web server: cPanel → **Errors** and **Raw Access**.
