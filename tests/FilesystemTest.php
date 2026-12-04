<?php

declare(strict_types=1);

namespace Tests;

use App\Core\App;
use Tests\Support\TestEnv;

final class FilesystemTest extends TestCase
{
    private TestEnv $env;
    private string $full;
    private array $rootA;
    private array $rootB;

    public function setUp(): void
    {
        $this->env = new TestEnv();
        $all = ['read', 'write', 'upload', 'download', 'delete'];
        $this->rootA = $this->env->addRoot('site', $this->env->rootA, $all);
        $this->rootB = $this->env->addRoot('projects', $this->env->rootB, $all);
        $this->full = $this->env->token([$this->rootA['id'] => $all, $this->rootB['id'] => $all]);
    }

    public function tearDown(): void
    {
        $this->env->destroy();
    }

    /** @return array<string,mixed> structuredContent, asserting success */
    private function ok(string $tool, array $args, ?string $token = null): array
    {
        $r = $this->env->call($token ?? $this->full, $tool, $args);
        if (!isset($r['result']) || $r['result']['isError']) {
            throw new AssertionFailed($tool . ' failed: ' . json_encode($r));
        }
        $this->assertions++;
        return $r['result']['structuredContent'];
    }

    private function err(string $tool, array $args, ?string $token = null): string
    {
        $r = $this->env->call($token ?? $this->full, $tool, $args);
        $this->assertTrue($r['result']['isError'] ?? false, $tool . ' should fail: ' . json_encode($r));
        return $r['result']['content'][0]['text'];
    }

    public function testListFiles(): void
    {
        mkdir($this->env->rootA . '/css/sub', 0777, true);
        file_put_contents($this->env->rootA . '/css/app.css', 'body{}');
        file_put_contents($this->env->rootA . '/css/sub/x.css', 'a{}');
        $r = $this->ok('list_files', ['root' => 'site']);
        $names = array_column($r['entries'], 'name');
        sort($names);
        $this->assertSame(['css', 'index.html'], $names);
        $r = $this->ok('list_files', ['root' => 'site', 'path' => 'css', 'recursive' => true]);
        $paths = array_column($r['entries'], 'path');
        sort($paths);
        $this->assertSame(['css/app.css', 'css/sub', 'css/sub/x.css'], $paths);
        // root reference by id works too
        $r = $this->ok('list_files', ['root' => $this->rootA['id']]);
        $this->assertSame(2, $r['count']);
        // No absolute server paths in output
        $this->assertNotContains($this->env->dir, json_encode($r));
    }

    public function testReadFile(): void
    {
        $r = $this->ok('read_file', ['root' => 'site', 'path' => 'index.html']);
        $this->assertSame('<h1>hello</h1>', $r['content']);
        $this->assertSame('text', $r['encoding']);
        $r = $this->ok('read_file', ['root' => 'site', 'path' => '/index.html', 'offset' => 4, 'length' => 5]);
        $this->assertSame('hello', $r['content']);
        $this->assertTrue($r['truncated']);
        file_put_contents($this->env->rootA . '/bin.dat', "\x00\x01\x02\xff");
        $r = $this->ok('read_file', ['root' => 'site', 'path' => 'bin.dat']);
        $this->assertSame('base64', $r['encoding']);
        $this->assertSame("\x00\x01\x02\xff", base64_decode($r['content']));
        $this->assertContains('not found', $this->err('read_file', ['root' => 'site', 'path' => 'missing.txt']));
        // Read limit per root
        App::roots()->update($this->rootA['id'], ['max_read_bytes' => 4]);
        $r = $this->ok('read_file', ['root' => 'site', 'path' => 'index.html']);
        $this->assertSame('<h1>', $r['content']);
        $this->assertTrue($r['truncated']);
    }

    public function testWriteFile(): void
    {
        $r = $this->ok('write_file', ['root' => 'site', 'path' => 'notes/today.txt', 'content' => "line1\n", 'create_dirs' => true]);
        $this->assertTrue($r['created']);
        $this->assertSame("line1\n", file_get_contents($this->env->rootA . '/notes/today.txt'));
        $this->ok('write_file', ['root' => 'site', 'path' => 'notes/today.txt', 'content' => "line2\n", 'mode' => 'append']);
        $this->assertSame("line1\nline2\n", file_get_contents($this->env->rootA . '/notes/today.txt'));
        $this->assertContains('already exists', $this->err('write_file', ['root' => 'site', 'path' => 'notes/today.txt', 'content' => 'x', 'mode' => 'create']));
        $this->assertContains('Parent directory does not exist', $this->err('write_file', ['root' => 'site', 'path' => 'nope/x.txt', 'content' => 'x']));
        // Optimistic concurrency control
        $sha = hash('sha256', "line1\nline2\n");
        $this->ok('write_file', ['root' => 'site', 'path' => 'notes/today.txt', 'content' => 'v2', 'expected_sha256' => $sha]);
        $this->assertContains('changed since', $this->err('write_file', ['root' => 'site', 'path' => 'notes/today.txt', 'content' => 'v3', 'expected_sha256' => $sha]));
        // Atomic write leaves no temporary files behind
        $left = glob($this->env->rootA . '/notes/.*.tmp') ?: [];
        $this->assertSame([], $left);
        // binary write
        $this->ok('write_file', ['root' => 'site', 'path' => 'b.bin', 'content' => base64_encode("\x00\xff"), 'encoding' => 'base64']);
        $this->assertSame("\x00\xff", file_get_contents($this->env->rootA . '/b.bin'));
    }

    public function testWriteBlocksExecutableUnlessAllowed(): void
    {
        $this->assertContains('.php', $this->err('write_file', ['root' => 'site', 'path' => 'shell.php', 'content' => '<?php echo 1;']));
        $this->assertContains('.htaccess', $this->err('write_file', ['root' => 'site', 'path' => '.htaccess', 'content' => 'AddHandler x']));
        $this->assertContains('executable', $this->err('write_file', ['root' => 'site', 'path' => 'innocent.txt', 'content' => '<?php system($_GET[1]);']));
        App::roots()->update($this->rootA['id'], ['allow_executable_writes' => true]);
        $this->ok('write_file', ['root' => 'site', 'path' => 'page.php', 'content' => '<?php echo 1;']);
        $this->assertTrue(is_file($this->env->rootA . '/page.php'));
    }

    public function testUploadFile(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $r = $this->ok('upload_file', ['root' => 'site', 'path' => 'img/pixel.png', 'content_base64' => base64_encode($png), 'create_dirs' => true]);
        $this->assertSame('image/png', $r['mime_type']);
        $this->assertSame($png, file_get_contents($this->env->rootA . '/img/pixel.png'));
        $this->assertContains('already exists', $this->err('upload_file', ['root' => 'site', 'path' => 'img/pixel.png', 'content_base64' => base64_encode($png)]));
        $this->ok('upload_file', ['root' => 'site', 'path' => 'img/pixel.png', 'content_base64' => base64_encode($png), 'overwrite' => true]);
        // Dangerous uploads
        $this->assertContains('.php', $this->err('upload_file', ['root' => 'site', 'path' => 'x.php', 'content_base64' => base64_encode('hi')]));
        $this->assertContains('.php', $this->err('upload_file', ['root' => 'site', 'path' => 'x.php.jpg', 'content_base64' => base64_encode('hi')]));
        $this->assertContains('.phtml', $this->err('upload_file', ['root' => 'site', 'path' => 'X.PHTML', 'content_base64' => base64_encode('hi')]));
        $this->assertContains('executable', $this->err('upload_file', ['root' => 'site', 'path' => 'photo.jpg', 'content_base64' => base64_encode("GIF89a<?php system('id'); ?>")]));
        $this->assertContains('base64', $this->err('upload_file', ['root' => 'site', 'path' => 'a.txt', 'content_base64' => '!!!notbase64!!!']));
        // Extension allowlist
        App::settings()->update(['upload_allowed_extensions' => ['png', 'jpg']]);
        $this->assertContains('allowlist', $this->err('upload_file', ['root' => 'site', 'path' => 'a.txt', 'content_base64' => base64_encode('x')]));
    }

    public function testLargeUploadRejected(): void
    {
        App::roots()->update($this->rootA['id'], ['max_upload_bytes' => 1024]);
        $big = base64_encode(random_bytes(4096));
        $this->assertContains('exceeds', $this->err('upload_file', ['root' => 'site', 'path' => 'big.bin', 'content_base64' => $big]));
        $this->assertFalse(is_file($this->env->rootA . '/big.bin'));
        // Global write limit
        App::settings()->update(['max_write_bytes' => 100]);
        $this->assertContains('exceeds', $this->err('write_file', ['root' => 'site', 'path' => 'w.txt', 'content' => str_repeat('a', 101)]));
    }

    public function testDownloadFile(): void
    {
        $r = $this->env->call($this->full, 'download_file', ['root' => 'site', 'path' => 'index.html']);
        $this->assertFalse($r['result']['isError']);
        $res = $r['result']['content'][1];
        $this->assertSame('resource', $res['type']);
        $this->assertSame('<h1>hello</h1>', base64_decode($res['resource']['blob']));
        $this->assertTrue(str_starts_with($res['resource']['mimeType'], 'text/'), 'text mime');
        $this->assertSame('file:///site/index.html', $res['resource']['uri']);
        // Link mode: single use
        $link = $this->ok('download_file', ['root' => 'site', 'path' => 'index.html', 'mode' => 'link']);
        $this->assertTrue(str_starts_with($link['url'], 'http://localhost/download.php?id='));
        parse_str((string) parse_url($link['url'], PHP_URL_QUERY), $q);
        $links = new \App\Filesystem\DownloadLinks(App::store());
        $this->assertTrue($links->consume($q['id']) !== null);
        $this->assertSame(null, $links->consume($q['id']), 'second use fails');
        // Size limit
        App::settings()->update(['max_download_bytes' => 5]);
        $this->assertContains('download limit', $this->err('download_file', ['root' => 'site', 'path' => 'index.html']));
    }

    public function testCopyFile(): void
    {
        $this->ok('copy_file', ['root' => 'site', 'source' => 'index.html', 'destination' => 'copy.html']);
        $this->assertSame('<h1>hello</h1>', file_get_contents($this->env->rootA . '/copy.html'));
        $this->assertContains('exists', $this->err('copy_file', ['root' => 'site', 'source' => 'index.html', 'destination' => 'copy.html']));
        // cross-root directory copy
        mkdir($this->env->rootA . '/dir/inner', 0777, true);
        file_put_contents($this->env->rootA . '/dir/inner/a.txt', 'A');
        $r = $this->ok('copy_file', ['root' => 'site', 'source' => 'dir', 'destination' => 'backup/dir', 'destination_root' => 'projects', 'create_dirs' => true]);
        $this->assertSame('A', file_get_contents($this->env->rootB . '/backup/dir/inner/a.txt'));
        $this->assertSame('projects', $r['destination_root']);
        $this->assertContains('into itself', $this->err('copy_file', ['root' => 'site', 'source' => 'dir', 'destination' => 'dir/inner/again']));
    }

    public function testMoveFile(): void
    {
        $this->ok('move_file', ['root' => 'site', 'source' => 'index.html', 'destination' => 'home.html']);
        $this->assertFalse(is_file($this->env->rootA . '/index.html'));
        $this->assertTrue(is_file($this->env->rootA . '/home.html'));
        $this->assertContains('Parent directory', $this->err('move_file', ['root' => 'site', 'source' => 'home.html', 'destination' => 'missing/home.html']));
        file_put_contents($this->env->rootA . '/other.html', 'o');
        $this->assertContains('exists', $this->err('move_file', ['root' => 'site', 'source' => 'home.html', 'destination' => 'other.html']));
        $this->ok('move_file', ['root' => 'site', 'source' => 'home.html', 'destination' => 'other.html', 'overwrite' => true]);
        $this->assertSame('<h1>hello</h1>', file_get_contents($this->env->rootA . '/other.html'));
    }

    public function testMoveCrossRoot(): void
    {
        mkdir($this->env->rootB . '/in', 0777, true);
        $this->ok('move_file', ['root' => 'site', 'source' => 'index.html', 'destination' => 'in/index.html', 'destination_root' => 'projects']);
        $this->assertTrue(is_file($this->env->rootB . '/in/index.html'));
        $this->assertContains('root directory itself', $this->err('move_file', ['root' => 'projects', 'source' => '', 'destination' => 'x']));
    }

    public function testDeleteFile(): void
    {
        $this->ok('delete_file', ['root' => 'site', 'path' => 'index.html']);
        $this->assertFalse(file_exists($this->env->rootA . '/index.html'));
        mkdir($this->env->rootA . '/d');
        $this->assertContains('delete_directory', $this->err('delete_file', ['root' => 'site', 'path' => 'd']));
        $this->assertContains('cannot be deleted', $this->err('delete_file', ['root' => 'site', 'path' => '/']));
    }

    public function testDeleteDirectory(): void
    {
        mkdir($this->env->rootA . '/tree/a/b', 0777, true);
        file_put_contents($this->env->rootA . '/tree/a/b/f.txt', 'x');
        $this->assertContains('not empty', $this->err('delete_directory', ['root' => 'site', 'path' => 'tree']));
        $r = $this->ok('delete_directory', ['root' => 'site', 'path' => 'tree', 'recursive' => true]);
        $this->assertSame(3, $r['items_removed']);
        $this->assertFalse(is_dir($this->env->rootA . '/tree'));
        $this->assertContains('cannot be deleted', $this->err('delete_directory', ['root' => 'site', 'path' => '', 'recursive' => true]));
        $this->assertTrue(is_dir($this->env->rootA));
    }

    public function testDirectoryContainingAnotherRootIsProtected(): void
    {
        // root "home" contains both other roots
        $home = $this->env->addRoot('home', dirname($this->env->rootA), ['read', 'delete', 'write']);
        $tok = $this->env->token([$home['id'] => ['read', 'delete', 'write']]);
        $this->assertContains('configured root', $this->err('delete_directory', ['root' => 'home', 'path' => 'public_html', 'recursive' => true], $tok));
        $this->assertContains('configured root', $this->err('move_file', ['root' => 'home', 'source' => 'projects', 'destination' => 'p2'], $tok));
        $this->assertTrue(is_dir($this->env->rootA) && is_dir($this->env->rootB));
    }

    public function testSearchFiles(): void
    {
        mkdir($this->env->rootA . '/src', 0777, true);
        file_put_contents($this->env->rootA . '/src/a.php', "<?php\n// TODO fix\n");
        file_put_contents($this->env->rootA . '/src/b.txt', "nothing\n");
        $r = $this->ok('search_files', ['root' => 'site', 'name_pattern' => '*.php']);
        $this->assertSame(['src/a.php'], array_column($r['results'], 'path'));
        $r = $this->ok('search_files', ['root' => 'site', 'contains' => 'todo']);
        $this->assertSame('src/a.php', $r['results'][0]['path']);
        $this->assertSame(2, $r['results'][0]['line']);
        $r = $this->ok('search_files', ['root' => 'site', 'contains' => 'todo', 'case_sensitive' => true]);
        $this->assertSame(0, $r['count']);
        $this->assertContains('Provide', $this->err('search_files', ['root' => 'site']));
    }

    public function testCreateDirectoryAndInfo(): void
    {
        $this->ok('create_directory', ['root' => 'site', 'path' => 'a/b/c']);
        $this->assertTrue(is_dir($this->env->rootA . '/a/b/c'));
        $r = $this->ok('create_directory', ['root' => 'site', 'path' => 'a/b/c']);
        $this->assertFalse($r['created']);
        $info = $this->ok('get_file_info', ['root' => 'site', 'path' => 'index.html']);
        $this->assertSame('file', $info['type']);
        $this->assertSame(14, $info['size']);
        $this->assertSame(hash('sha256', '<h1>hello</h1>'), $info['sha256']);
        $perm = $this->ok('get_file_permissions', ['root' => 'site', 'path' => 'index.html']);
        $this->assertTrue((bool) preg_match('/^[0-7]{3,4}$/', $perm['octal']));
        $this->assertSame(10, strlen($perm['symbolic']));
        $du = $this->ok('get_disk_usage', ['root' => 'site']);
        $this->assertTrue($du['bytes'] >= 14);
        $this->assertTrue($du['files'] >= 1);
    }

    public function testSqliteAndJsonDriversBothWork(): void
    {
        foreach (['json', 'sqlite'] as $driver) {
            if ($driver === 'sqlite' && !\App\Storage\StoreFactory::sqliteAvailable()) {
                continue;
            }
            $env = new TestEnv($driver);
            try {
                $this->assertSame($driver, App::store()->driver());
                $root = $env->addRoot('r', $env->rootA, ['read', 'write']);
                $tok = $env->token([$root['id'] => ['read', 'write']]);
                $r = $env->call($tok, 'write_file', ['root' => 'r', 'path' => 'x.txt', 'content' => $driver]);
                $this->assertFalse($r['result']['isError']);
                $this->assertSame($driver, file_get_contents($env->rootA . '/x.txt'));
            } finally {
                $env->destroy();
                $this->env->activate();
            }
        }
    }
}
