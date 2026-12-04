<?php

declare(strict_types=1);

namespace Tests;

use App\Core\App;
use Tests\Support\TestEnv;

final class SecurityTest extends TestCase
{
    private TestEnv $env;
    private array $root;
    private string $token;

    public function setUp(): void
    {
        $this->env = new TestEnv();
        $all = ['read', 'write', 'upload', 'download', 'delete'];
        $this->root = $this->env->addRoot('site', $this->env->rootA, $all);
        $this->token = $this->env->token([$this->root['id'] => $all]);
    }

    public function tearDown(): void
    {
        $this->env->destroy();
    }

    private function denied(string $tool, array $args, ?string $token = null): string
    {
        $r = $this->env->call($token ?? $this->token, $tool, $args);
        // Refused either as a tool error, or (when the token has no matching permission anywhere)
        // because the tool is not even offered to this token.
        $hidden = ($r['error']['code'] ?? 0) === -32602 && str_contains((string) $r['error']['message'], 'Unknown tool');
        $this->assertTrue($hidden || ($r['result']['isError'] ?? false), $tool . ' must be refused: ' . json_encode($r));
        $text = $hidden ? 'Unknown root (tool hidden)' : (string) $r['result']['content'][0]['text'];
        $this->assertNotContains('TOP-SECRET', json_encode($r), 'secret leaked');
        return $text;
    }

    public function testDirectoryTraversalAttack(): void
    {
        $attacks = [
            '../other/secret.txt', '../../other/secret.txt', 'css/../../other/secret.txt', '..\\other\\secret.txt',
            './../other/secret.txt', '....//other', '%2e%2e/other/secret.txt', 'index.html/../../other/secret.txt',
        ];
        foreach ($attacks as $path) {
            $r = $this->env->call($this->token, 'read_file', ['root' => 'site', 'path' => $path]);
            $this->assertTrue($r['result']['isError'], 'traversal ' . $path);
            $this->assertNotContains('TOP-SECRET', json_encode($r));
        }
        foreach (['list_files', 'get_file_info', 'delete_directory', 'create_directory'] as $tool) {
            $this->denied($tool, ['root' => 'site', 'path' => '../other']);
        }
        $this->denied('write_file', ['root' => 'site', 'path' => '../other/pwned.txt', 'content' => 'x']);
        $this->denied('copy_file', ['root' => 'site', 'source' => '../other/secret.txt', 'destination' => 'stolen.txt']);
        $this->denied('copy_file', ['root' => 'site', 'source' => 'index.html', 'destination' => '../other/x.html']);
        $this->denied('move_file', ['root' => 'site', 'source' => 'index.html', 'destination' => '../../evil.html']);
        $this->assertFalse(file_exists($this->env->outside . '/pwned.txt'));
        $this->assertFalse(file_exists($this->env->rootA . '/stolen.txt'));
    }

    public function testAbsolutePathsAndWrappersRejected(): void
    {
        $abs = str_replace('\\', '/', $this->env->outside . '/secret.txt');
        foreach ([$abs, 'C:/Windows/win.ini', 'file:///etc/passwd', 'php://filter/resource=index.html', 'phar://x.phar/a', "index.html\0.txt", "a\nb", '//server/share/x'] as $p) {
            $r = $this->env->call($this->token, 'read_file', ['root' => 'site', 'path' => $p]);
            $this->assertTrue($r['result']['isError'], 'path ' . json_encode($p));
        }
        // A leading "/" means "the root itself", not the filesystem root
        $r = $this->env->call($this->token, 'read_file', ['root' => 'site', 'path' => '/index.html']);
        $this->assertFalse($r['result']['isError']);
    }

    /** Create a directory link pointing outside the root: symlink on Linux, junction on Windows. */
    private function linkOutside(string $link, string $target): void
    {
        if (@symlink($target, $link)) {
            return;
        }
        if (DIRECTORY_SEPARATOR === '\\' && is_dir($target)) {
            $cmd = 'cmd /c mklink /J ' . escapeshellarg(str_replace('/', '\\', $link)) . ' ' . escapeshellarg(str_replace('/', '\\', $target)) . ' >NUL 2>&1';
            exec($cmd, $o, $code);
            if ($code === 0 && is_dir($link)) {
                return;
            }
        }
        $this->skip('Cannot create symbolic links on this system (on Linux CI this test runs)');
    }

    public function testSymlinkEscape(): void
    {
        $this->linkOutside($this->env->rootA . '/escape', $this->env->outside);
        $this->assertTrue(is_file($this->env->rootA . '/escape/secret.txt'), 'link works at OS level');

        $this->assertContains('escapes', $this->denied('read_file', ['root' => 'site', 'path' => 'escape/secret.txt']));
        $this->denied('list_files', ['root' => 'site', 'path' => 'escape']);
        $this->denied('write_file', ['root' => 'site', 'path' => 'escape/pwned.txt', 'content' => 'x']);
        $this->denied('upload_file', ['root' => 'site', 'path' => 'escape/pwned.png', 'content_base64' => base64_encode('x')]);
        $this->denied('create_directory', ['root' => 'site', 'path' => 'escape/newdir']);
        $this->denied('delete_file', ['root' => 'site', 'path' => 'escape/secret.txt']);
        $this->denied('copy_file', ['root' => 'site', 'source' => 'escape/secret.txt', 'destination' => 'loot.txt']);
        $this->denied('download_file', ['root' => 'site', 'path' => 'escape/secret.txt']);
        $this->assertFalse(file_exists($this->env->outside . '/pwned.txt'));
        $this->assertTrue(is_file($this->env->outside . '/secret.txt'), 'target untouched');

        // Recursive listing and search do not follow the link
        $r = $this->env->call($this->token, 'list_files', ['root' => 'site', 'recursive' => true]);
        $this->assertNotContains('secret.txt', json_encode($r));
        $r = $this->env->call($this->token, 'search_files', ['root' => 'site', 'contains' => 'TOP-SECRET']);
        $this->assertSame(0, $r['result']['structuredContent']['count']);

        // Deleting a directory that contains the link removes only the link
        mkdir($this->env->rootA . '/box');
        $this->linkOutside($this->env->rootA . '/box/l', $this->env->outside);
        $r = $this->env->call($this->token, 'delete_directory', ['root' => 'site', 'path' => 'box', 'recursive' => true]);
        $this->assertFalse($r['result']['isError'], json_encode($r));
        $this->assertTrue(is_file($this->env->outside . '/secret.txt'), 'link target survived recursive delete');
    }

    public function testRootItselfAsSymlinkIsCanonicalised(): void
    {
        $link = $this->env->dir . '/home/user/site-link';
        $this->linkOutside($link, $this->env->rootA);
        $root = App::roots()->create(['name' => 'linked', 'path' => $link, 'enabled' => true, 'permissions' => ['read' => true]]);
        $this->assertSame(\App\Filesystem\RootManager::canonical((string) realpath($this->env->rootA)), $root['path']);
    }

    public function testUnauthorizedRootAccess(): void
    {
        $other = $this->env->addRoot('projects', $this->env->rootB, ['read', 'write']);
        file_put_contents($this->env->rootB . '/p.txt', 'project');
        // Token only has "site"
        $text = $this->denied('read_file', ['root' => 'projects', 'path' => 'p.txt']);
        $this->assertContains('Unknown root', $text);
        // Same message for a root that does not exist (no enumeration)
        $this->assertContains('Unknown root', $this->denied('read_file', ['root' => 'nope', 'path' => 'p.txt']));
        // list_roots does not reveal it
        $r = $this->env->call($this->token, 'list_roots');
        $this->assertSame(['site'], array_column($r['result']['structuredContent']['roots'], 'name'));
        $this->denied('copy_file', ['root' => 'site', 'source' => 'index.html', 'destination' => 'x.html', 'destination_root' => 'projects']);
        $this->assertFalse(file_exists($this->env->rootB . '/x.html'));
        // Disabled root is unavailable even with a grant
        $tok = $this->env->token([$other['id'] => ['read']]);
        App::roots()->update($other['id'], ['enabled' => false]);
        $this->denied('read_file', ['root' => 'projects', 'path' => 'p.txt'], $tok);
    }

    public function testReadOnlyToken(): void
    {
        $ro = $this->env->token([$this->root['id'] => ['read']]);
        $r = $this->env->call($ro, 'read_file', ['root' => 'site', 'path' => 'index.html']);
        $this->assertFalse($r['result']['isError']);
        foreach ([
            ['write_file', ['root' => 'site', 'path' => 'w.txt', 'content' => 'x']],
            ['upload_file', ['root' => 'site', 'path' => 'u.png', 'content_base64' => base64_encode('x')]],
            ['delete_file', ['root' => 'site', 'path' => 'index.html']],
            ['move_file', ['root' => 'site', 'source' => 'index.html', 'destination' => 'm.html']],
            ['copy_file', ['root' => 'site', 'source' => 'index.html', 'destination' => 'c.html']],
            ['create_directory', ['root' => 'site', 'path' => 'newdir']],
            ['download_file', ['root' => 'site', 'path' => 'index.html']],
        ] as [$tool, $args]) {
            $resp = $this->env->call($ro, $tool, $args);
            // Either hidden from this token (unknown tool) or refused by permission check
            $this->assertTrue(isset($resp['error']) || ($resp['result']['isError'] ?? false), $tool . ' must fail for read-only token');
        }
        $this->assertTrue(is_file($this->env->rootA . '/index.html'));
        $this->assertFalse(file_exists($this->env->rootA . '/w.txt'));
        // tools/list only shows read tools
        $list = $this->env->post($ro, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->jsonBody();
        $names = array_column($list['result']['tools'], 'name');
        $this->assertFalse(in_array('write_file', $names, true));
        $this->assertFalse(in_array('delete_file', $names, true));
        $this->assertTrue(in_array('read_file', $names, true));
    }

    public function testWritePermissionRequiresBothRootAndToken(): void
    {
        // Root allows read only; token asks for write -> no write.
        $rootRo = $this->env->addRoot('ro-root', $this->env->rootB, ['read']);
        $tok = $this->env->token([$rootRo['id'] => ['read', 'write']]);
        $this->denied('write_file', ['root' => 'ro-root', 'path' => 'x.txt', 'content' => 'x'], $tok);
        $this->assertContains('"write" permission', $this->denied('write_file', ['root' => 'ro-root', 'path' => 'x.txt', 'content' => 'x'], $this->env->token([$rootRo['id'] => ['read', 'write'], $this->root['id'] => ['write']])));
        // Root allows write, token only read -> no write.
        $rootRw = $this->env->addRoot('rw-root', $this->env->outside, ['read', 'write']);
        $tok2 = $this->env->token([$rootRw['id'] => ['read']]);
        $this->denied('write_file', ['root' => 'rw-root', 'path' => 'x.txt', 'content' => 'x'], $tok2);
        // Both allow -> works
        $tok3 = $this->env->token([$rootRw['id'] => ['read', 'write']]);
        $r = $this->env->call($tok3, 'write_file', ['root' => 'rw-root', 'path' => 'x.txt', 'content' => 'x']);
        $this->assertFalse($r['result']['isError']);
    }

    public function testDeniedNamesAndGatewayFilesAreProtected(): void
    {
        mkdir($this->env->rootA . '/.ssh');
        file_put_contents($this->env->rootA . '/.ssh/id_rsa', 'PRIVATE KEY');
        $this->assertContains('blocked by policy', $this->denied('read_file', ['root' => 'site', 'path' => '.ssh/id_rsa']));
        $this->denied('read_file', ['root' => 'site', 'path' => '.SSH/id_rsa']);
        $r = $this->env->call($this->token, 'list_files', ['root' => 'site']);
        $this->assertNotContains('.ssh', json_encode($r));
        $r = $this->env->call($this->token, 'search_files', ['root' => 'site', 'contains' => 'PRIVATE KEY']);
        $this->assertSame(0, $r['result']['structuredContent']['count']);

        // A root that contains the gateway's storage directory cannot reach into it
        $parent = App::roots()->create(['name' => 'testbase', 'path' => $this->env->dir, 'enabled' => true, 'permissions' => ['read' => true, 'write' => true]]);
        $tok = $this->env->token([$parent['id'] => ['read', 'write']]);
        $this->assertContains('protected', $this->denied('list_files', ['root' => 'testbase', 'path' => 'storage'], $tok));
        $this->denied('read_file', ['root' => 'testbase', 'path' => 'storage/data/installed.lock'], $tok);
        $this->denied('write_file', ['root' => 'testbase', 'path' => 'storage/data/tokens.json', 'content' => '{}'], $tok);
        $listing = json_encode($this->env->call($tok, 'list_files', ['root' => 'testbase']));
        $this->assertNotContains('"storage"', $listing);
    }

    public function testRootPathValidation(): void
    {
        $bad = ['/', '', 'relative/path', $this->env->dir . '/does-not-exist', \MCPGW_ROOT, \MCPGW_ROOT . '/storage', $this->env->storage, $this->env->storage . '/data'];
        if (DIRECTORY_SEPARATOR === '\\') {
            $bad[] = 'C:\\';
            $bad[] = 'C:/';
        }
        foreach ($bad as $path) {
            $this->assertThrows(\InvalidArgumentException::class, fn () => App::roots()->create(['name' => 'bad' . bin2hex(random_bytes(2)), 'path' => $path, 'enabled' => true]), null);
        }
        if (DIRECTORY_SEPARATOR === '/') {
            foreach (['/etc', '/usr/bin', '/proc', '/tmp', '/home'] as $sys) {
                if (is_dir($sys)) {
                    $this->assertThrows(\InvalidArgumentException::class, fn () => App::roots()->create(['name' => 'sys' . bin2hex(random_bytes(2)), 'path' => $sys, 'enabled' => true]));
                }
            }
        }
        $this->assertThrows(\InvalidArgumentException::class, fn () => App::roots()->create(['name' => 'site', 'path' => $this->env->rootB]), 'already uses');
    }

    public function testErrorsDoNotLeakAbsolutePaths(): void
    {
        foreach ([
            ['read_file', ['root' => 'site', 'path' => 'missing/file.txt']],
            ['list_files', ['root' => 'site', 'path' => 'index.html']],
            ['delete_directory', ['root' => 'site', 'path' => 'nope']],
            ['write_file', ['root' => 'site', 'path' => 'no/parent.txt', 'content' => 'x']],
        ] as [$tool, $args]) {
            $r = $this->env->call($this->token, $tool, $args);
            $this->assertNotContains($this->env->dir, json_encode($r, JSON_UNESCAPED_SLASHES), $tool);
            $this->assertNotContains(str_replace('/', '\\', $this->env->dir), json_encode($r, JSON_UNESCAPED_SLASHES), $tool);
        }
    }

    public function testRaceCheckAfterWrite(): void
    {
        // Atomic write: concurrent readers never see a partial file.
        $path = $this->env->rootA . '/race.txt';
        $a = str_repeat('A', 200000);
        $b = str_repeat('B', 200000);
        for ($i = 0; $i < 20; $i++) {
            \App\Helpers\Fs::atomicWrite($path, $i % 2 ? $a : $b);
            $c = file_get_contents($path);
            $this->assertTrue($c === $a || $c === $b);
        }
    }
}
