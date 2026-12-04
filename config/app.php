<?php

/**
 * Shipped defaults. Do not edit: settings changed in the admin panel are stored in
 * storage/data and override the "defaults" section below at runtime.
 *
 * config/local.php is created by the installer and holds the storage path,
 * the application key and the installed flag.
 */

return [
    'name' => 'CPanel MCP Gateway',

    // MCP protocol versions this server speaks.
    // "legacy" versions use the initialize handshake; "modern" versions are stateless per-request.
    'protocol' => [
        'legacy' => ['2025-11-25', '2025-06-18', '2025-03-26'],
        'modern' => ['2026-07-28'],
        // Version assumed when a legacy client sends no MCP-Protocol-Version header (spec rule).
        'default_when_absent' => '2025-03-26',
    ],

    // Storage driver: "auto" (SQLite when pdo_sqlite exists, else JSON), "sqlite" or "json".
    'storage_driver' => 'auto',

    'defaults' => [
        // Security
        'force_https' => true,
        'allowed_origins' => [],          // e.g. ["https://claude.ai"]; same-origin is always allowed
        'allowed_hosts' => [],            // Host header allowlist (DNS rebinding protection); filled by installer
        'ip_allowlist' => [],             // CIDR or single IPs for the MCP endpoint; empty = everyone
        'admin_ip_allowlist' => [],       // CIDR or single IPs for the admin panel; empty = everyone
        'trusted_proxies' => [],          // CIDRs whose X-Forwarded-For / X-Forwarded-Proto are trusted
        'rate_limit_per_minute' => 120,   // default per token, a token can override
        'auth_fail_limit_per_minute' => 20, // failed Bearer attempts per IP per minute
        'max_request_bytes' => 16 * 1024 * 1024,
        'allow_url_token' => false,       // allow https://host/mcp/<token> for clients without custom headers
        'admin_session_minutes' => 30,
        'login_max_attempts' => 5,
        'login_lock_minutes' => 15,

        // Filesystem
        'max_read_bytes' => 2 * 1024 * 1024,
        'max_write_bytes' => 5 * 1024 * 1024,
        'max_upload_bytes' => 10 * 1024 * 1024,
        'max_download_bytes' => 10 * 1024 * 1024,
        'max_list_entries' => 1000,
        'max_search_results' => 200,
        'max_search_files_scanned' => 20000,
        'max_files_per_request' => 50,
        'denied_names' => ['.ssh', '.gnupg', '.htpasswd', '.my.cnf', '.pgpass', '.bash_history',
            '.mysql_history', '.cpanel', '.cphorde', '.lastlogin', '.wp-cli', '.git-credentials'],
        'executable_extensions' => ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht',
            'phps', 'cgi', 'pl', 'py', 'sh', 'bash', 'rb', 'asp', 'aspx', 'jsp', 'exe', 'com', 'bat',
            'htaccess', 'htpasswd', 'user.ini', 'shtml', 'svg'],
        'upload_allowed_extensions' => [], // empty = any extension that is not executable

        // Terminal
        'terminal_enabled' => false,
        'terminal_timeout' => 15,          // seconds
        'terminal_max_timeout' => 60,
        'terminal_max_output' => 256 * 1024, // bytes
        'terminal_php_binary' => '',       // empty = auto detect
        'terminal_allowed_commands' => ['php -v', 'php -l', 'php -m', 'pwd', 'whoami', 'ls', 'du', 'df',
            'find', 'grep', 'cat'],

        // Logs
        'audit_max_bytes' => 5 * 1024 * 1024,
        'audit_keep_files' => 5,
        'log_mcp_reads' => true,

        // Panel
        'locale' => 'en',
    ],
];
