# Installation

For cPanel specifically, follow [CPANEL_INSTALL.md](CPANEL_INSTALL.md). This page describes the generic requirements and layout so you can install on any Apache or LiteSpeed host (DirectAdmin, Plesk, a VPS).

## Requirements

| Item | Required | Notes |
|---|---|---|
| PHP | 8.2+ | Tested on 8.2.36; CI workflow matrix 8.2-8.5 |
| `json`, `mbstring`, `hash`, `session` | Yes | |
| `pdo_sqlite` | No | SQLite storage; otherwise JSON files with `flock` |
| `fileinfo` | Recommended | MIME detection for uploads and `get_file_info` |
| `curl` | No | HTTP self-test in installer step 9 and the admin System page |
| `proc_open`, `proc_get_status`, `proc_terminate`, `proc_close`, `stream_select` | No | Only for the terminal tools. Hidden automatically if disabled |
| Web server | Apache 2.4 / LiteSpeed with `.htaccess` + `mod_rewrite` | nginx: see below |
| HTTPS | Yes | Plain HTTP is refused except from localhost |

No Composer, Node.js or shell access is needed. `vendor/` ships empty.

## Layout

```
cpanel-mcp-gateway/
├── public/          ← the only web-facing directory (document root)
│   ├── mcp.php      ← MCP endpoint (/mcp via .htaccess)
│   ├── admin/       ← admin panel
│   ├── installer/   ← removed after installation
│   └── download.php ← single-use download links
├── app/             ← PHP classes (App\ namespace)
├── config/          ← app.php defaults + local.php written by the installer
├── storage/         ← data, logs, cache, sessions (can be moved outside)
├── resources/       ← views and translations
└── bootstrap.php
```

Every non-public directory contains a deny-all `.htaccess` and an empty `index.html` as a second line of defence.

## Steps

1. Extract the release ZIP so that the web server's document root is `cpanel-mcp-gateway/public`.
2. Make sure `config/` and `storage/` are writable by the PHP user (on suPHP/LSAPI the files belong to you, so 755/644 is enough).
3. Open `https://your-host/installer/` and complete the 10 steps.

## nginx

`.htaccess` is not read by nginx. Point the root at `public/` and add:

```nginx
location = /mcp            { rewrite ^ /mcp.php last; }
location ~ ^/mcp/([A-Za-z0-9_-]{20,200})/?$ { rewrite ^ /mcp.php?url_token=$1 last; }
location ~ /\.             { deny all; }
location ~ \.(json|lock|log|sqlite|bak)$ { deny all; }
fastcgi_param HTTP_AUTHORIZATION $http_authorization;
```

The nginx configuration is provided as guidance and is not covered by the automated tests.

## Local development

```bash
php -S 127.0.0.1:8080 -t public tests/Support/router.php
```

`tests/Support/router.php` mimics `public/.htaccess`. Requests from `127.0.0.1` with host `localhost`/`127.0.0.1` may use plain HTTP.

## Storage drivers

`storage_driver` in `config/local.php`:

- `auto` (default): SQLite if `pdo_sqlite` is available, otherwise JSON.
- `sqlite`: a SQLite database in `storage/data/`, `BEGIN IMMEDIATE` transactions so concurrent requests serialize writes.
- `json`: one JSON file per collection, written to a temporary file and renamed, guarded by an exclusive `flock`.

Both drivers are exercised by the tests (FilesystemTest and HttpIntegrationTest).
