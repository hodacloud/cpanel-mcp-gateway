<?php

declare(strict_types=1);

namespace App\Admin;

use App\Core\App;
use App\Core\Request;
use App\Security\RateLimiter;

/**
 * Administrator account and secure PHP session handling for the admin panel.
 * (The MCP endpoint itself never uses PHP sessions.)
 */
final class AdminAuth
{
    private const COLLECTION = 'admin';

    public static function hashPassword(string $password): string
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        return password_hash($password, $algo);
    }

    public static function validatePassword(string $password): ?string
    {
        if (strlen($password) < 12) {
            return 'Password must be at least 12 characters';
        }
        if (strlen($password) > 256) {
            return 'Password is too long';
        }
        if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/[0-9\W_]/', $password)) {
            return 'Use letters and at least one digit or symbol';
        }
        return null;
    }

    public static function createAdmin(string $username, string $password): void
    {
        $username = trim($username);
        if (!preg_match('/^[A-Za-z0-9_.@-]{3,64}$/', $username)) {
            throw new \InvalidArgumentException('Username must be 3-64 characters: letters, digits, _ . @ -');
        }
        if (($err = self::validatePassword($password)) !== null) {
            throw new \InvalidArgumentException($err);
        }
        App::store()->put(self::COLLECTION, 'main', [
            'username' => $username,
            'password_hash' => self::hashPassword($password),
            'created_at' => time(),
            'password_changed_at' => time(),
            'last_login_at' => null,
            'last_login_ip' => null,
        ]);
    }

    /** @return array<string,mixed>|null */
    public static function admin(): ?array
    {
        return App::store()->get(self::COLLECTION, 'main');
    }

    public static function startSession(Request $request): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $settings = App::settings()->all();
        $dir = App::config()->storagePath() . '/sessions';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            session_save_path($dir);
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.sid_length', '48');
        ini_set('session.sid_bits_per_character', '6');
        ini_set('session.gc_maxlifetime', (string) (max(5, (int) $settings['admin_session_minutes']) * 60));
        $secure = $request->isHttps((array) $settings['trusted_proxies']);
        session_name($secure ? '__Host-mcpgw_admin' : 'mcpgw_admin');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/', // "__Host-" cookies require path=/ and Secure
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        @session_start();
    }

    public static function attempt(Request $request, string $username, string $password): ?string
    {
        $settings = App::settings()->all();
        $ip = $request->ip((array) $settings['trusted_proxies']);
        $limiter = new RateLimiter(App::config()->storagePath() . '/cache/ratelimit');
        $window = max(1, (int) $settings['login_lock_minutes']) * 60;
        $max = max(1, (int) $settings['login_max_attempts']);
        if ($limiter->peek('login:' . $ip, $window) >= $max) {
            App::audit()->record('admin.login', 'locked', ['ip' => $ip, 'username' => mb_substr($username, 0, 64)]);
            return 'Too many failed attempts. Try again in ' . (int) $settings['login_lock_minutes'] . ' minutes.';
        }
        $admin = self::admin();
        // Always run password_verify so response time does not reveal whether the username exists.
        $hash = $admin['password_hash'] ?? '$2y$10$YUQ2SaYegVW6l0TvM5pQduIPH5krqnLNgLQ85Y/4wy/dwBDwU0t5W';
        $ok = password_verify($password, $hash) && $admin !== null && hash_equals((string) $admin['username'], $username);
        if (!$ok) {
            $limiter->hit('login:' . $ip, PHP_INT_MAX, $window);
            App::audit()->record('admin.login', 'failed', ['ip' => $ip, 'username' => mb_substr($username, 0, 64)]);
            return 'Invalid username or password';
        }
        if (password_needs_rehash($hash, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT)) {
            App::store()->update(self::COLLECTION, static function (array $items) use ($password): array {
                $items['main']['password_hash'] = self::hashPassword($password);
                return $items;
            });
        }
        session_regenerate_id(true);
        $_SESSION = [
            'admin' => true,
            'login_at' => time(),
            'last_seen' => time(),
            'ua' => hash('sha256', (string) $request->header('user-agent')),
            'csrf' => bin2hex(random_bytes(32)),
        ];
        App::store()->update(self::COLLECTION, static function (array $items) use ($ip): array {
            $items['main']['last_login_at'] = time();
            $items['main']['last_login_ip'] = $ip;
            return $items;
        });
        App::audit()->record('admin.login', 'ok', ['ip' => $ip, 'username' => $username]);
        return null;
    }

    public static function check(Request $request): bool
    {
        if (empty($_SESSION['admin'])) {
            return false;
        }
        $idle = max(5, (int) App::settings()->get('admin_session_minutes')) * 60;
        if (time() - (int) ($_SESSION['last_seen'] ?? 0) > $idle
            || !hash_equals((string) ($_SESSION['ua'] ?? ''), hash('sha256', (string) $request->header('user-agent')))) {
            self::logout();
            return false;
        }
        $_SESSION['last_seen'] = time();
        return true;
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Strict']);
            session_destroy();
        }
    }

    public static function changePassword(string $current, string $new): ?string
    {
        $admin = self::admin();
        if ($admin === null || !password_verify($current, (string) $admin['password_hash'])) {
            return 'Current password is incorrect';
        }
        if (($err = self::validatePassword($new)) !== null) {
            return $err;
        }
        App::store()->update(self::COLLECTION, static function (array $items) use ($new): array {
            $items['main']['password_hash'] = self::hashPassword($new);
            $items['main']['password_changed_at'] = time();
            return $items;
        });
        session_regenerate_id(true);
        return null;
    }
}
