<?php

namespace PsUrlRedirects;

use DomainException;
use RuntimeException;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class RuleStore
{
    public const MAX_RULES = 10000;
    private const GUARD = "<?php http_response_code(404); exit; __halt_compiler();\n";

    public function __construct(private string $directory)
    {
    }

    public function initialize(): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Cannot create redirect storage.');
        }
        if (!is_readable($this->directory) || !is_writable($this->directory)) {
            throw new RuntimeException('Redirect storage needs read and write permissions.');
        }
    }

    public function read(int $shopId): array
    {
        $file = $this->dataFile($shopId);
        clearstatcache(true, $file);
        if (!is_file($file)) {
            return [];
        }

        $contents = @file_get_contents($file);
        if ($contents === false || !str_starts_with($contents, self::GUARD)) {
            throw new RuntimeException('Cannot read redirect storage.');
        }
        $data = json_decode(substr($contents, strlen(self::GUARD)), true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($data) || ($data['version'] ?? null) !== 1 || !is_array($data['rules'] ?? null)) {
            throw new RuntimeException('Unexpected redirect storage format.');
        }

        return $data['rules'];
    }

    public function update(int $shopId, callable $change): void
    {
        $this->initialize();
        $lock = @fopen($this->directory . '/shop-' . $shopId . '.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open redirect storage lock.');
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Cannot lock redirect storage.');
            }

            $existing = $this->read($shopId);
            $rules = $change($existing);
            if (count($rules) > self::MAX_RULES) {
                throw new DomainException('Jeden obchod môže mať najviac 10 000 pravidiel.');
            }
            if ($rules === $existing) {
                return;
            }

            $file = $this->dataFile($shopId);
            $temporary = $this->directory . '/write-' . bin2hex(random_bytes(16)) . '.php';
            $payload = self::GUARD . json_encode(
                ['version' => 1, 'rules' => (object) $rules],
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            );

            try {
                if (@file_put_contents($temporary, $payload) !== strlen($payload) || !@rename($temporary, $file)) {
                    throw new RuntimeException('Cannot save redirect storage.');
                }
            } finally {
                if (is_file($temporary)) {
                    @unlink($temporary);
                }
            }
        } finally {
            fclose($lock);
        }
    }

    private function dataFile(int $shopId): string
    {
        return $this->directory . '/shop-' . $shopId . '.php';
    }
}
