<?php

declare(strict_types=1);

namespace Tests;

use App\Core\App;
use App\Terminal\Capability;
use App\Terminal\Executor;
use Tests\Support\TestEnv;

final class TerminalTest extends TestCase
{
    private TestEnv $env;
    private array $root;
    private string $token;

    public function setUp(): void
    {
        $this->env = new TestEnv();
        $this->root = $this->env->addRoot('site', $this->env->rootA, ['read', 'write', 'execute']);
        $this->token = $this->env->token([$this->root['id'] => ['read', 'write', 'execute']], true);
        App::settings()->update(['terminal_enabled' => true, 'terminal_php_binary' => PHP_BINARY]);
        \App\Terminal\BinaryLocator::reset();
    }

    public function tearDown(): void
    {
        $this->env->destroy();
    }

    private function exec(string $command, array $extra = []): array
    {
        $r = $this->env->call($this->token, 'execute_command', ['root' => 'site', 'command' => $command] + $extra);
        if (isset($r['error'])) {
            throw new AssertionFailed('JSON-RPC error: ' . json_encode($r['error']));
        }
        return $r['result'];
    }

    private function requireExec(): void
    {
        if (!Capability::available()) {
            $this->skip('proc_open is disabled on this PHP build');
        }
    }

    private function requireBinary(string $name): void
    {
        if (\App\Terminal\BinaryLocator::find($name) === null) {
            $this->skip('"' . $name . '" binary not available on this machine');
        }
    }

    private function toolNames(string $token): array
    {
        $list = $this->env->post($token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->jsonBody();
        return array_column($list['result']['tools'], 'name');
    }

    public function testTerminalDisabled(): void
    {
        App::settings()->update(['terminal_enabled' => false]);
        $names = $this->toolNames($this->token);
        $this->assertFalse(in_array('execute_command', $names, true));
        $this->assertTrue(in_array('read_file', $names, true), 'file tools keep working');
        $this->assertTrue(in_array('get_php_info', $names, true), 'informational tools keep working');
        $r = $this->env->call($this->token, 'execute_command', ['root' => 'site', 'command' => 'pwd']);
        $this->assertSame(-32602, $r['error']['code']);
        $r = $this->env->call($this->token, 'read_file', ['root' => 'site', 'path' => 'index.html']);
        $this->assertFalse($r['result']['isError']);
    }

    public function testTerminalAutoDisabledWhenHostBlocksProcOpen(): void
    {
        // Simulate a shared host that disables process functions: run a child PHP with disable_functions.
        $script = $this->env->dir . '/probe.php';
        file_put_contents($script, '<?php require ' . var_export(\MCPGW_ROOT . '/bootstrap.php', true) . ';'
            . 'echo json_encode(["available" => App\\Terminal\\Capability::available(), "active" => App\\Terminal\\Capability::active(["terminal_enabled" => true]), "missing" => App\\Terminal\\Capability::missing()]);');
        $this->requireExec();
        $out = shell_exec(escapeshellarg(PHP_BINARY) . ' -n -d disable_functions=proc_open,exec,shell_exec ' . escapeshellarg($script));
        $data = json_decode((string) $out, true);
        $this->assertSame(false, $data['available'] ?? null, 'child output: ' . $out);
        $this->assertSame(false, $data['active']);
        $this->assertTrue(in_array('proc_open', $data['missing'], true));
    }

    public function testTokenWithoutTerminalPermission(): void
    {
        $noTerm = $this->env->token([$this->root['id'] => ['read', 'execute']], false);
        $this->assertFalse(in_array('execute_command', $this->toolNames($noTerm), true));
        $noExecRoot = $this->env->addRoot('noexec', $this->env->rootB, ['read']);
        $tok = $this->env->token([$noExecRoot['id'] => ['read']], true);
        $this->assertFalse(in_array('execute_command', $this->toolNames($tok), true));
    }

    public function testListAllowedCommands(): void
    {
        $r = $this->env->call($this->token, 'list_allowed_commands');
        $cmds = array_column($r['result']['structuredContent']['commands'], 'command');
        $this->assertSame(['php -v', 'php -m', 'php -l', 'pwd', 'whoami', 'ls', 'du', 'df', 'find', 'grep', 'cat'], $cmds);
    }

    public function testExecuteAllowedCommands(): void
    {
        $this->requireExec();
        $r = $this->exec('php -v');
        $this->assertFalse($r['isError'], json_encode($r));
        $this->assertContains('PHP ' . PHP_MAJOR_VERSION, $r['structuredContent']['stdout']);
        $this->assertSame(0, $r['structuredContent']['exit_code']);

        file_put_contents($this->env->rootA . '/good.php', "<?php echo 1;\n");
        file_put_contents($this->env->rootA . '/bad.php', "<?php echo ;\n");
        $r = $this->exec('php -l good.php');
        $this->assertContains('No syntax errors', $r['structuredContent']['stdout']);
        $r = $this->exec('php -l bad.php');
        $this->assertSame(255, $r['structuredContent']['exit_code']);

        $this->requireBinary('ls');
        $r = $this->exec('ls -la');
        $this->assertContains('index.html', $r['structuredContent']['stdout']);
        $this->requireBinary('grep');
        $r = $this->exec('grep -rn hello');
        $this->assertContains('index.html:1:<h1>hello</h1>', $r['structuredContent']['stdout']);
        $r = $this->exec('cat index.html');
        $this->assertSame('<h1>hello</h1>', $r['structuredContent']['stdout']);
        mkdir($this->env->rootA . '/sub');
        file_put_contents($this->env->rootA . '/sub/inner.txt', 'x');
        $r = $this->exec('find . -name "*.txt" -type f');
        $this->assertContains('inner.txt', $r['structuredContent']['stdout']);
        $r = $this->exec('ls', ['cwd' => 'sub']);
        $this->assertSame("inner.txt\n", $r['structuredContent']['stdout']);
        // job status
        $job = $this->env->call($this->token, 'get_command_status', ['job_id' => $r['structuredContent']['job_id']]);
        $this->assertSame('completed', $job['result']['structuredContent']['status']);
        $other = $this->env->token([$this->root['id'] => ['execute']], true);
        $job = $this->env->call($other, 'get_command_status', ['job_id' => $r['structuredContent']['job_id']]);
        $this->assertTrue($job['result']['isError'], 'jobs are private to their token');
    }

    public function testOutputDoesNotLeakAbsolutePaths(): void
    {
        $this->requireExec();
        $this->requireBinary('pwd');
        $r = $this->exec('pwd', ['cwd' => '']);
        $out = $r['structuredContent']['stdout'];
        $this->assertNotContains($this->env->dir, str_replace('\\', '/', $out));
    }

    public function testShellInjectionAndDangerousCommandsRejected(): void
    {
        foreach ([
            'ls; rm -rf /', 'ls && whoami', 'ls | cat', 'ls `whoami`', 'ls $(whoami)', 'cat index.html > x', "ls\nwhoami",
            'rm -rf .', 'chmod -R 777 .', 'chown me .', 'kill 1', 'sudo ls', 'bash -c ls', 'sh -c ls', '/bin/ls',
            'find . -exec rm {} +', 'find . -delete', 'find -L .', 'grep -R x .', 'grep -f /etc/passwd x', 'php -r "echo 1;"',
            'php index.php', 'cat ../../other/secret.txt', 'cat /etc/passwd', 'ls ../..', 'ls ~', 'ls *', 'curl http://x', 'pwd extra',
            'du --max-depth=99', 'ls --color=always', 'grep -rn x', // last one: allowed? (pattern x, recursive) -> allowed; filtered below
        ] as $cmd) {
            if ($cmd === 'grep -rn x') {
                continue;
            }
            $r = $this->env->call($this->token, 'execute_command', ['root' => 'site', 'command' => $cmd]);
            $this->assertTrue($r['result']['isError'] ?? false, 'must reject: ' . $cmd . ' => ' . json_encode($r));
            $this->assertNotContains('TOP-SECRET', json_encode($r));
        }
        $this->assertTrue(is_file($this->env->rootA . '/index.html'), 'nothing was deleted');
        $this->assertFalse(file_exists($this->env->rootA . '/x'));
    }

    public function testCwdMustStayInsideRoot(): void
    {
        $r = $this->env->call($this->token, 'execute_command', ['root' => 'site', 'command' => 'pwd', 'cwd' => '../../other']);
        $this->assertTrue($r['result']['isError']);
        $r = $this->env->call($this->token, 'execute_command', ['root' => 'site', 'command' => 'pwd', 'cwd' => 'index.html']);
        $this->assertTrue($r['result']['isError']);
    }

    public function testCommandNotInAdminAllowlist(): void
    {
        App::settings()->update(['terminal_allowed_commands' => ['pwd']]);
        $r = $this->env->call($this->token, 'execute_command', ['root' => 'site', 'command' => 'ls']);
        $this->assertContains('not enabled', $r['result']['content'][0]['text']);
    }

    public function testTerminalTimeout(): void
    {
        $this->requireExec();
        $ex = new Executor($this->env->storage . '/cache/terminal');
        $t = microtime(true);
        $res = $ex->run([PHP_BINARY, '-r', 'sleep(10); echo "late";'], $this->env->rootA, 1, 10000);
        $elapsed = microtime(true) - $t;
        $this->assertSame('timeout', $res['status']);
        $this->assertTrue($elapsed < 4, 'killed promptly (' . round($elapsed, 2) . 's)');
        $this->assertNotContains('late', $res['stdout']);
        $this->assertSame([], glob($this->env->storage . '/cache/terminal/*') ?: [], 'temp output files removed');
    }

    public function testOutputLimit(): void
    {
        $this->requireExec();
        $ex = new Executor($this->env->storage . '/cache/terminal');
        $res = $ex->run([PHP_BINARY, '-r', 'echo str_repeat("x", 300000);'], $this->env->rootA, 10, 1000);
        $this->assertTrue($res['truncated']);
        $this->assertSame(1000, strlen($res['stdout']));
    }

    public function testTimeoutCappedByAdminMaximum(): void
    {
        $this->assertSame(['terminal_max_timeout' => 60], ['terminal_max_timeout' => (int) App::settings()->get('terminal_max_timeout')]);
        $r = $this->env->call($this->token, 'execute_command', ['root' => 'site', 'command' => 'pwd', 'timeout' => 301]);
        $this->assertTrue($r['result']['isError'], 'schema maximum enforced');
    }

    public function testTokenizer(): void
    {
        $this->assertSame(['grep', '-rn', 'hello world', 'src'], \App\Terminal\CommandPolicy::tokenize('grep -rn "hello world" src'));
        $this->assertSame(['find', '.', '-name', '*.php'], \App\Terminal\CommandPolicy::tokenize("find . -name '*.php'"));
        $this->assertThrows(\App\Filesystem\AccessDenied::class, fn () => \App\Terminal\CommandPolicy::tokenize('ls "unterminated'));
    }
}
