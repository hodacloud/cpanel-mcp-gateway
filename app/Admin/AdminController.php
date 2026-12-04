<?php

declare(strict_types=1);

namespace App\Admin;

use App\Authentication\TokenManager;
use App\Authorization\Permission;
use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Helpers\Fs;
use App\Helpers\Ip;
use App\Helpers\Lang;
use App\Installer\Requirements;
use App\Security\RequestGuard;
use App\Terminal\BinaryLocator;
use App\Terminal\Capability;
use App\Terminal\CommandPolicy;

/**
 * Admin panel: one controller, "page" query parameter, POST + redirect + GET for all changes.
 */
final class AdminController
{
    private const PAGES = ['dashboard', 'tokens', 'token', 'roots', 'root', 'terminal', 'security', 'logs', 'system', 'account'];

    private string $base;

    public function __construct(private Request $request)
    {
        $this->base = $request->basePath(1);
    }

    public function handle(): Response
    {
        if (!App::isInstalled()) {
            return new Response(302, ['Location' => $this->base . '/installer/']);
        }
        $settings = App::settings()->all();
        Lang::setLocale((string) $settings['locale']);
        $guard = new RequestGuard($settings);
        foreach ([$guard->checkHttps($this->request), $guard->checkHost($this->request), $guard->checkIp($this->request, 'admin_ip_allowlist')] as $reason) {
            if ($reason !== null) {
                if ($reason === 'HTTPS is required' && $this->request->method() === 'GET') {
                    return new Response(302, ['Location' => 'https://' . $this->request->hostWithPort() . ($this->request->server('REQUEST_URI') ?? '/')]);
                }
                return new Response(403, ['Content-Type' => 'text/plain; charset=utf-8'], $reason . "\n");
            }
        }

        AdminAuth::startSession($this->request);
        $page = (string) ($this->request->query('page') ?? 'dashboard');
        $action = (string) ($_POST['action'] ?? '');

        if ($page === 'logout') {
            if ($this->request->method() === 'POST' && Csrf::valid($_POST['_csrf'] ?? null)) {
                AdminAuth::logout();
            }
            return $this->redirect('login');
        }

        if (!AdminAuth::check($this->request)) {
            return $this->login();
        }
        if ($page === 'login') {
            return $this->redirect('dashboard');
        }
        if (!in_array($page, self::PAGES, true)) {
            $page = 'dashboard';
        }

        if ($this->request->method() === 'POST') {
            if (!Csrf::valid($_POST['_csrf'] ?? null)) {
                $this->flash('error', 'Your session expired or the form was submitted twice. Please try again.');
                return $this->redirect($page);
            }
            try {
                return $this->post($page, $action);
            } catch (\InvalidArgumentException $e) {
                $this->flash('error', $e->getMessage());
                return $this->redirect($page, $_GET['id'] ?? null);
            }
        }
        try {
            return $this->page($page);
        } catch (\InvalidArgumentException $e) {
            $this->flash('error', $e->getMessage());
            return $this->redirect($page === 'token' ? 'tokens' : ($page === 'root' ? 'roots' : 'dashboard'));
        }
    }

    // ------------------------------------------------------------------ rendering

    private function page(string $page, array $extra = []): Response
    {
        $data = $extra + $this->{'data' . ucfirst($page)}();
        $flash = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);
        $content = View::render('admin/' . $page, $data + ['base' => $this->base, 'flash' => $flash]);
        $html = View::render('admin/layout', [
            'content' => $content,
            'page' => $page,
            'base' => $this->base,
            'flash' => $flash,
            'title' => __('nav.' . ($page === 'token' ? 'tokens' : ($page === 'root' ? 'roots' : $page))),
        ]);
        return new Response(200, View::headers(), $html);
    }

    private function login(): Response
    {
        $error = null;
        // Password recovery without SSH: whoever can create storage/data/RESET_ADMIN in File Manager owns the account.
        $resetFile = App::config()->storagePath() . '/data/RESET_ADMIN';
        if (is_file($resetFile)) {
            if ($this->request->method() === 'POST' && ($_POST['action'] ?? '') === 'reset') {
                if (!Csrf::valid($_POST['_csrf'] ?? null)) {
                    $error = 'Session expired, please try again.';
                } elseif (($_POST['password'] ?? '') !== ($_POST['confirm'] ?? '')) {
                    $error = 'Passwords do not match';
                } else {
                    try {
                        AdminAuth::createAdmin((string) ($_POST['username'] ?? ''), (string) ($_POST['password'] ?? ''));
                        @unlink($resetFile);
                        App::audit()->record('admin.password_reset', 'ok', ['ip' => $this->request->ip((array) App::settings()->get('trusted_proxies'))]);
                        $this->flash('success', 'Administrator reset. Log in with the new password.');
                        return $this->redirect('login');
                    } catch (\InvalidArgumentException $e) {
                        $error = $e->getMessage();
                    }
                }
            }
            $html = View::render('admin/reset', ['base' => $this->base, 'error' => $error]);
            return new Response(200, View::headers(), $html);
        }
        if ($this->request->method() === 'POST' && ($_POST['action'] ?? '') === 'login') {
            if (!Csrf::valid($_POST['_csrf'] ?? null)) {
                $error = 'Session expired, please try again.';
            } else {
                $error = AdminAuth::attempt($this->request, (string) ($_POST['username'] ?? ''), (string) ($_POST['password'] ?? ''));
                if ($error === null) {
                    return $this->redirect('dashboard');
                }
            }
        }
        $flash = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);
        $html = View::render('admin/login', ['base' => $this->base, 'error' => $error, 'flash' => $flash]);
        return new Response($error ? 401 : 200, View::headers(), $html);
    }

    private function redirect(string $page, mixed $id = null): Response
    {
        $url = $this->base . '/admin/?page=' . rawurlencode($page) . ($id !== null && $id !== '' ? '&id=' . rawurlencode((string) $id) : '');
        return new Response(303, ['Location' => $url]);
    }

    private function flash(string $type, string $message): void
    {
        $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
    }

    // ------------------------------------------------------------------ page data

    /** @return array<string,mixed> */
    private function dataDashboard(): array
    {
        $tokens = App::tokens()->all();
        $active = array_filter($tokens, static fn ($t) => TokenManager::status($t) === 'active');
        $requests = array_sum(array_map(static fn ($t) => (int) ($t['use_count'] ?? 0), $tokens));
        $exts = [];
        foreach (['json', 'mbstring', 'fileinfo', 'openssl', 'pdo_sqlite', 'curl'] as $e) {
            $exts[$e] = extension_loaded($e);
        }
        $storageUsage = Fs::dirUsage(App::config()->storagePath(), 20000);
        $roots = App::roots()->all();
        $rootUsage = [];
        foreach ($roots as $r) {
            $free = @disk_free_space((string) $r['path']);
            $rootUsage[] = ['name' => $r['name'], 'enabled' => $r['enabled'], 'free' => $free === false ? null : $free];
        }
        return [
            'tokensTotal' => count($tokens),
            'tokensActive' => count($active),
            'requests' => $requests,
            'roots' => count($roots),
            'rootUsage' => $rootUsage,
            'exts' => $exts,
            'terminalAvailable' => Capability::available(),
            'terminalEnabled' => (bool) App::settings()->get('terminal_enabled'),
            'recent' => App::audit()->search([], 12),
            'storageUsage' => $storageUsage,
            'driver' => App::store()->driver(),
            'endpoint' => $this->endpointUrl(),
            'protocols' => array_merge((array) App::config()->get('protocol')['modern'], (array) App::config()->get('protocol')['legacy']),
        ];
    }

    /** @return array<string,mixed> */
    private function dataTokens(): array
    {
        $new = $_SESSION['new_token'] ?? null;
        unset($_SESSION['new_token']);
        $tokens = App::tokens()->all();
        uasort($tokens, static fn ($a, $b) => ($b['created_at'] ?? 0) <=> ($a['created_at'] ?? 0));
        return ['tokens' => $tokens, 'roots' => App::roots()->all(), 'newToken' => $new, 'endpoint' => $this->endpointUrl(), 'allowUrlToken' => (bool) App::settings()->get('allow_url_token')];
    }

    /** @return array<string,mixed> */
    private function dataToken(): array
    {
        $token = App::tokens()->find((string) ($_GET['id'] ?? ''));
        if ($token === null) {
            throw new \InvalidArgumentException('Token not found');
        }
        return ['token' => $token, 'roots' => App::roots()->all()];
    }

    /** @return array<string,mixed> */
    private function dataRoots(): array
    {
        $roots = App::roots()->all();
        $tests = [];
        foreach ($roots as $id => $r) {
            $tests[$id] = App::roots()->test($r);
        }
        return ['roots' => $roots, 'tests' => $tests, 'suggestions' => $this->pathSuggestions(), 'editing' => null];
    }

    /** @return array<string,mixed> */
    private function dataRoot(): array
    {
        $root = App::roots()->find((string) ($_GET['id'] ?? ''));
        if ($root === null) {
            throw new \InvalidArgumentException('Root not found');
        }
        return ['root' => $root, 'suggestions' => $this->pathSuggestions()];
    }

    /** @return array<string,mixed> */
    private function dataTerminal(): array
    {
        $s = App::settings()->all();
        $bins = [];
        foreach (CommandPolicy::KNOWN as $key => $help) {
            $program = explode(' ', $key)[0];
            $bins[$key] = ['help' => $help, 'available' => BinaryLocator::find($program, (string) $s['terminal_php_binary']) !== null, 'allowed' => in_array($key, (array) $s['terminal_allowed_commands'], true)];
        }
        return [
            's' => $s,
            'capability' => Capability::report(),
            'missing' => Capability::missing(),
            'disabled' => Capability::disabledFunctions(),
            'commands' => $bins,
            'phpBinary' => BinaryLocator::find('php', (string) $s['terminal_php_binary']),
        ];
    }

    /** @return array<string,mixed> */
    private function dataSecurity(): array
    {
        return ['s' => App::settings()->all(), 'logins' => App::audit()->search(['action' => 'admin.login'], 50), 'clientIp' => $this->request->ip((array) App::settings()->get('trusted_proxies'))];
    }

    /** @return array<string,mixed> */
    private function dataLogs(): array
    {
        $filters = [];
        foreach (['q', 'token', 'ip', 'action', 'status'] as $k) {
            $v = trim((string) ($_GET[$k] ?? ''));
            if ($v !== '') {
                $filters[$k] = mb_substr($v, 0, 200);
            }
        }
        return ['filters' => $filters, 'entries' => App::audit()->search($filters, 300), 'tokens' => App::tokens()->all(), 'stats' => App::audit()->stats()];
    }

    /** @return array<string,mixed> */
    private function dataSystem(): array
    {
        $test = $_SESSION['endpoint_test'] ?? null;
        unset($_SESSION['endpoint_test']);
        $storage = App::config()->storagePath();
        $insideWebroot = false;
        $docRoot = realpath((string) ($this->request->server('DOCUMENT_ROOT') ?? ''));
        $storReal = realpath($storage);
        if ($docRoot && $storReal && str_starts_with(str_replace('\\', '/', $storReal) . '/', rtrim(str_replace('\\', '/', $docRoot), '/') . '/')) {
            $insideWebroot = true;
        }
        return [
            'version' => MCPGW_VERSION,
            'checks' => array_merge(Requirements::php(), Requirements::extensions(), Requirements::functions(), Requirements::ini(), Requirements::permissions(App::config()->root(), $storage)),
            'driver' => App::store()->driver(),
            'storageUsage' => Fs::dirUsage($storage, 50000),
            'storageInsideWebroot' => $insideWebroot,
            'installerPresent' => is_dir(App::config()->root() . '/public/installer'),
            'endpoint' => $this->endpointUrl(),
            'test' => $test,
            'auditStats' => App::audit()->stats(),
        ];
    }

    /** @return array<string,mixed> */
    private function dataAccount(): array
    {
        return ['admin' => AdminAuth::admin()];
    }

    // ------------------------------------------------------------------ actions

    private function post(string $page, string $action): Response
    {
        switch ($page . ':' . $action) {
            case 'tokens:create':
                $roots = $this->rootGrantsFromPost();
                $expires = $this->parseDate((string) ($_POST['expires_at'] ?? ''));
                $created = App::tokens()->create((string) ($_POST['name'] ?? ''), $roots, !empty($_POST['terminal']), $expires, (int) ($_POST['rate_limit'] ?? 0), !empty($_POST['system_info']));
                $_SESSION['new_token'] = ['token' => $created['token'], 'name' => $created['record']['name']];
                App::audit()->record('admin.token.create', 'ok', ['token_id' => $created['record']['id'], 'name' => $created['record']['name']]);
                return $this->redirect('tokens');

            case 'token:update':
                $id = (string) ($_GET['id'] ?? '');
                App::tokens()->updatePermissions($id, [
                    'name' => (string) ($_POST['name'] ?? ''),
                    'roots' => $this->rootGrantsFromPost(),
                    'terminal' => !empty($_POST['terminal']),
                    'system_info' => !empty($_POST['system_info']),
                    'expires_at' => $this->parseDate((string) ($_POST['expires_at'] ?? ''), true),
                    'rate_limit' => (int) ($_POST['rate_limit'] ?? 0),
                ]);
                App::audit()->record('admin.token.update', 'ok', ['token_id' => $id]);
                $this->flash('success', 'Token updated');
                return $this->redirect('token', $id);

            case 'tokens:revoke':
                $id = (string) ($_POST['id'] ?? '');
                App::tokens()->revoke($id);
                App::audit()->record('admin.token.revoke', 'ok', ['token_id' => $id]);
                $this->flash('success', 'Token revoked. Clients using it are rejected immediately.');
                return $this->redirect('tokens');

            case 'tokens:delete':
                $id = (string) ($_POST['id'] ?? '');
                App::tokens()->delete($id);
                App::audit()->record('admin.token.delete', 'ok', ['token_id' => $id]);
                $this->flash('success', 'Token deleted');
                return $this->redirect('tokens');

            case 'roots:create':
                $root = App::roots()->create($this->rootFromPost());
                App::audit()->record('admin.root.create', 'ok', ['root' => $root['name']]);
                $this->flash('success', 'Root "' . $root['name'] . '" added. Grant it to tokens on the API Tokens page.');
                return $this->redirect('roots');

            case 'root:update':
                $id = (string) ($_GET['id'] ?? '');
                $root = App::roots()->update($id, $this->rootFromPost());
                App::audit()->record('admin.root.update', 'ok', ['root' => $root['name']]);
                $this->flash('success', 'Root updated');
                return $this->redirect('roots');

            case 'roots:delete':
                $id = (string) ($_POST['id'] ?? '');
                $root = App::roots()->find($id);
                App::roots()->delete($id);
                App::tokens()->forgetRoot($id);
                App::audit()->record('admin.root.delete', 'ok', ['root' => $root['name'] ?? $id]);
                $this->flash('success', 'Root removed (files on disk are untouched)');
                return $this->redirect('roots');

            case 'terminal:save':
                $allowed = array_values(array_intersect(array_keys(CommandPolicy::KNOWN), (array) ($_POST['commands'] ?? [])));
                $bin = trim((string) ($_POST['php_binary'] ?? ''));
                if ($bin !== '' && (!str_starts_with($bin, '/') || !preg_match('#^/[A-Za-z0-9_./-]+$#', $bin))) {
                    throw new \InvalidArgumentException('PHP binary must be an absolute path like /usr/local/bin/php');
                }
                $enable = !empty($_POST['terminal_enabled']);
                if ($enable && !Capability::available()) {
                    $enable = false;
                    $this->flash('error', 'Your host disables ' . implode(', ', Capability::missing()) . '; the Terminal cannot be enabled.');
                }
                $max = max(1, min(300, (int) ($_POST['terminal_max_timeout'] ?? 60)));
                App::settings()->update([
                    'terminal_enabled' => $enable,
                    'terminal_timeout' => max(1, min($max, (int) ($_POST['terminal_timeout'] ?? 15))),
                    'terminal_max_timeout' => $max,
                    'terminal_max_output' => max(1024, min(5 * 1048576, (int) ((float) ($_POST['terminal_max_output_kb'] ?? 256) * 1024))),
                    'terminal_php_binary' => $bin,
                    'terminal_allowed_commands' => $allowed,
                ]);
                BinaryLocator::reset();
                App::audit()->record('admin.settings.terminal', 'ok', ['enabled' => $enable, 'commands' => implode(',', $allowed)]);
                $this->flash('success', 'Terminal settings saved');
                return $this->redirect('terminal');

            case 'security:save':
                $changes = [
                    'force_https' => !empty($_POST['force_https']),
                    'allow_url_token' => !empty($_POST['allow_url_token']),
                    'allowed_hosts' => $this->lines('allowed_hosts', fn ($v) => (bool) preg_match('/^(\*\.)?[a-z0-9.-]+(:\d+)?$/i', $v)),
                    'allowed_origins' => $this->lines('allowed_origins', fn ($v) => (bool) preg_match('#^https?://[a-z0-9.-]+(:\d+)?$#i', $v)),
                    'ip_allowlist' => $this->lines('ip_allowlist', [Ip::class, 'isValidRule']),
                    'admin_ip_allowlist' => $this->lines('admin_ip_allowlist', [Ip::class, 'isValidRule']),
                    'trusted_proxies' => $this->lines('trusted_proxies', [Ip::class, 'isValidRule']),
                    'rate_limit_per_minute' => max(1, min(100000, (int) ($_POST['rate_limit_per_minute'] ?? 120))),
                    'auth_fail_limit_per_minute' => max(1, min(10000, (int) ($_POST['auth_fail_limit_per_minute'] ?? 20))),
                    'max_request_bytes' => max(65536, (int) ((float) ($_POST['max_request_mb'] ?? 16) * 1048576)),
                    'admin_session_minutes' => max(5, min(720, (int) ($_POST['admin_session_minutes'] ?? 30))),
                    'login_max_attempts' => max(1, min(100, (int) ($_POST['login_max_attempts'] ?? 5))),
                    'login_lock_minutes' => max(1, min(1440, (int) ($_POST['login_lock_minutes'] ?? 15))),
                    'max_read_bytes' => max(1024, (int) ((float) ($_POST['max_read_mb'] ?? 2) * 1048576)),
                    'max_write_bytes' => max(1024, (int) ((float) ($_POST['max_write_mb'] ?? 5) * 1048576)),
                    'max_upload_bytes' => max(1024, (int) ((float) ($_POST['max_upload_mb'] ?? 10) * 1048576)),
                    'max_download_bytes' => max(1024, (int) ((float) ($_POST['max_download_mb'] ?? 10) * 1048576)),
                    'denied_names' => $this->lines('denied_names', fn ($v) => !str_contains($v, '/')),
                    'executable_extensions' => array_map('strtolower', $this->lines('executable_extensions', fn ($v) => (bool) preg_match('/^[a-z0-9.]{1,20}$/i', $v))),
                    'upload_allowed_extensions' => array_map('strtolower', $this->lines('upload_allowed_extensions', fn ($v) => (bool) preg_match('/^[a-z0-9]{1,20}$/i', $v))),
                    'log_mcp_reads' => !empty($_POST['log_mcp_reads']),
                ];
                $ip = $this->request->ip((array) App::settings()->get('trusted_proxies'));
                if ($changes['admin_ip_allowlist'] !== [] && !Ip::matchesAny($ip, $changes['admin_ip_allowlist'])) {
                    throw new \InvalidArgumentException('Your current IP (' . $ip . ') is not in the admin IP allowlist; saving would lock you out.');
                }
                if ($changes['allowed_hosts'] !== [] && !in_array($this->request->host(), array_map('strtolower', $changes['allowed_hosts']), true) && !$this->request->isLocalDevelopment()) {
                    $changes['allowed_hosts'][] = $this->request->host();
                    $this->flash('info', 'The current host (' . $this->request->host() . ') was added to the allowed hosts so the panel keeps working.');
                }
                App::settings()->update($changes);
                App::audit()->record('admin.settings.security', 'ok', []);
                $this->flash('success', 'Security settings saved');
                return $this->redirect('security');

            case 'logs:clear':
                App::audit()->clear();
                App::audit()->record('admin.logs.clear', 'ok', ['ip' => $this->request->ip()]);
                $this->flash('success', 'Audit log cleared');
                return $this->redirect('logs');

            case 'system:test':
                $_SESSION['endpoint_test'] = EndpointTester::run($this->endpointUrl());
                return $this->redirect('system');

            case 'system:delete_installer':
                $dir = App::config()->root() . '/public/installer';
                Fs::removeTree($dir);
                $this->flash(is_dir($dir) ? 'error' : 'success', is_dir($dir) ? 'Could not delete public/installer; delete it in File Manager.' : 'Installer files deleted');
                return $this->redirect('system');

            case 'account:password':
                $err = AdminAuth::changePassword((string) ($_POST['current'] ?? ''), (string) ($_POST['new'] ?? ''));
                if ($err === null && ($_POST['new'] ?? '') !== ($_POST['confirm'] ?? '')) {
                    $err = 'Passwords do not match';
                }
                $this->flash($err ? 'error' : 'success', $err ?? 'Password changed');
                App::audit()->record('admin.password', $err ? 'failed' : 'ok', []);
                return $this->redirect('account');
        }
        $this->flash('error', 'Unknown action');
        return $this->redirect($page);
    }

    /** @return array<string,list<string>> */
    private function rootGrantsFromPost(): array
    {
        $grants = [];
        foreach ((array) ($_POST['grant'] ?? []) as $rootId => $perms) {
            if (App::roots()->find((string) $rootId) !== null) {
                $grants[(string) $rootId] = Permission::normalize(array_keys((array) $perms));
            }
        }
        return $grants;
    }

    /** @return array<string,mixed> */
    private function rootFromPost(): array
    {
        $perms = [];
        foreach (Permission::ALL as $p) {
            $perms[$p] = !empty($_POST['perm'][$p]);
        }
        return [
            'name' => (string) ($_POST['name'] ?? ''),
            'path' => (string) ($_POST['path'] ?? ''),
            'enabled' => !empty($_POST['enabled']),
            'permissions' => $perms,
            'max_upload_bytes' => (int) round((float) ($_POST['max_upload_mb'] ?? 0) * 1048576),
            'max_read_bytes' => (int) round((float) ($_POST['max_read_mb'] ?? 0) * 1048576),
            'allow_executable_writes' => !empty($_POST['allow_executable_writes']),
        ];
    }

    private function parseDate(string $value, bool $allowPast = false): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $ts = strtotime($value . (strlen($value) === 10 ? ' 23:59:59' : ''));
        if ($ts === false) {
            throw new \InvalidArgumentException('Invalid expiration date');
        }
        if (!$allowPast && $ts <= time()) {
            throw new \InvalidArgumentException('Expiration must be in the future');
        }
        return $ts;
    }

    /** @return list<string> */
    private function lines(string $field, callable $valid): array
    {
        $out = [];
        foreach (preg_split('/[\r\n,]+/', (string) ($_POST[$field] ?? '')) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!$valid($line)) {
                throw new \InvalidArgumentException('Invalid value in ' . str_replace('_', ' ', $field) . ': ' . $line);
            }
            $out[] = $line;
        }
        return array_values(array_unique($out));
    }

    /** @return list<string> */
    private function pathSuggestions(): array
    {
        $s = [];
        $doc = realpath((string) ($this->request->server('DOCUMENT_ROOT') ?? ''));
        if ($doc) {
            $s[] = str_replace('\\', '/', $doc);
        }
        $home = getenv('HOME') ?: ($doc ? dirname($doc) : '');
        if ($home && is_dir($home)) {
            $home = str_replace('\\', '/', (string) realpath($home));
            foreach (['public_html', 'domains', 'projects', 'backups', 'logs'] as $d) {
                if (is_dir($home . '/' . $d)) {
                    $s[] = $home . '/' . $d;
                }
            }
            foreach (glob($home . '/domains/*/public_html') ?: [] as $d) {
                $s[] = str_replace('\\', '/', $d);
            }
        }
        return array_values(array_unique($s));
    }

    public function endpointUrl(): string
    {
        $proxies = (array) App::settings()->get('trusted_proxies');
        $scheme = $this->request->isHttps($proxies) ? 'https' : 'http';
        $base = $this->base;
        // When the package sits inside a web root, /x/public is reachable as /x thanks to the root .htaccess.
        if (str_ends_with($base, '/public')) {
            $base = substr($base, 0, -7);
        }
        return $scheme . '://' . $this->request->hostWithPort() . $base . '/mcp';
    }
}
