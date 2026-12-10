<?php

namespace PsUrlRedirects;

use DomainException;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class RedirectRules
{
    public const STATUSES = [
        301 => '301 – Trvalé presmerovanie',
        302 => '302 – Dočasné presmerovanie',
        303 => '303 – Zobraziť inú stránku',
        307 => '307 – Dočasné, zachová HTTP metódu',
        308 => '308 – Trvalé, zachová HTTP metódu',
    ];

    private const MAX_URL_BYTES = 4096;

    private array $hosts;
    private string $basePath;
    private string $origin;

    public function __construct(array $domains, string $baseUri, string $baseUrl)
    {
        $this->hosts = array_unique(array_map(static function (string $domain): string {
            return self::authority(parse_url('http://' . $domain) ?: []);
        }, array_filter($domains)));
        $this->basePath = rtrim(self::normalizePath($baseUri ?: '/'), '/');
        $this->origin = rtrim($baseUrl, '/');
    }

    public function makeRule(string $source, string $target, string $status, string $active): array
    {
        $source = $this->sourceKey($source);
        $parts = self::parse($target);
        $target = self::build($parts);

        if (!isset(self::STATUSES[$status])) {
            throw new DomainException('Vyberte jeden z podporovaných HTTP kódov.');
        }
        if (!in_array($active, ['0', '1'], true)) {
            throw new DomainException('Stav musí byť 1 (aktívne) alebo 0 (neaktívne).');
        }

        return [$source, ['target' => $target, 'status' => (int) $status, 'active' => $active === '1']];
    }

    public function sourceKey(string $value): string
    {
        $parts = self::parse($value);
        if (isset($parts['fragment'])) {
            throw new DomainException('Zdrojová URL nemôže obsahovať kotvu (#).');
        }

        $key = $this->localKey($parts);
        if ($key === null) {
            throw new DomainException('Zdrojová URL musí patriť do vybraného obchodu.');
        }

        return $key;
    }

    public function match(array $rules, string $requestUri): ?array
    {
        if (substr($requestUri, 0, 1) !== '/') {
            return null;
        }
        try {
            $source = self::matchingSource($rules, $this->sourceKey($requestUri));
            if ($source === null) {
                return null;
            }

            // Shop domains may have changed since validation in the administration.
            $visited = [];
            $next = $source;
            while ($next !== null) {
                if (isset($visited[$next])) {
                    return null;
                }
                $visited[$next] = true;
                $next = $this->nextSource($rules, $rules[$next]['target']);
            }

            return $rules[$source];
        } catch (DomainException $exception) {
            return null;
        }
    }

    public function targetGroup(string $target): string
    {
        return $target[0] === '/' ? $this->origin . $target : $target;
    }

    public function analyze(array $rules): array
    {
        $nextSources = [];
        foreach ($rules as $source => $rule) {
            if ($rule['active']) {
                $nextSources[$source] = $this->nextSource($rules, $rule['target']);
            }
        }

        $depth = [];
        $cycle = [];
        foreach (array_keys($nextSources) as $source) {
            $path = [];
            $cursor = $source;
            while ($cursor !== null && !isset($depth[$cursor]) && !isset($path[$cursor])) {
                $path[$cursor] = count($path);
                $cursor = $nextSources[$cursor];
            }

            if ($cursor !== null && isset($path[$cursor])) {
                $cycle = array_slice(array_keys($path), $path[$cursor]);
                $cycle[] = $cursor;
                break;
            }

            $remaining = $cursor === null ? 0 : $depth[$cursor];
            foreach (array_reverse(array_keys($path)) as $member) {
                $depth[$member] = ++$remaining;
            }
        }

        return [
            'cycle' => $cycle,
            'chains' => array_filter($nextSources, static fn (?string $next): bool => $next !== null),
            'depth' => $depth,
        ];
    }

    public static function version(array $rule): string
    {
        return hash('sha256', json_encode($rule, JSON_THROW_ON_ERROR));
    }

    private function nextSource(array $rules, string $target): ?string
    {
        $key = $this->localKey(self::parse($target));

        return $key === null ? null : self::matchingSource($rules, $key);
    }

    private static function matchingSource(array $rules, string $key): ?string
    {
        if (!empty($rules[$key]['active'])) {
            return $key;
        }
        $path = explode('?', $key, 2)[0];

        return !empty($rules[$path]['active']) ? $path : null;
    }

    private function localKey(array $parts): ?string
    {
        if (isset($parts['host']) && !in_array(self::authority($parts), $this->hosts, true)) {
            return null;
        }

        $path = $parts['path'];
        if ($path !== $this->basePath && strpos($path, $this->basePath . '/') !== 0) {
            return null;
        }

        return $path . (isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '');
    }

    private static function parse(string $value): array
    {
        $value = trim($value, ' ');
        if ($value === '' || strlen($value) > self::MAX_URL_BYTES
            || preg_match('/[\x00-\x20\x7f]/', $value) || strpos($value, '\\') !== false
            || preg_match('/%(?![\da-fA-F]{2})/', $value)
            || !preg_match('//u', $value)
        ) {
            throw new DomainException('Zadajte platnú URL bez medzier, najviac 4096 bajtov. Medzery použite ako %20.');
        }

        $relative = $value[0] === '/' && substr($value, 0, 2) !== '//';
        $parts = parse_url($value);
        if ($parts === false || (!$relative && !preg_match('~^https?://~i', $value))) {
            throw new DomainException('Použite cestu začínajúcu lomkou alebo úplnú URL s http:// alebo https://.');
        }
        if (!$relative) {
            if (empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
                throw new DomainException('Úplná URL vyžaduje platnú doménu a nesmie obsahovať prihlasovacie údaje.');
            }
            $host = strtolower($parts['host']);
            if (preg_match('/[^\x00-\x7f]/', $host) && function_exists('idn_to_ascii')) {
                $host = idn_to_ascii($host);
            }
            if (!$host || (!filter_var(trim($host, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
                && !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))
            ) {
                throw new DomainException('Doména v URL je neplatná.');
            }
            $parts['host'] = $host;
            $parts['scheme'] = strtolower($parts['scheme']);
        }

        $parts['path'] = self::normalizePath($parts['path'] ?? '/');
        if (preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $parts['path'])) {
            throw new DomainException('Cesta URL nemôže obsahovať segmenty „.“ alebo „..“.');
        }
        foreach (['query', 'fragment'] as $component) {
            if (isset($parts[$component])) {
                $parts[$component] = self::encodeComponent($parts[$component]);
                if ($component === 'query') {
                    $parts[$component] = str_replace("'", '%27', $parts[$component]);
                }
            }
        }
        if (strlen(self::build($parts)) > self::MAX_URL_BYTES) {
            throw new DomainException('Zakódovaná URL môže mať najviac 4096 bajtov.');
        }

        return $parts;
    }

    private static function normalizePath(string $path): string
    {
        $path = self::encodeComponent($path);

        return preg_replace_callback('/%[0-9a-f]{2}/i', static function (array $match): string {
            $character = rawurldecode($match[0]);

            return preg_match('/^[a-z0-9._~-]$/iD', $character) ? $character : strtoupper($match[0]);
        }, $path);
    }

    private static function encodeComponent(string $value): string
    {
        return preg_replace_callback('/[^a-z0-9._~!$&\x27()*+,;=:@\/?%\[\]#-]/i', static function (array $match): string {
            return rawurlencode($match[0]);
        }, $value);
    }

    private static function authority(array $parts): string
    {
        $scheme = strtolower($parts['scheme'] ?? 'http');
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        $defaultPort = $scheme === 'https' ? 443 : 80;

        return strtolower($parts['host'] ?? '') . ($port === $defaultPort ? '' : ':' . $port);
    }

    private static function build(array $parts): string
    {
        $origin = isset($parts['host']) ? $parts['scheme'] . '://' . self::authority($parts) : '';

        return $origin . $parts['path']
            . (isset($parts['query']) ? '?' . $parts['query'] : '')
            . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
    }
}
