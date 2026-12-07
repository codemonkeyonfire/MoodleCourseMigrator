<?php

namespace App\Support;

class Config
{
    private array $values;

    public function __construct(array $values)
    {
        $this->values = $values;
    }

    public static function load(string $path): self
    {
        if (!is_file($path)) {
            throw new \RuntimeException('Configuration file not found: ' . $path);
        }

        $values = require $path;
        if (!is_array($values)) {
            throw new \RuntimeException('Configuration file must return an array.');
        }

        return new self($values);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    public function all(): array
    {
        return $this->values;
    }
}
