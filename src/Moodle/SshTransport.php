<?php

namespace App\Moodle;

class SshTransport
{
    private array $cfg;
    private ?string $tempKeyFile = null;
    private ?string $detectedConfig = null;

    public function __construct(array $siteConfig)
    {
        $this->cfg = $siteConfig;
    }

    public function __destruct()
    {
        if ($this->tempKeyFile !== null && is_file($this->tempKeyFile)) {
            @unlink($this->tempKeyFile);
        }
    }

    public function siteLabel(): string
    {
        return (string) ($this->cfg['label'] ?? $this->cfg['which'] ?? 'site');
    }

    public function hostTarget(): string
    {
        $user = (string) ($this->cfg['user'] ?? '');
        $host = (string) ($this->cfg['host'] ?? '');
        if ($host === '') {
            throw new \RuntimeException($this->siteLabel() . ': SSH host is not configured.');
        }

        return $user === '' ? $host : $user . '@' . $host;
    }

    public function configPath(): string
    {
        if ($this->detectedConfig !== null) {
            return $this->detectedConfig;
        }
        $explicit = trim((string) ($this->cfg['config_path'] ?? ''));
        if ($explicit !== '') {
            $this->detectedConfig = $explicit;

            return $explicit;
        }

        $dir = rtrim((string) ($this->cfg['moodle_dir'] ?? ''), '/');
        if ($dir === '') {
            throw new \RuntimeException($this->siteLabel() . ': Moodle directory is not configured.');
        }
        $quoted = escapeshellarg($dir);
        $command = 'if [ -f ' . $quoted . '/config.php ]; then echo ' . $quoted . '/config.php; '
            . 'elif [ -f ' . $quoted . '/public/config.php ]; then echo ' . $quoted . '/public/config.php; '
            . 'else exit 3; fi';
        [$exit, $stdout, $stderr] = $this->exec($command, 60);
        if ($exit !== 0 || trim($stdout) === '') {
            throw new \RuntimeException($this->siteLabel() . ': cannot locate config.php under ' . $dir
                . ($stderr !== '' ? ' (' . trim($stderr) . ')' : ''));
        }
        $this->detectedConfig = trim($stdout);

        return $this->detectedConfig;
    }

    public function test(): array
    {
        $result = ['ok' => false, 'message' => '', 'php' => '', 'config' => '', 'moodle_dir' => ''];
        try {
            [$exit, $stdout, $stderr] = $this->exec(
                $this->wrap($this->phpCommand() . ' -r ' . escapeshellarg('echo PHP_VERSION;')),
                60
            );
            if ($exit !== 0) {
                $result['message'] = 'SSH failed: ' . trim($stderr !== '' ? $stderr : $stdout);

                return $result;
            }
            $result['php'] = trim($stdout);
            $result['config'] = $this->configPath();
            $result['moodle_dir'] = (string) ($this->cfg['moodle_dir'] ?? '');
            $result['ok'] = true;
            $result['message'] = 'Connected';
        } catch (\Throwable $e) {
            $result['message'] = $e->getMessage();
        }

        return $result;
    }

    /**
     * Wrap a remote shell command with sudo / run-as prefixes when configured.
     */
    public function wrap(string $command): string
    {
        $runAs = trim((string) ($this->cfg['run_as'] ?? ''));
        $sudo = !empty($this->cfg['sudo']) || $runAs !== '';
        if (!$sudo) {
            return $command;
        }
        $prefix = 'sudo -n ';
        if ($runAs !== '') {
            $prefix .= '-u ' . escapeshellarg($runAs) . ' ';
        }

        return $prefix . $command;
    }

    /**
     * @return array{0:int,1:string,2:string} exit code, stdout, stderr
     */
    public function exec(string $remoteCommand, int $timeout = 600): array
    {
        $cmd = $this->buildSshCommand($remoteCommand, $timeout);

        return $this->runProcess($cmd, $timeout + 30);
    }

    public function put(string $localPath, string $remotePath): void
    {
        $this->assertRemotePath($remotePath);
        if (!is_file($localPath)) {
            throw new \RuntimeException('Local file not found: ' . $localPath);
        }
        $cmd = $this->scpBase();
        $cmd[] = $localPath;
        $cmd[] = $this->hostTarget() . ':' . $remotePath;
        [$exit, $stdout, $stderr] = $this->runProcess($cmd, 600);
        if ($exit !== 0) {
            throw new \RuntimeException($this->siteLabel() . ': upload failed: ' . trim($stderr !== '' ? $stderr : $stdout));
        }
    }

    public function get(string $remotePath, string $localPath): void
    {
        $this->assertRemotePath($remotePath);
        $cmd = $this->scpBase();
        $cmd[] = $this->hostTarget() . ':' . $remotePath;
        $cmd[] = $localPath;
        [$exit, $stdout, $stderr] = $this->runProcess($cmd, 600);
        if ($exit !== 0 || !is_file($localPath)) {
            throw new \RuntimeException($this->siteLabel() . ': download failed: ' . trim($stderr !== '' ? $stderr : $stdout));
        }
    }

    public function phpCommand(): string
    {
        $php = escapeshellarg((string) ($this->cfg['php'] ?? 'php'));

        return $php;
    }

    private function assertRemotePath(string $path): void
    {
        if ($path === '' || preg_match('/[\s\'"`$\\\\]/', $path)) {
            throw new \RuntimeException('Unsafe remote path: ' . $path);
        }
    }

    private function buildSshCommand(string $remoteCommand, int $timeout): array
    {
        $cmd = $this->sshBase();
        $cmd[] = '--';
        $cmd[] = $remoteCommand;

        return $this->withTimeout($cmd, $timeout);
    }

    private function sshBase(): array
    {
        $cmd = [];
        if ($this->usesPassword()) {
            $sshpass = $this->findBinary('sshpass');
            if ($sshpass === null) {
                throw new \RuntimeException($this->siteLabel()
                    . ': password authentication requires the sshpass binary. Install sshpass or use a private key.');
            }
            $cmd[] = $sshpass;
            $cmd[] = '-p';
            $cmd[] = (string) ($this->cfg['password'] ?? '');
            $cmd[] = 'ssh';
        } else {
            $cmd[] = 'ssh';
        }

        $cmd[] = '-p';
        $cmd[] = (string) ($this->cfg['port'] ?? 22);
        $cmd[] = '-o';
        $cmd[] = 'ConnectTimeout=20';
        $cmd[] = '-o';
        $cmd[] = 'ServerAliveInterval=15';
        $cmd[] = '-o';
        $cmd[] = 'ServerAliveCountMax=4';
        $cmd[] = '-o';
        $cmd[] = 'LogLevel=ERROR';
        $cmd[] = '-o';
        $cmd[] = 'StrictHostKeyChecking=' . $this->hostKeyPolicy();
        $knownHosts = $this->knownHostsFile();
        if ($knownHosts !== null) {
            $cmd[] = '-o';
            $cmd[] = 'UserKnownHostsFile=' . $knownHosts;
            $cmd[] = '-o';
            $cmd[] = 'GlobalKnownHostsFile=/dev/null';
        }

        if ($this->usesPassword()) {
            $cmd[] = '-o';
            $cmd[] = 'PubkeyAuthentication=no';
            $cmd[] = '-o';
            $cmd[] = 'PreferredAuthentications=password,keyboard-interactive';
        } else {
            $key = $this->keyFile();
            if ($key !== null) {
                $cmd[] = '-i';
                $cmd[] = $key;
            }
            $cmd[] = '-o';
            $cmd[] = 'BatchMode=yes';
        }

        $cmd[] = $this->hostTarget();

        return $cmd;
    }

    private function scpBase(): array
    {
        $cmd = [];
        if ($this->usesPassword()) {
            $sshpass = $this->findBinary('sshpass');
            if ($sshpass === null) {
                throw new \RuntimeException($this->siteLabel()
                    . ': password authentication requires the sshpass binary. Install sshpass or use a private key.');
            }
            $cmd[] = $sshpass;
            $cmd[] = '-p';
            $cmd[] = (string) ($this->cfg['password'] ?? '');
            $cmd[] = 'scp';
        } else {
            $cmd[] = 'scp';
        }

        $cmd[] = '-P';
        $cmd[] = (string) ($this->cfg['port'] ?? 22);
        $cmd[] = '-o';
        $cmd[] = 'ConnectTimeout=20';
        $cmd[] = '-o';
        $cmd[] = 'LogLevel=ERROR';
        $cmd[] = '-o';
        $cmd[] = 'StrictHostKeyChecking=' . $this->hostKeyPolicy();
        $knownHosts = $this->knownHostsFile();
        if ($knownHosts !== null) {
            $cmd[] = '-o';
            $cmd[] = 'UserKnownHostsFile=' . $knownHosts;
            $cmd[] = '-o';
            $cmd[] = 'GlobalKnownHostsFile=/dev/null';
        }

        if ($this->usesPassword()) {
            $cmd[] = '-o';
            $cmd[] = 'PubkeyAuthentication=no';
        } else {
            $key = $this->keyFile();
            if ($key !== null) {
                $cmd[] = '-i';
                $cmd[] = $key;
            }
            $cmd[] = '-o';
            $cmd[] = 'BatchMode=yes';
        }

        return $this->withTimeout($cmd, 600);
    }

    private function usesPassword(): bool
    {
        return ($this->cfg['auth'] ?? 'key') === 'password';
    }

    private function hostKeyPolicy(): string
    {
        $policy = (string) ($this->cfg['hostkey'] ?? 'accept-new');
        if (!in_array($policy, ['accept-new', 'yes', 'no'], true)) {
            $policy = 'accept-new';
        }

        return $policy;
    }

    private function knownHostsFile(): ?string
    {
        $policy = $this->hostKeyPolicy();
        if ($policy === 'no') {
            return '/dev/null';
        }

        $candidates = [];
        $dataDir = $this->dataDir();
        if ($dataDir !== null) {
            $candidates[] = $dataDir . '/ssh/known_hosts';
        }
        $candidates[] = rtrim(sys_get_temp_dir(), '/') . '/moodlemigrate-known_hosts';

        foreach ($candidates as $file) {
            $dir = dirname($file);
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
                continue;
            }
            @chmod($dir, 0700);
            if (!is_file($file)) {
                $created = @file_put_contents($file, '', LOCK_EX);
                if ($created === false && !is_file($file)) {
                    continue;
                }
            }
            @chmod($file, 0600);
            if (is_file($file) && is_readable($file) && is_writable($file)) {
                return $file;
            }
        }

        throw new \RuntimeException($this->siteLabel() . ': unable to create a writable SSH known_hosts file.');
    }

    private function dataDir(): ?string
    {
        $dataDir = trim((string) ($this->cfg['data_dir'] ?? ''));
        if ($dataDir === '') {
            if (defined('APP_BASE')) {
                $dataDir = APP_BASE . '/data';
            } else {
                return null;
            }
        }

        return rtrim($dataDir, '/');
    }

    private function keyFile(): ?string
    {
        $content = (string) ($this->cfg['key_content'] ?? '');
        if ($content !== '') {
            if ($this->tempKeyFile === null) {
                $path = tempnam(sys_get_temp_dir(), 'mmkey_');
                if ($path === false) {
                    throw new \RuntimeException('Unable to create temporary key file.');
                }
                file_put_contents($path, $content . (str_ends_with($content, "\n") ? '' : "\n"));
                chmod($path, 0600);
                $this->tempKeyFile = $path;
            }

            return $this->tempKeyFile;
        }
        $path = trim((string) ($this->cfg['key_path'] ?? ''));

        return $path === '' ? null : $path;
    }

    private function withTimeout(array $cmd, int $seconds): array
    {
        $timeout = $this->findBinary('timeout');
        if ($timeout === null) {
            return $cmd;
        }
        array_unshift($cmd, $timeout, (string) $seconds);

        return $cmd;
    }

    private function findBinary(string $name): ?string
    {
        $paths = ['/usr/bin/', '/bin/', '/usr/local/bin/'];
        foreach ($paths as $path) {
            if (is_executable($path . $name)) {
                return $path . $name;
            }
        }
        $found = @shell_exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null');
        $found = $found === null ? '' : trim($found);

        return $found === '' ? null : $found;
    }

    /**
     * @param array<int,string> $cmd
     * @return array{0:int,1:string,2:string}
     */
    private function runProcess(array $cmd, int $timeout): array
    {
        $descriptors = [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open($cmd, $descriptors, $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('Unable to start process: ' . implode(' ', array_map('escapeshellarg', $cmd)));
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $start = time();
        $exitCode = null;
        while (true) {
            $status = proc_get_status($process);
            $read = [$pipes[1], $pipes[2]];
            $write = null;
            $except = null;
            if (@stream_select($read, $write, $except, 1) > 0) {
                foreach ($read as $stream) {
                    $chunk = fread($stream, 8192);
                    if ($chunk === false || $chunk === '') {
                        continue;
                    }
                    if ($stream === $pipes[1]) {
                        $stdout .= $chunk;
                    } else {
                        $stderr .= $chunk;
                    }
                }
            }
            if (!$status['running']) {
                if (isset($status['exitcode']) && $status['exitcode'] !== -1) {
                    $exitCode = (int) $status['exitcode'];
                }
                break;
            }
            if ((time() - $start) > $timeout) {
                proc_terminate($process, 9);
                $stderr .= "\nCommand timed out after {$timeout}s";
                break;
            }
        }
        $stdout .= stream_get_contents($pipes[1]) ?: '';
        $stderr .= stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $closed = proc_close($process);
        if ($exitCode === null || $exitCode < 0) {
            $exitCode = $closed;
        }

        return [(int) $exitCode, $stdout, $stderr];
    }
}
