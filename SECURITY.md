# Security

This gateway gives an AI client access to files on your hosting account. Treat every token like an FTP password with the permissions you granted it.

## Reporting a vulnerability

Please do not open a public issue. Use GitHub's **Report a vulnerability** (private security advisory) on this repository. We aim to answer within 7 days.

## Threat model

| Threat | Mitigation |
|---|---|
| Token theft from the database | Only HMAC-SHA256(app_key, token) is stored. The raw token is shown once at creation |
| Token guessing | 256 random bits (`random_bytes`), constant-time comparison (`hash_equals`), failed attempts per IP are rate limited (`auth_fail_limit_per_minute`) |
| Token abuse | Per-token rate limit, expiry, revocation, last-used time and IP shown in the panel, audit log of every call |
| Path traversal (`../`, `%2e%2e`, NUL bytes, absolute paths, Windows drive letters, backslashes) | Rejected lexically before touching the filesystem |
| Symlink / junction escape | Every path is resolved with `realpath` and must stay inside the root's real path; listing and copying skip links that point outside |
| Deleting a root or the home directory | `delete_directory` refuses the root itself, any directory that contains a root, the home directory and the gateway's own directories |
| Uploading a web shell | Executable extensions (`.php`, `.phtml`, `.phar`, `.htaccess`, `.user.ini`, `.cgi`, `.sh`, `.svg`, ...) are refused for `write_file`, `upload_file`, `copy_file` and `move_file` unless "Allow executable files" is enabled on that root |
| Secrets inside roots | `.ssh`, `.gnupg`, `.my.cnf`, `.htpasswd`, `.git-credentials`, ... are denied by name in every tool and in `grep -r` |
| Reaching gateway data through a root | The gateway's own directory and storage directory can never be a root, and when a root contains them (for example `/home/USER`) every path inside them is denied |
| Shell injection in the terminal | No shell. Commands are tokenized, checked against the allowlist and run with `proc_open` using an argument array. Pipes, redirects, `;`, `&&`, backticks and `$()` are refused |
| Long-running processes | Timeout (default 15 s, max 60 s), output limit (256 KiB), the process is killed on timeout |
| DNS rebinding | `Host` header must be in `allowed_hosts` (filled by the installer) |
| Cross-site requests from browsers | `Origin`, when present, must be same-origin or in `allowed_origins`. The admin panel uses `SameSite=Strict` cookies and a CSRF token on every form |
| Plain HTTP | Refused (`force_https`), except from localhost for development |
| Large requests | `max_request_bytes` (default 16 MiB) checked before parsing; per-root read and upload limits |
| Information leaks | Errors use root-relative paths only; command output replaces root paths with `<rootname>`; tokens and passwords are never logged; file content is not stored in the audit log |
| Admin brute force | Lockout after 5 failed logins from one IP for 15 minutes; password hashing with Argon2id (bcrypt fallback); same response time for unknown users |
| Session hijacking | `HttpOnly`, `Secure`, `SameSite=Strict`, session ID regenerated on login, session bound to the User-Agent, idle timeout (30 min) |
| Installer takeover | The first browser claims the installer for 2 hours; after completion a lock file prevents re-running and `public/installer/` is deleted |
| Direct access to config/storage | Deny-all `.htaccess` in every non-public folder, and the recommended layout keeps them outside the document root |

## Hardening checklist

- [ ] Use a dedicated subdomain whose document root is `cpanel-mcp-gateway/public`.
- [ ] Valid HTTPS certificate; keep **Force HTTPS** on.
- [ ] One token per client/device, with an expiry date. Revoke tokens you no longer use.
- [ ] Grant the narrowest roots possible (for example `public_html/wp-content/themes/my-theme`, not the whole home directory).
- [ ] Keep `delete`, `upload` and "Allow executable files" off unless needed.
- [ ] Keep the terminal off unless needed; when on, keep the default allowlist.
- [ ] Set **Admin IP allowlist** if your IP is static.
- [ ] Keep **URL token mode** off unless a client needs it (see below).
- [ ] Review **Logs** occasionally; download and clear them if they get large.
- [ ] Take backups (cPanel → Backup) before letting an AI client write to production sites.

## URL token mode

Some clients cannot send an `Authorization` header (Claude.ai and ChatGPT custom connectors without OAuth). For them you can enable **Allow token in URL** in the Security page and use `https://host/mcp/<token>`. Be aware:

- the token appears in the URL, which may be stored by the client, by proxies and in the web server's access log (cPanel → Raw Access);
- create a dedicated token for this, with minimal permissions and an expiry date;
- the gateway itself never logs the URL token.

## What this gateway cannot protect against

- Anything an authorized token is allowed to do. An AI client with write access to `public_html` can break your website.
- A compromised hosting account, or other software on the same account that is vulnerable.
- Prompt injection: files the AI reads may contain instructions. Give the client only the permissions you would give a human assistant.

See also [docs/LIMITATIONS.md](docs/LIMITATIONS.md).
