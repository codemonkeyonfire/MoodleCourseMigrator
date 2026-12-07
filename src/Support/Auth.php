<?php

namespace App\Support;

class Auth
{
    private Settings $settings;
    private Config $config;

    public function __construct(Settings $settings, Config $config)
    {
        $this->settings = $settings;
        $this->config = $config;
    }

    public function attempt(string $username, string $password): bool
    {
        $expectedUser = (string) $this->config->get('admin_user', 'admin');
        if (!hash_equals($expectedUser, $username)) {
            return false;
        }

        $hash = $this->settings->get('admin_password_hash')
            ?: (string) $this->config->get('admin_password_hash', '');

        if ($hash === '' || !password_verify($password, $hash)) {
            return false;
        }

        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            $this->settings->set('admin_password_hash', password_hash($password, PASSWORD_DEFAULT));
        }

        session_regenerate_id(true);
        $_SESSION['authenticated'] = true;
        $_SESSION['username'] = $expectedUser;
        $_SESSION['login_at'] = time();

        return true;
    }

    public function check(): bool
    {
        if (empty($_SESSION['authenticated'])) {
            return false;
        }
        $lifetime = (int) $this->config->get('session_lifetime', 28800);
        if (!empty($_SESSION['login_at']) && (time() - (int) $_SESSION['login_at']) > $lifetime) {
            $this->logout();

            return false;
        }

        return true;
    }

    public function user(): ?string
    {
        return $_SESSION['username'] ?? null;
    }

    public function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
    }

    public function changePassword(string $current, string $new): bool
    {
        $hash = $this->settings->get('admin_password_hash')
            ?: (string) $this->config->get('admin_password_hash', '');
        if ($hash === '' || !password_verify($current, $hash)) {
            return false;
        }
        $this->settings->set('admin_password_hash', password_hash($new, PASSWORD_DEFAULT));

        return true;
    }
}
