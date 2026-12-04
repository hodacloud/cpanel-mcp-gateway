# Installing on cPanel (no SSH)

This walkthrough uses only cPanel's web interface. Replace `example.com` with your domain and `USER` with your cPanel username.

## 1. Check PHP

cPanel → **MultiPHP Manager** (or **Select PHP Version** on CloudLinux):

- Choose **PHP 8.2 or newer** for the domain you will use.
- On CloudLinux "Select PHP Version" → **Extensions**, make sure `mbstring`, `json`, `fileinfo` and `pdo_sqlite` are ticked. `curl` is optional (used by the self-test in the admin panel).

## 2. Create a subdomain (recommended)

cPanel → **Domains** (or **Subdomains**) → **Create A New Domain**:

| Field | Value |
|---|---|
| Domain | `mcp.example.com` |
| Document Root | `cpanel-mcp-gateway/public` |

Untick "Share document root" if it is shown. A document root **outside** `public_html` means the application code, configuration and data are never reachable from the web, even if `.htaccess` were ignored.

Then cPanel → **SSL/TLS Status** → run **AutoSSL** for the new subdomain and wait until it has a valid certificate.

> **Alternative without a subdomain:** extract the package inside `public_html` (for example `public_html/mcp-gateway/`). The top-level `.htaccess` blocks everything except `public/`, and the endpoint becomes `https://example.com/mcp-gateway/mcp`. This works, but it relies on `.htaccess` being honoured, so the subdomain layout is safer.

## 3. Upload and extract

1. Download `cpanel-mcp-gateway-1.0.0.zip` and, if you want, compare its SHA-256 with the `.sha256` file from the release.
2. cPanel → **File Manager** → open your home directory (`/home/USER`).
3. **Upload** → choose the ZIP → wait for 100 %.
4. Right-click the ZIP → **Extract** → extract to `/home/USER`. You now have `/home/USER/cpanel-mcp-gateway/`.
5. Delete the ZIP.

Permissions from the ZIP are 644 for files and 755 for directories, which is what suPHP / LSAPI hosts expect. Do **not** set 777 anywhere.

## 4. Run the installer

Open `https://mcp.example.com/installer/`.

The first browser that opens the installer claims it for 2 hours; other visitors see "installer in use". If you lose your session, wait or delete `storage/data/installer.claim` in File Manager.

| Step | What happens |
|---|---|
| 1. PHP version | Must be 8.2 or newer |
| 2. PHP extensions | Required and optional extensions |
| 3. PHP functions | `random_bytes`, `hash_hmac`, `realpath`, `flock`, `proc_open` (only for the terminal) ... |
| 4. File permissions | `config/` and `storage/` must be writable |
| 5. Storage directory | Leave empty to use `cpanel-mcp-gateway/storage`. If the package is inside `public_html`, the installer suggests a directory outside it, for example `/home/USER/mcp-gateway-data` |
| 6. Administrator | Username and a password of at least 12 characters |
| 7. API token | A first token is created. **Copy it now**: only a hash is stored |
| 8. Root directory | Pick a directory the AI may use, for example `/home/USER/public_html`, and its permissions. `/`, `/home`, system directories and the gateway's own folders are refused |
| 9. Test MCP endpoint | Runs `initialize`, `list_roots` and `list_files` in-process and over HTTPS |
| 10. Finish | Writes the lock file, records the allowed host names and deletes `public/installer/` |

After step 10 the installer cannot run again (`storage/data/installed.lock`). If the hosting account does not allow PHP to delete `public/installer/`, delete it in File Manager.

## 5. Log in to the admin panel

`https://mcp.example.com/admin/`

Recommended first actions:

- **Security**: keep "Force HTTPS" on; add your own IP to "Admin IP allowlist" if it is static.
- **Tokens**: create one token per client or computer, with only the roots and permissions it needs, and an expiry date.
- **Roots**: keep `delete` and `upload` off unless needed; leave "Allow executable files" off.
- **Terminal**: leave it off unless you need it.

## 6. Connect a client

See [MCP_CLIENTS.md](MCP_CLIENTS.md). For Claude Code:

```bash
claude mcp add --transport http cpanel https://mcp.example.com/mcp --header "Authorization: Bearer mcpgw_YOUR_TOKEN"
```

## Updating

1. Download the new ZIP.
2. In File Manager, extract it to a temporary folder, for example `/home/USER/gw-new/`.
3. Copy everything **except** `config/local.php` and `storage/` over `/home/USER/cpanel-mcp-gateway/`.
4. Delete `public/installer/` from the copied files (the lock file prevents it from running anyway).
5. Read [CHANGELOG.md](../CHANGELOG.md) for upgrade notes.

## Uninstalling

1. Revoke all tokens in the admin panel.
2. Delete the subdomain and `/home/USER/cpanel-mcp-gateway/` (and the external storage directory if you chose one).
