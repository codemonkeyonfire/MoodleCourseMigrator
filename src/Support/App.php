<?php

namespace App\Support;

class App
{
    public Config $config;
    public Db $db;
    public Crypto $crypto;
    public Settings $settings;
    public Auth $auth;
    public string $dataDir;

    public function __construct(Config $config, Db $db, Crypto $crypto, Settings $settings, Auth $auth, string $dataDir)
    {
        $this->config = $config;
        $this->db = $db;
        $this->crypto = $crypto;
        $this->settings = $settings;
        $this->auth = $auth;
        $this->dataDir = $dataDir;
    }

    public function backupsDir(): string
    {
        $path = $this->dataDir . '/backups';
        if (!is_dir($path) && !@mkdir($path, 0770, true) && !is_dir($path)) {
            throw new \RuntimeException('Unable to create backups directory: ' . $path);
        }

        return $path;
    }

    public function logsDir(): string
    {
        $path = $this->dataDir . '/logs';
        if (!is_dir($path) && !@mkdir($path, 0770, true) && !is_dir($path)) {
            throw new \RuntimeException('Unable to create logs directory: ' . $path);
        }

        return $path;
    }
}
