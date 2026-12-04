<?php

declare(strict_types=1);

namespace App\Installer;

use App\Admin\AdminAuth;
use App\Admin\Csrf;
use App\Admin\EndpointTester;
use App\Admin\View;
use App\Authorization\Permission;
use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Helpers\Fs;
use App\MCP\Server;

/**
 * Browser installer (no SSH, no CLI). Ten steps; state lives in a PHP session.
 *
 * Protection while not yet installed: the first browser session that opens the installer
 * "claims" it for 2 hours (storage/data/installer.claim). Other visitors are refused.
 * After step 10 the installer is locked (installed flag + storage/data/installed.lock) and
 * the public/installer directory is deleted when the host allows it.
 */
final class Installer
{
    public const STEPS = [
        1 => 'PHP version',
        2 => 'PHP extensions',
        3 => 'PHP functions',
        4 => 'File permissions',
        5 => 'Storage directory',
        6 => 'Administrator',
        7 => 'API token',
        8 => 'Root directory',
        9 => 'Test MCP endpoint',
        10 => 'Finish',
    ];
    private const CLAIM_TTL = 7200;

    private string $base;

    public function __construct(private Request $request)
    {
        $this->base = $request->basePath(1);
    }

    public function handle(): Response
    {
        if (App::isInstalled()) {
            return $this->render('locked', [], 403);
        }
        $this->startSession();
        if (($claim = $this->claim()) !== null) {
            return $this->render('claimed', ['minutes' => $claim], 403);
        }

        $step = max(1, min(10, (int) ($_SESSION['install_step'] ?? 1)));
        $requested = (int) ($this->request->query('step') ?? $step);
        if ($requested >= 1 && $requested <= $step) {
            $view = $requested; // allow going back to completed steps
        } else {
            $view = $step;
        }

        $error = null;
        if ($this->request->method() === 'POST') {
            if (!Csrf::valid($_POST['_csrf'] ?? null)) {
                $error = 'Your session expired. Please submit the form again.';
            } else {
                try {
                    $next = $this->submit($view);
                    if ($next !== null) {
                        $_SESSION['install_step'] = max($step, $next);
                        if ($next === 11) {
                            return $this->render('done', $this->doneData());
                        }
                        return new Response(303, ['Location' => $this->base . '/installer/?step=' . $next]);
                    }
                } catch (\InvalidArgumentException $e) {
                    $error = $e->getMessage();
                }
            }
        }
        return $this->render('step', ['step' => $view, 'maxStep' => $step, 'error' => $error] + $this->stepData($view));
    }

    // ------------------------------------------------------------------ steps

    /** @return array<string,mixed> */
    private function stepData(int $step): array
    {
        $storage = App::config()->storagePath();
        return match ($step) {
            1 => ['checks' => Requirements::php()],
            2 => ['checks' => Requirements::extensions()],
            3 => ['checks' => Requirements::functions()],
            4 => ['checks' => array_merge(Requirements::permissions(App::config()->root(), $storage), Requirements::ini())],
            5 => ['storage' => $storage, 'default' => rtrim(str_replace('\\', '/', App::config()->root()), '/') . '/storage', 'suggestion' => $this->outsideStorageSuggestion(), 'sqlite' => \App\Storage\StoreFactory::sqliteAvailable()],
            6 => ['admin' => AdminAuth::admin()],
            7 => ['token' => $_SESSION['install_token'] ?? null],
            8 => ['suggestions' => $this->pathSuggestions(), 'roots' => App::roots()->all()],
            9 => ['endpoint' => $this->endpointUrl(), 'results' => $_SESSION['install_test'] ?? null],
            10 => ['https' => $this->request->isHttps(), 'host' => $this->request->host()],
            default => [],
        };
    }

    private function submit(int $step): ?int
    {
        switch ($step) {
            case 1:
                if (Requirements::hasFailures(Requirements::php())) {
                    throw new \InvalidArgumentException('Fix the PHP version first.');
                }
                return 2;
            case 2:
                if (Requirements::hasFailures(Requirements::extensions())) {
                    throw new \InvalidArgumentException('Required extensions are missing.');
                }
                return 3;
            case 3:
                if (Requirements::hasFailures(Requirements::functions())) {
                    throw new \InvalidArgumentException('Required functions are disabled.');
                }
                return 4;
            case 4:
                if (Requirements::hasFailures(Requirements::permissions(App::config()->root(), App::config()->storagePath()))) {
                    throw new \InvalidArgumentException('Some directories are not writable.');
                }
                return 5;
            case 5:
                $this->saveStorage(trim((string) ($_POST['storage_path'] ?? '')));
                return 6;
            case 6:
                if (($_POST['password'] ?? '') !== ($_POST['confirm'] ?? '')) {
                    throw new \InvalidArgumentException('Passwords do not match');
                }
                AdminAuth::createAdmin((string) ($_POST['username'] ?? ''), (string) ($_POST['password'] ?? ''));
                return 7;
            case 7:
                if (!empty($_SESSION['install_token'])) {
                    return 8; // already created; never create a second one by refreshing
                }
                $created = App::tokens()->create((string) ($_POST['name'] ?? 'Initial token'), [], !empty($_POST['terminal']), null, 0, true);
                $_SESSION['install_token'] = ['token' => $created['token'], 'id' => $created['record']['id'], 'name' => $created['record']['name']];
                return 7; // stay to show the token once
            case 8:
                $perms = [];
                foreach (Permission::ALL as $p) {
                    $perms[$p] = !empty($_POST['perm'][$p]);
                }
                $root = App::roots()->create([
                    'name' => (string) ($_POST['name'] ?? ''),
                    'path' => (string) ($_POST['path'] ?? ''),
                    'enabled' => true,
                    'permissions' => $perms,
                    'allow_executable_writes' => !empty($_POST['allow_executable_writes']),
                ]);
                if (!empty($_SESSION['install_token']['id'])) {
                    $tok = App::tokens()->find($_SESSION['install_token']['id']);
                    $grants = (array) ($tok['roots'] ?? []);
                    $grants[$root['id']] = array_keys(array_filter($perms));
                    App::tokens()->updatePermissions($_SESSION['install_token']['id'], ['roots' => $grants]);
                }
                return 9;
            case 9:
                if (($_POST['action'] ?? '') === 'test') {
                    $_SESSION['install_test'] = $this->runTests();
                    return 9;
                }
                return 10;
            case 10:
                $this->finish();
                return 11;
        }
        return null;
    }

    private function saveStorage(string $path): void
    {
        $default = rtrim(str_replace('\\', '/', App::config()->root()), '/') . '/storage';
        $path = $path === '' ? $default : rtrim(str_replace('\\', '/', $path), '/');
        if (!str_starts_with($path, '/') && !preg_match('#^[A-Za-z]:/#', $path)) {
            throw new \InvalidArgumentException('Storage path must be absolute');
        }
        foreach (['', '/data', '/logs', '/cache', '/sessions'] as $sub) {
            if (!is_dir($path . $sub) && !@mkdir($path . $sub, 0700, true)) {
                throw new \InvalidArgumentException('Cannot create ' . $path . $sub . ' - create it in File Manager and set permissions to 700/755');
            }
            if (!is_writable($path . $sub)) {
                throw new \InvalidArgumentException($path . $sub . ' is not writable');
            }
            $ht = $path . $sub . '/.htaccess';
            if (!is_file($ht)) {
                @file_put_contents($ht, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
            }
        }
        $cfg = App::config();
        $existingKey = (string) $cfg->get('app_key', '');
        $cfg->writeLocal([
            'storage_path' => $path === $default ? '' : $path,
            'app_key' => $existingKey !== '' ? $existingKey : bin2hex(random_bytes(32)),
            'storage_driver' => 'auto',
            'installed' => false,
        ]);
        App::reset();
        // Move the installer claim to the new storage so it stays valid.
        $this->claim();
    }

    /** @return array{steps:list<array{name:string,ok:bool,detail:string}>,http:?array} */
    private function runTests(): array
    {
        $steps = [];
        $raw = $_SESSION['install_token']['token'] ?? null;
        if ($raw) {
            // In-process test: exercises the complete MCP stack without depending on the network.
            $server = new Server(true);
            $mk = function (string $body) use ($raw): Request {
                return new Request([
                    'REQUEST_METHOD' => 'POST', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost', 'SCRIPT_NAME' => '/mcp.php',
                    'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream',
                    'HTTP_AUTHORIZATION' => 'Bearer ' . $raw, 'HTTP_MCP_PROTOCOL_VERSION' => '2025-06-18',
                ], $body);
            };
            try {
                $r = $server->handle($mk('{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"installer","version":"1"}}}'));
                $steps[] = ['name' => 'initialize (in-process)', 'ok' => $r->status === 200, 'detail' => 'HTTP ' . $r->status];
                $r = $server->handle($mk('{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"list_roots","arguments":{}}}'));
                $roots = $r->jsonBody()['result']['structuredContent']['roots'] ?? [];
                $steps[] = ['name' => 'list_roots with the initial token', 'ok' => $roots !== [], 'detail' => $roots ? 'Roots: ' . implode(', ', array_column($roots, 'name')) : 'No roots granted'];
                $first = $roots[0]['name'] ?? null;
                if ($first !== null) {
                    $r = $server->handle($mk('{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"list_files","arguments":{"root":' . json_encode($first) . '}}}'));
                    $res = $r->jsonBody()['result'] ?? [];
                    $steps[] = ['name' => 'list_files on "' . $first . '"', 'ok' => empty($res['isError']), 'detail' => empty($res['isError']) ? (int) ($res['structuredContent']['count'] ?? 0) . ' entries' : (string) ($res['content'][0]['text'] ?? '')];
                }
            } catch (\Throwable $e) {
                $steps[] = ['name' => 'In-process MCP test', 'ok' => false, 'detail' => 'Error: ' . $e->getMessage()];
            }
        }
        $http = EndpointTester::run($this->endpointUrl(), true);
        return ['steps' => $steps, 'http' => $http];
    }

    private function finish(): void
    {
        $settings = ['allowed_hosts' => $this->request->isLocalDevelopment() ? [] : [$this->request->host()]];
        if (!$this->request->isHttps() && !$this->request->isLocalDevelopment()) {
            // Without SSL yet, enforcing HTTPS would lock the admin out; the System page warns about it.
            $settings['force_https'] = false;
        }
        App::settings()->update($settings);
        Fs::atomicWrite(App::config()->storagePath() . '/data/installed.lock', gmdate('c') . "\n", 0600);
        App::config()->writeLocal(['installed' => true, 'installed_at' => gmdate('c'), 'version' => MCPGW_VERSION]);
        App::audit()->record('install.complete', 'ok', ['ip' => $this->request->ip(), 'version' => MCPGW_VERSION]);
        @unlink(App::config()->root() . '/storage/data/installer.claim');
        @unlink(App::config()->storagePath() . '/data/installer.claim');
        App::reset();
    }

    /** @return array<string,mixed> */
    private function doneData(): array
    {
        $token = $_SESSION['install_token'] ?? null;
        $data = ['endpoint' => $this->endpointUrl(), 'token' => $token, 'https' => $this->request->isHttps() || $this->request->isLocalDevelopment()];
        // Remove the installer files; the lock already prevents re-use if this fails.
        $dir = App::config()->root() . '/public/installer';
        Fs::removeTree($dir);
        $data['installerRemoved'] = !is_dir($dir);
        $_SESSION = [];
        @session_destroy();
        return $data;
    }

    // ------------------------------------------------------------------ helpers

    private function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        $secure = $this->request->isHttps();
        session_name('mcpgw_install');
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Strict']);
        @session_start();
    }

    /** Returns minutes remaining when someone else holds the installer, null when this session may proceed. */
    private function claim(): ?int
    {
        $files = array_unique([App::config()->root() . '/storage/data/installer.claim', App::config()->storagePath() . '/data/installer.claim']);
        $me = hash('sha256', session_id());
        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }
            $data = json_decode((string) @file_get_contents($file), true);
            if (is_array($data) && ($data['session'] ?? '') !== $me && (int) ($data['time'] ?? 0) > time() - self::CLAIM_TTL) {
                return (int) ceil(((int) $data['time'] + self::CLAIM_TTL - time()) / 60);
            }
        }
        foreach ($files as $file) {
            if (is_dir(dirname($file))) {
                @file_put_contents($file, json_encode(['session' => $me, 'time' => time()]), LOCK_EX);
            }
        }
        return null;
    }

    private function render(string $view, array $data, int $status = 200): Response
    {
        $html = View::render('installer/' . $view, $data + ['base' => $this->base, 'steps' => self::STEPS]);
        return new Response($status, View::headers(), $html);
    }

    private function endpointUrl(): string
    {
        $scheme = $this->request->isHttps() ? 'https' : 'http';
        $base = $this->base;
        if (str_ends_with($base, '/public')) {
            $base = substr($base, 0, -7);
        }
        return $scheme . '://' . $this->request->hostWithPort() . $base . '/mcp';
    }

    private function outsideStorageSuggestion(): ?string
    {
        $doc = realpath((string) ($this->request->server('DOCUMENT_ROOT') ?? ''));
        $app = realpath(App::config()->root());
        if ($doc && $app && str_starts_with(str_replace('\\', '/', $app) . '/', rtrim(str_replace('\\', '/', $doc), '/') . '/')) {
            // Package lives inside the web root: propose a folder next to public_html.
            return str_replace('\\', '/', dirname($doc)) . '/mcp-gateway-data';
        }
        return null;
    }

    /** @return list<string> */
    private function pathSuggestions(): array
    {
        $out = [];
        $doc = realpath((string) ($this->request->server('DOCUMENT_ROOT') ?? ''));
        $home = getenv('HOME') ?: ($doc ? dirname($doc) : '');
        if ($home && ($h = realpath($home))) {
            $h = str_replace('\\', '/', $h);
            if (is_dir($h . '/public_html')) {
                $out[] = $h . '/public_html';
            }
            foreach (glob($h . '/domains/*/public_html') ?: [] as $d) {
                $out[] = str_replace('\\', '/', $d);
            }
        }
        if ($doc) {
            $out[] = str_replace('\\', '/', $doc);
        }
        return array_values(array_unique($out));
    }
}
