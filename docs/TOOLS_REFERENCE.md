# Tools reference

All paths are **relative to a root** and use `/` as separator. `""` or `/` means the root itself. Absolute paths, `..`, NUL bytes, backslashes and drive letters are refused.

Every tool result has a text part and, for protocol `2025-06-18` and later, `structuredContent` with the same data. Errors are returned as tool results with `isError: true` and a short message; they never include absolute server paths.

A tool is only listed in `tools/list` when the token can actually use it: for example a read-only token does not see `write_file`, and the terminal tools are hidden when the terminal is off, the token has no terminal access, or the host disables `proc_open`.

## Permissions

The effective permission on a root is **root permissions ∩ token permissions**.

| Permission | Allows |
|---|---|
| `read` | `list_files`, `read_file`, `search_files`, `get_file_info`, `get_disk_usage`, `get_file_permissions` |
| `write` | `write_file`, `create_directory`, `copy_file`, `move_file` |
| `upload` | `upload_file` |
| `download` | `download_file` |
| `delete` | `delete_file`, `delete_directory` |
| `execute` | terminal tools in this root (the token also needs **terminal access**) |

`get_php_info` and `get_process_info` need the token's **system info** flag (on by default).

## Limits

Configured in **Security** (global) and **Roots** (per root, 0 = global default).

| Setting | Default |
|---|---|
| `max_read_bytes` | 2 MiB per `read_file` call (use `offset`/`length` for larger files) |
| `max_write_bytes` | 5 MiB |
| `max_upload_bytes` | 10 MiB |
| `max_download_bytes` | 10 MiB |
| `max_list_entries` | 1000 |
| `max_search_results` / `max_search_files_scanned` | 200 / 20000 |
| `max_request_bytes` | 16 MiB per HTTP request |

Base64 adds about 33 %, so uploading a 10 MiB file needs a request of about 13.4 MiB. PHP's own `post_max_size` and `memory_limit` also apply; the System page shows them.

---

## list_roots

No arguments. Returns each root this token can use: `name`, `permissions`, limits. Call it first.

## list_files `read`

| Argument | Type | Default | |
|---|---|---|---|
| `root` | string | required | Root name |
| `path` | string | `""` | Directory |
| `recursive` | boolean | false | |
| `max_depth` | integer 1-10 | 3 | Only with `recursive` |
| `include_hidden` | boolean | true | Dotfiles (denied names such as `.ssh` are never shown) |

Result: `entries[]` (`name`, `path`, `type` = `file` / `directory` / `symlink` / `other`, `size`, `modified` in UTC, `permissions`), `count`, `truncated`. Symbolic links are listed but not followed.

## read_file `read`

| Argument | Type | Default |
|---|---|---|
| `root`, `path` | string | required |
| `offset` | integer ≥ 0 | 0 |
| `length` | integer ≥ 1 | read limit |
| `encoding` | `auto` / `text` / `base64` | `auto` (text if valid UTF-8, else base64) |

Result: metadata (`size`, `offset`, `bytes_returned`, `truncated`, `encoding`, `mime_type`) and the content. Use `get_file_info` for the SHA-256 needed by `expected_sha256`.

## write_file `write`

| Argument | Type | Default | |
|---|---|---|---|
| `root`, `path`, `content` | string | required | |
| `encoding` | `text` / `base64` | `text` | |
| `mode` | `overwrite` / `create` / `append` | `overwrite` | `create` fails if the file exists |
| `create_dirs` | boolean | false | Create missing parent directories |
| `expected_sha256` | string | – | Write only if the current file has this hash; `""` means "must not exist" |

Writes go to a temporary file in the same directory and are renamed into place, so readers never see half-written files. The existing file mode is preserved. The executable-file policy described under `upload_file` applies.

## upload_file `upload`

| Argument | Type | Default |
|---|---|---|
| `root`, `path`, `content_base64` | string | required |
| `overwrite` | boolean | false |
| `create_dirs` | boolean | false |

Checks: upload size limit (before and after decoding), extension allowlist (if set in Security), and the executable-file policy: every extension in the name is checked (`shell.php.jpg` is refused) and the content is sniffed for PHP tags, ELF binaries and `#!` scripts. The result reports the detected `mime_type` and `sha256`.

## download_file `download`

| Argument | Type | Default |
|---|---|---|
| `root`, `path` | string | required |
| `mode` | `inline` / `link` | `inline` |

`inline` returns an embedded resource (`blob`, base64) plus metadata. `link` returns `https://host/download.php?id=...`, valid for one download within 5 minutes.

## copy_file / move_file `write`

| Argument | Type | Default |
|---|---|---|
| `root`, `source`, `destination` | string | required |
| `destination_root` | string | same as `root` |
| `overwrite` | boolean | false |
| `create_dirs` | boolean | false |

Directories are copied recursively; symbolic links inside them are skipped. Cross-root moves need `write` on both roots. A directory cannot be copied or moved into itself.

## delete_file `delete`

`root`, `path`. Deletes one file or symbolic link (never the link target). Use `delete_directory` for directories.

## search_files `read`

| Argument | Type | Default |
|---|---|---|
| `root` | string | required |
| `path` | string | `""` |
| `name_pattern` | glob (`*`, `?`, `[abc]`) | – |
| `contains` | string | – |
| `case_sensitive` | boolean | false |
| `max_results` | integer 1-1000 | 100 |

At least one of `name_pattern` / `contains` is needed. Content search skips binary files and files above the read limit and returns the first matching line numbers. Result: `results[]`, `count`, `files_scanned`, `truncated`.

## create_directory `write`

`root`, `path`, `recursive` (default true).

## delete_directory `delete`

`root`, `path`, `recursive` (default false: the directory must be empty). Refused for the root itself, any directory that contains a root, the home directory and the gateway's directories.

## get_file_info `read`

`root`, `path`. Type, size, created/modified/accessed times, MIME type, SHA-256 (files up to 64 MiB), permissions, readable/writable flags.

## get_disk_usage `read`

`root`, `path` (default root). Bytes, files and directories below the path (the scan stops after a fixed number of entries and reports `truncated`), plus free/total space when `disk_free_space` is allowed.

## get_file_permissions `read`

`root`, `path`. Octal (`0644`) and symbolic (`-rw-r--r--`) mode, owner and group (names when `posix` is available), and the token's effective permissions on the root. There is no tool to change permissions.

---

## Terminal tools

The terminal is **off by default**. To use it: Admin → **Terminal** → enable; give a root the `execute` permission; give the token **terminal access** and `execute` on that root.

### list_allowed_commands

Shows each allowed command, whether the binary was found on the host, and the options it accepts.

### execute_command

| Argument | Type | |
|---|---|---|
| `root` | string | Root with `execute` |
| `command` | string | e.g. `ls -la`, `grep -rn TODO src`, `php -l index.php` |
| `cwd` | string | Working directory relative to the root |
| `timeout` | integer | Seconds, capped by the admin maximum |

Default allowlist:

| Command | Accepted options |
|---|---|
| `php -v`, `php -m` | none |
| `php -l FILE` | lints a file without running it |
| `pwd`, `whoami` | none |
| `ls` | `-l -a -A -h -t -S -r -1 -F -R -d -i` and paths |
| `du` | `-s -h -a -c -k -m --max-depth=N` (0-5) |
| `df` | `-h -k -m -T -i` |
| `find` | `-name -iname -type -maxdepth -mindepth -mtime -mmin -size -newer -empty -print` (no `-exec`, `-delete`) |
| `grep` | `-r -n -i -l -L -c -w -x -v -F -E -H -h -s -I -m -A -B -C -e --include --exclude --exclude-dir` |
| `cat` | `-n` |

Rules: no shell, so pipes, redirects, `;`, `&&`, wildcards, variables and backticks do not work. Every path argument must stay inside the root. Output is cut at the output limit, and absolute root paths in the output are replaced by `<rootname>`.

Result: `job_id`, `command`, `argv`, `root`, `cwd`, `status` (`completed` / `timeout` / `failed`), `exit_code`, `duration_ms`, `truncated`, `stdout`, `stderr`.

### get_command_status

`job_id`. Returns the stored result of an earlier `execute_command` by the same token. Commands run synchronously (shared hosting does not allow background processes to outlive the request), so a job is always finished.

### get_php_info

PHP version and SAPI, loaded extensions, `memory_limit`, `max_execution_time`, `upload_max_filesize`, `post_max_size`, disabled functions, `open_basedir` set or not. Does not run any process.

### get_process_info

The PHP worker serving the request: user, PID, memory usage and peak, limits, load average when available. Other processes cannot be listed on shared hosting.
