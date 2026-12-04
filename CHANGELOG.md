# Changelog

All notable changes are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/).

## [1.0.0] - 2026-12-04

First release.

### Added

- MCP server over Streamable HTTP (`POST /mcp`), stateless, JSON-RPC 2.0. Protocol revisions `2025-03-26`, `2025-06-18`, `2025-11-25` and `2026-07-28` (`server/discover`, per-request `_meta` version, `Mcp-Method`/`Mcp-Name` header validation).
- Multiple Bearer API tokens: HMAC-SHA256 storage, shown once, per-root permissions, terminal and system-info flags, expiry, per-token rate limit, last-used time and IP, revoke and delete.
- Root directories with read / write / upload / download / delete / execute permissions, per-root read and upload limits, and an opt-in for executable files.
- 15 file tools: `list_roots`, `list_files`, `read_file`, `write_file` (atomic, `expected_sha256`), `upload_file`, `download_file` (inline or single-use link), `copy_file`, `move_file`, `delete_file`, `search_files`, `create_directory`, `delete_directory`, `get_file_info`, `get_disk_usage`, `get_file_permissions`.
- Optional restricted terminal: `execute_command`, `get_command_status`, `list_allowed_commands`, plus `get_php_info` and `get_process_info`. Allowlisted commands, no shell, timeouts, output limits, automatic disable when `proc_open` is unavailable.
- Admin panel: Dashboard, Tokens, Roots, Terminal, Security, Logs, System, Account. CSRF tokens, hardened sessions, Argon2id/bcrypt, login lockout, password reset through a `RESET_ADMIN` file.
- 10-step web installer with requirement checks, installer claim, in-process and HTTP endpoint test, lock file and self-removal.
- Security: HTTPS enforcement, Host allowlist (DNS rebinding), Origin checks, IP allowlists, trusted proxies, request size limit, failed-auth rate limit, path traversal and symlink/junction escape protection, denied names, protected gateway directories.
- Storage: SQLite or JSON files with `flock` and atomic rename; audit log with rotation and search.
- Release ZIP builder (`tools/build.php`) and a dependency-free test suite (`tests/run.php`).
