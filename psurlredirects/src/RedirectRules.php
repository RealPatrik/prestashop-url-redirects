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
    private const MAX_CHAIN_STEPS = 10000;

    private array $hosts;
    private string $basePath;
    private string $origin;

    public function __construct(array $domains, string $baseUri, string $baseUrl, private ?CatalogTargets $catalog = null)
    {
        $this->hosts = array_unique(array_map(static function (string $domain): string {
            return self::authority(parse_url('http://' . $domain) ?: []);
        }, array_filter($domains)));
        $this->basePath = rtrim(self::normalizePath($baseUri ?: '/'), '/');
        $this->origin = rtrim($baseUrl, '/');
    }

    public function makeRule(
        string $source,
        string $target,
        string $status,
        string $active,
        string $forwardQuery = '0',
        string $targetType = 'url',
        string $targetId = ''
    ): array {
        $source = $this->sourceKey($source);
        $catalogTarget = [];
        if ($targetType === 'url') {
            $target = self::build(self::parse($target));
        } else {
            if (!isset(CatalogTargets::TYPES[$targetType]) || !ctype_digit($targetId) || (int) $targetId < 1) {
                throw new DomainException('Vyberte položku z výsledkov vyhľadávania v katalógu.');
            }
            $target = trim($target, ' ');
            if ($target !== '') {
                if ($target[0] !== '?' && $target[0] !== '#') {
                    throw new DomainException('Parametre alebo kotva cieľa musia začínať znakom ? alebo #.');
                }
                $target = substr(self::build(self::parse('/' . $target)), 1);
            }
            $catalogTarget = ['target_type' => $targetType, 'target_id' => (int) $targetId];
        }

        if (!isset(self::STATUSES[$status])) {
            throw new DomainException('Vyberte jeden z podporovaných HTTP kódov.');
        }
        if (!in_array($active, ['0', '1'], true)) {
            throw new DomainException('Stav musí byť 1 (aktívne) alebo 0 (neaktívne).');
        }
        if (!in_array($forwardQuery, ['0', '1'], true)) {
            throw new DomainException('Prenos parametrov musí byť 1 (zapnutý) alebo 0 (vypnutý).');
        }

        return [$source, [
            'target' => $target,
            'status' => (int) $status,
            'active' => $active === '1',
            'forward_query' => $forwardQuery === '1',
        ] + $catalogTarget];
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
            $request = $this->matchedRequest($rules, $this->sourceKey($requestUri));
            $firstRule = null;
            $visited = [];
            // Parameters can select a different rule at the next hop.
            while ($request !== null) {
                [$key, $source] = $request;
                if (isset($visited[$key]) || count($visited) >= self::MAX_CHAIN_STEPS) {
                    return null;
                }
                $visited[$key] = true;
                $target = $this->resolveTarget($rules[$source], $key);
                $firstRule ??= ['target' => self::build($target)] + $rules[$source];
                $request = $this->matchedRequest($rules, $this->localKey($target));
            }

            return $firstRule;
        } catch (DomainException $exception) {
            return null;
        }
    }

    public function targetGroup(string $target): string
    {
        return $target[0] === '/' ? $this->origin . $target : $target;
    }

    public function targetUrl(array $rule, ?string $requestKey = null): ?string
    {
        $parts = $this->configuredTarget($rule, $requestKey);

        return $parts === null ? null : self::build($parts);
    }

    public function analyze(array $rules): array
    {
        $nextSources = [];
        $depth = [];
        $cycle = [];
        foreach ($rules as $source => $rule) {
            if (!$rule['active']) {
                continue;
            }

            $path = [];
            $request = $this->matchedRequest($rules, $source);
            while ($request !== null) {
                [$key, $matchedSource] = $request;
                if (isset($depth[$key]) || isset($path[$key])) {
                    break;
                }
                if (count($path) >= self::MAX_CHAIN_STEPS) {
                    throw new DomainException('Reťazec presmerovaní má viac ako 10 000 krokov.');
                }
                $path[$key] = count($path);
                $target = $this->resolveTarget($rules[$matchedSource], $key);
                $request = $this->matchedRequest($rules, $this->localKey($target));
                if ($request !== null) {
                    $nextSources[$key] = $request[1];
                }
            }

            $cursor = $request[0] ?? null;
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
            'chains' => array_intersect_key($nextSources, $rules),
            'depth' => array_intersect_key($depth, $rules),
        ];
    }

    public static function version(array $rule): string
    {
        return hash('sha256', json_encode($rule, JSON_THROW_ON_ERROR));
    }

    private function matchedRequest(array $rules, ?string $key): ?array
    {
        if ($key === null) {
            return null;
        }
        $source = self::matchingSource($rules, $key);
        if ($source === null) {
            return null;
        }

        $rule = $rules[$source];
        if (isset($rule['target_type'])) {
            return $this->configuredTarget($rule, $key) === null ? null : [$key, $source];
        }

        // Rules with fixed targets share the same result for every query.
        return [empty($rule['forward_query']) ? $source : $key, $source];
    }

    private function configuredTarget(array $rule, ?string $requestKey): ?array
    {
        if (!isset($rule['target_type'])) {
            return self::parse($rule['target']);
        }

        $url = $this->catalog?->url($rule['target_type'], $rule['target_id'], $requestKey);
        if ($url === null) {
            return null;
        }
        $target = self::parse($url);
        if ($rule['target'] !== '') {
            $suffix = self::parse('/' . $rule['target']);
            if (isset($suffix['query'])) {
                $target['query'] = self::mergeQuery($target['query'] ?? '', $suffix['query']);
            }
            if (isset($suffix['fragment'])) {
                $target['fragment'] = $suffix['fragment'];
            }
        }

        return strlen(self::build($target)) <= self::MAX_URL_BYTES ? $target : null;
    }

    private function resolveTarget(array $rule, string $requestKey): array
    {
        $target = $this->configuredTarget($rule, $requestKey);
        if (empty($rule['forward_query'])) {
            return $target;
        }
        $query = explode('?', $requestKey, 2)[1] ?? '';
        if ($query === '') {
            return $target;
        }

        $merged = $target;
        $merged['query'] = self::mergeQuery($target['query'] ?? '', $query);
        if ($merged['query'] === '') {
            return $target;
        }

        return strlen(self::build($merged)) <= self::MAX_URL_BYTES ? $merged : $target;
    }

    private static function mergeQuery(string $targetQuery, string $query): string
    {
        $definedNames = [];
        foreach (explode('&', $targetQuery) as $parameter) {
            if ($parameter !== '') {
                $definedNames[self::parameterName($parameter)] = true;
            }
        }

        $forwarded = [];
        foreach (explode('&', $query) as $parameter) {
            if ($parameter !== '' && !isset($definedNames[self::parameterName($parameter)])) {
                $forwarded[] = $parameter;
            }
        }
        if (!$forwarded) {
            return $targetQuery;
        }

        return ($targetQuery === '' ? '' : $targetQuery . '&') . implode('&', $forwarded);
    }

    private static function parameterName(string $parameter): string
    {
        return urldecode(explode('=', $parameter, 2)[0]);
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
