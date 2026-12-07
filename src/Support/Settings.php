<?php

namespace App\Support;

class Settings
{
    private Db $db;
    private Crypto $crypto;

    public function __construct(Db $db, Crypto $crypto)
    {
        $this->db = $db;
        $this->crypto = $crypto;
    }

    public static function isSecretKey(string $key): bool
    {
        foreach (['_password', '_key_content', '_passphrase'] as $suffix) {
            if (str_ends_with($key, $suffix)) {
                return true;
            }
        }

        return false;
    }

    public function raw(string $key): ?string
    {
        $stmt = $this->db->pdo()->prepare('SELECT value FROM settings WHERE key = ?');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    public function get(string $key, ?string $default = null): ?string
    {
        $value = $this->raw($key);
        if ($value === null) {
            return $default;
        }
        if (self::isSecretKey($key)) {
            return $this->crypto->decrypt($value);
        }

        return $value;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->get($key);
        if ($value === null) {
            return $default;
        }

        return in_array($value, ['1', 'true', 'yes', 'on'], true);
    }

    public function int(string $key, int $default = 0): int
    {
        $value = $this->get($key);

        return $value === null || $value === '' ? $default : (int) $value;
    }

    public function set(string $key, ?string $value): void
    {
        $now = gmdate('c');
        $stored = $value ?? '';
        if (self::isSecretKey($key) && $stored !== '') {
            $stored = $this->crypto->encrypt($stored);
        }
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO settings (key, value, updated_at) VALUES (?, ?, ?)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at'
        );
        $stmt->execute([$key, $stored, $now]);
    }

    public function setMany(array $values): void
    {
        $this->db->pdo()->beginTransaction();
        try {
            foreach ($values as $key => $value) {
                $this->set($key, is_bool($value) ? ($value ? '1' : '0') : (string) $value);
            }
            $this->db->pdo()->commit();
        } catch (\Throwable $e) {
            $this->db->pdo()->rollBack();
            throw $e;
        }
    }

    /**
     * Values that may be stored encrypted but should be left untouched when the
     * submitted form field is empty (so users don't have to re-enter secrets).
     */
    public function setSecretIfProvided(string $key, ?string $value): void
    {
        if ($value !== null && $value !== '') {
            $this->set($key, $value);
        }
    }

    public function site(string $which): array
    {
        $prefix = $which . '_';

        return [
            'which' => $which,
            'label' => $which === 'source' ? 'Source (Moodle 3.8)' : 'Target (Moodle 5.3.1)',
            'host' => (string) $this->get($prefix . 'host', ''),
            'port' => $this->int($prefix . 'port', 22),
            'user' => (string) $this->get($prefix . 'user', ''),
            'moodle_dir' => rtrim((string) $this->get($prefix . 'moodle_dir', ''), '/'),
            'config_path' => (string) $this->get($prefix . 'config_path', ''),
            'php' => (string) $this->get($prefix . 'php', 'php'),
            'temp_dir' => rtrim((string) $this->get($prefix . 'temp_dir', '/tmp'), '/'),
            'auth' => (string) $this->get($prefix . 'auth', 'key'),
            'key_path' => (string) $this->get($prefix . 'key_path', ''),
            'key_content' => (string) $this->get($prefix . 'key_content', ''),
            'password' => (string) $this->get($prefix . 'password', ''),
            'run_as' => (string) $this->get($prefix . 'run_as', ''),
            'sudo' => $this->bool($prefix . 'sudo', false),
            'hostkey' => (string) $this->get($prefix . 'hostkey', 'accept-new'),
        ];
    }

    public function globalOptions(): array
    {
        return [
            'target_categoryid' => $this->int('target_categoryid', 0),
            'overwrite' => $this->bool('overwrite', true),
            'keep_course_id' => $this->bool('keep_course_id', false),
            'safety_backup' => $this->bool('safety_backup', true),
            'keep_backups' => $this->bool('keep_backups', false),
        ];
    }
}
