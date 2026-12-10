<?php

use PsUrlRedirects\CatalogTargets;
use PsUrlRedirects\RedirectCsv;
use PsUrlRedirects\RedirectRules;
use PsUrlRedirects\RuleStore;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Symfony\Component\Security\Csrf\TokenStorage\SessionTokenStorage;

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/src/RedirectRules.php';
require_once __DIR__ . '/src/RuleStore.php';
require_once __DIR__ . '/src/RedirectCsv.php';
require_once __DIR__ . '/src/CatalogTargets.php';

class PsUrlRedirects extends Module
{
    private const PAGE_SIZE = 50;
    private const MAX_IMPORT_MESSAGES = 100;
    private const TABS = [
        'add' => 'Pridať nové presmerovanie',
        'rules' => 'Pravidlá presmerovania',
        'csv' => 'Import a export',
    ];

    public function __construct()
    {
        $this->name = 'psurlredirects';
        $this->version = '0.1.3';
        $this->author = 'Patrik Kramár';
        $this->tab = 'seo';
        $this->bootstrap = true;
        $this->need_instance = 0;
        $this->ps_versions_compliancy = ['min' => '9.0.0', 'max' => '9.99.99'];
        parent::__construct();

        $this->displayName = 'Presmerovania URL';
        $this->description = 'Správa presmerovaní, import a export CSV a kontrola reťazcov.';
        $this->confirmUninstall = 'Odinštalovaním sa presmerovania vypnú. Súbory s pravidlami zostanú uložené.';
    }

    public function install()
    {
        try {
            $this->store()->initialize();
        } catch (RuntimeException $exception) {
            $this->_errors[] = 'Úložisko pravidiel sa nedá vytvoriť. Skontrolujte právo na zápis do priečinka var.';

            return false;
        }

        if (!parent::install()) {
            return false;
        }
        if (!$this->registerHook('actionDispatcherBefore')) {
            parent::uninstall();

            return false;
        }

        return true;
    }

    public function hookActionDispatcherBefore(array $params): void
    {
        if (defined('_PS_ADMIN_DIR_') || headers_sent()
            || !in_array($params['controller_type'] ?? null, [Dispatcher::FC_FRONT, Dispatcher::FC_MODULE], true)
            || !in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)
        ) {
            return;
        }

        $shop = $this->context->shop;
        try {
            $rules = $this->store()->read((int) $shop->id);
            if (!$rules) {
                return;
            }

            $rule = $this->ruleEngine($shop)->match($rules, $_SERVER['REQUEST_URI'] ?? '');
            if ($rule !== null) {
                header('Location: ' . $rule['target'], true, $rule['status']);
                header('Cache-Control: no-store');
                exit;
            }
        } catch (RuntimeException | JsonException | PrestaShopException $exception) {
            error_log('psurlredirects: ' . $exception->getMessage());
        }
    }

    public function getContent()
    {
        if (empty($this->context->employee->id) || !$this->context->employee->isLoggedBack()
            || !$this->getPermission('configure')
        ) {
            return $this->displayError('Na správu presmerovaní nemáte oprávnenie.');
        }
        if (Shop::isFeatureActive() && Shop::getContext() !== Shop::CONTEXT_SHOP) {
            return $this->displayWarning('V hornej lište vyberte konkrétny obchod, ktorého presmerovania chcete spravovať.');
        }

        $shop = $this->context->shop;
        $shopId = Shop::isFeatureActive() ? (int) Shop::getContextShopID() : (int) $shop->id;
        if ($shopId !== (int) $shop->id) {
            $shop = new Shop($shopId);
        }

        $store = $this->store();
        $catalog = new CatalogTargets($this->context->link, $shop, (int) $this->context->language->id);
        $engine = $this->ruleEngine($shop, $catalog);
        $url = $this->context->link->getAdminLink('AdminModules', true, [], ['configure' => $this->name]);
        $tab = $this->query('psur_tab');
        if (!isset(self::TABS[$tab])) {
            $legacyRuleParams = ['psur_edit', 'psur_view', 'psur_search', 'psur_target', 'psur_page', 'psur_notice'];
            $tab = array_intersect($legacyRuleParams, array_keys($_GET)) ? 'rules' : 'add';
        }
        $tabs = [];
        foreach (self::TABS as $key => $label) {
            $tabs[$key] = ['label' => $label, 'url' => $this->link($url, ['psur_tab' => $key])];
        }
        $rulesUrl = $tabs['rules']['url'];
        $edit = $tab === 'rules' ? $this->query('psur_edit') : '';
        $csrf = new CsrfTokenManager(null, new SessionTokenStorage($this->get('request_stack')));
        $tokenId = $this->name . ':' . $shopId . ':' . (int) $this->context->employee->id;
        $alerts = [];
        $form = [
            'source' => '', 'target' => '', 'status' => '301', 'active' => '1', 'forward_query' => '0',
            'target_type' => 'url', 'target_id' => '', 'catalog_suffix' => '', 'original' => '', 'version' => '',
        ];
        $rules = [];
        $available = true;
        $imported = 0;
        $deleting = false;

        try {
            $store->initialize();
            if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['psur_action'])) {
                if (!$csrf->isTokenValid(new CsrfToken($tokenId, $this->post('psur_token')))) {
                    throw new DomainException('Platnosť formulára vypršala alebo sa zmenil vybraný obchod. Obnovte stránku.');
                }

                switch ($this->post('psur_action')) {
                    case 'save':
                    case 'delete':
                        foreach (array_keys($form) as $field) {
                            $form[$field] = $this->post($field);
                        }
                        if ($form['forward_query'] === '') {
                            $form['forward_query'] = '0';
                        }
                        if ($form['target_type'] === '') {
                            $form['target_type'] = 'url';
                        }
                        $deleting = $this->post('psur_action') === 'delete';
                        $edit = $form['original'];
                        $tab = $edit !== '' || $deleting ? 'rules' : 'add';
                        $store->update($shopId, fn (array $rules): array => $this->changeRule($rules, $engine, $form, $deleting));
                        $notice = $deleting ? 'deleted' : 'saved';
                        header('Location: ' . $this->link($rulesUrl, ['psur_notice' => $notice]), true, 303);
                        exit;

                    case 'import':
                        $tab = 'csv';
                        $imported = $this->import($store, $shopId, $engine, $alerts);
                        break;

                    case 'catalog_search':
                        $items = $catalog->search($this->post('target_type'), $this->post('catalog_search'));
                        header('Content-Type: application/json; charset=UTF-8');
                        header('Cache-Control: no-store');
                        echo json_encode($items, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
                        exit;

                    case 'export':
                    case 'example':
                        $tab = 'csv';
                        $example = $this->post('psur_action') === 'example';
                        $basePath = rtrim($shop->getBaseURI(), '/');
                        $this->downloadCsv($shopId, $example ? [
                            $basePath . '/stara-stranka' => [
                                'target' => $basePath . '/nova-stranka?utm_source=archiv&lang=sk',
                                'status' => 301,
                                'active' => true,
                                'forward_query' => true,
                            ],
                        ] : $store->read($shopId), $example);
                        break;

                    default:
                        throw new DomainException('Neznáma akcia.');
                }
            }

            $notice = $this->query('psur_notice');
            if ($notice === 'saved' || $notice === 'deleted') {
                $alerts[] = ['kind' => 'success', 'text' => $notice === 'saved' ? 'Presmerovanie bolo uložené.' : 'Presmerovanie bolo odstránené.'];
            }
        } catch (DomainException $exception) {
            $alerts[] = ['kind' => 'danger', 'text' => $exception->getMessage()];
        } catch (RuntimeException | JsonException | PrestaShopException $exception) {
            error_log('psurlredirects: ' . $exception->getMessage());
            $alerts[] = ['kind' => 'danger', 'text' => 'Zápis alebo čítanie pravidiel zlyhalo. Skontrolujte priečinok var/psurlredirects a záznamy PHP.'];
        }

        $analysis = ['chains' => [], 'cycle' => [], 'depth' => []];
        try {
            $rules = $store->read($shopId);
            if ($tab === 'rules' || $imported > 0) {
                $analysis = $engine->analyze($rules);
            }
        } catch (RuntimeException | JsonException | DomainException | PrestaShopException $exception) {
            error_log('psurlredirects: ' . $exception->getMessage());
            $available = false;
            $alerts[] = ['kind' => 'danger', 'text' => 'Uložené pravidlá sa nedajú bezpečne načítať.'];
        }

        if ($analysis['cycle']) {
            $alerts[] = ['kind' => 'danger', 'text' => $this->cycleMessage($analysis['cycle'], 'Zistená slučka presmerovaní.')];
        }
        if ($edit !== '' && ($form['original'] === '' || $deleting) && isset($rules[$edit])) {
            $form = $rules[$edit] + [
                'source' => $edit,
                'original' => $edit,
                'version' => RedirectRules::version($rules[$edit]),
                'forward_query' => false,
                'target_type' => 'url',
                'target_id' => '',
                'catalog_suffix' => '',
            ];
            if ($form['target_type'] !== 'url') {
                $form['catalog_suffix'] = $form['target'];
                $form['target'] = '';
            }
        } elseif ($available && $edit !== '' && $form['original'] === '' && !isset($rules[$edit])) {
            $alerts[] = ['kind' => 'warning', 'text' => 'Pravidlo sa už v zozname nenachádza.'];
        }

        $editing = $tab === 'rules' && $form['original'] !== '';
        $listing = $tab === 'rules' && !$editing && $available
            ? $this->listing($rules, $analysis, $engine, $rulesUrl) : [];
        $actionUrl = $editing ? $this->link($rulesUrl, ['psur_edit' => $form['original']]) : $tabs[$tab]['url'];
        $selection = '';
        if (isset(CatalogTargets::TYPES[$form['target_type']]) && (int) $form['target_id'] > 0) {
            $item = $catalog->item($form['target_type'], (int) $form['target_id'])
                ?? $catalog->item($form['target_type'], (int) $form['target_id'], $form['source']);
            $selection = $item ? $item['name'] . ($item['reference'] !== '' ? ' · ' . $item['reference'] : '') : 'Nedostupná položka';
            $selection .= ' · #' . (int) $form['target_id'];
        }
        $this->context->smarty->assign($listing + [
            'psur_tabs' => $tabs,
            'psur_tab' => $tab,
            'psur_editing' => $editing,
            'psur_action_url' => $actionUrl,
            'psur_catalog_types' => ['url' => 'Ručne zadaná URL'] + CatalogTargets::TYPES,
            'psur_catalog_selection' => $selection,
            'psur_catalog_script' => $this->getPathUri() . 'views/js/catalog.js?v=' . $this->version,
            'psur_token' => $csrf->getToken($tokenId)->getValue(),
            'psur_shop_name' => Shop::isFeatureActive() ? $shop->name : '',
            'psur_shop_path' => $shop->getBaseURI() ?: '/',
            'psur_alerts' => $alerts,
            'psur_statuses' => RedirectRules::STATUSES,
            'psur_form' => $form,
            'psur_chains' => array_slice($analysis['chains'], 0, 10, true),
            'psur_chain_count' => count($analysis['chains']),
            'psur_available' => $available,
        ]);

        return $this->display(__FILE__, 'views/templates/admin/configure.tpl');
    }

    private function changeRule(array $rules, RedirectRules $engine, array $form, bool $deleting): array
    {
        $original = $form['original'];
        if ($original !== '') {
            if (!isset($rules[$original]) || !hash_equals(RedirectRules::version($rules[$original]), $form['version'])) {
                throw new DomainException('Pravidlo sa od otvorenia formulára zmenilo alebo zmazalo. Otvorte ho znova zo zoznamu.');
            }
        }

        if ($deleting) {
            if ($original === '' || $this->post('confirm_delete') !== '1') {
                throw new DomainException('Potvrďte odstránenie pravidla.');
            }
            unset($rules[$original]);
        } else {
            [$source, $rule] = $engine->makeRule(
                $form['source'],
                $form['target_type'] === 'url' ? $form['target'] : $form['catalog_suffix'],
                $form['status'],
                $form['active'],
                $form['forward_query'],
                $form['target_type'],
                $form['target_id']
            );
            $previous = $rules[$original] ?? [];
            $disablingUnavailable = !$rule['active'] && $source === $original
                && ($previous['target_type'] ?? null) === ($rule['target_type'] ?? null)
                && ($previous['target_id'] ?? null) === ($rule['target_id'] ?? null);
            if (!$disablingUnavailable) {
                $this->validateTarget($engine, $source, $rule);
            }
            if ($source !== $original && isset($rules[$source])) {
                throw new DomainException('Duplicitný zdroj ' . $source . ' už má pravidlo. Upravte existujúce pravidlo.');
            }
            unset($rules[$original]);
            $rules[$source] = $rule;
        }

        $this->validateGraph($rules, $engine);

        return $rules;
    }

    private function import(RuleStore $store, int $shopId, RedirectRules $engine, array &$alerts): int
    {
        $upload = $_FILES['psur_csv'] ?? [];
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_INI_SIZE
            || ($upload['size'] ?? 0) > RedirectCsv::MAX_BYTES
        ) {
            throw new DomainException('CSV prekračuje povolenú veľkosť. Modul podporuje najviac 5 MB.');
        }
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])
        ) {
            throw new DomainException('Vyberte CSV súbor na import.');
        }

        $added = 0;
        $skipped = 0;
        $details = [];
        $store->update($shopId, function (array $rules) use ($upload, $engine, &$added, &$skipped, &$details): array {
            foreach (RedirectCsv::read($upload['tmp_name']) as $row => $values) {
                try {
                    if ($values === null) {
                        throw new DomainException('Nesprávny počet stĺpcov.');
                    }
                    [$source, $rule] = $engine->makeRule(
                        (string) $values['source'],
                        (string) $values['target'],
                        trim((string) ($values['status'] ?? '')) === '' ? '301' : trim($values['status']),
                        trim((string) ($values['active'] ?? '')) === '' ? '1' : trim($values['active']),
                        trim((string) ($values['forward_query'] ?? '')) === '' ? '0' : trim($values['forward_query']),
                        trim((string) ($values['target_type'] ?? '')) ?: 'url',
                        trim((string) ($values['target_id'] ?? ''))
                    );
                    if (isset($rules[$source])) {
                        throw new DomainException('Duplicitný zdroj ' . $source . ' už má pravidlo.');
                    }
                    $this->validateTarget($engine, $source, $rule);

                    $rules[$source] = $rule;
                    ++$added;
                } catch (DomainException $exception) {
                    ++$skipped;
                    if (count($details) < self::MAX_IMPORT_MESSAGES) {
                        $details[] = 'Záznam ' . $row . ' – ' . $exception->getMessage();
                    }
                }
            }
            $this->validateGraph($rules, $engine);

            return $rules;
        });

        $summary = 'Importované pravidlá: ' . $added . '. Preskočené záznamy: ' . $skipped . '.';
        if ($skipped > count($details)) {
            $summary .= ' Zobrazuje sa prvých ' . count($details) . ' hlásení.';
        }
        $alerts[] = ['kind' => $skipped ? 'warning' : 'success', 'text' => $summary, 'details' => $details];

        return $added;
    }

    private function validateGraph(array $rules, RedirectRules $engine): void
    {
        $cycle = $engine->analyze($rules)['cycle'];
        if ($cycle) {
            throw new DomainException($this->cycleMessage($cycle, 'Zistená slučka presmerovaní. Zmeny sa neuložili.'));
        }
    }

    private function validateTarget(RedirectRules $engine, string $source, array $rule): void
    {
        if (isset($rule['target_type']) && $engine->targetUrl($rule, $source) === null) {
            throw new DomainException('Vybraná položka katalógu nemá dostupnú URL pre tento obchod a jazyk.');
        }
    }

    private function cycleMessage(array $cycle, string $message): string
    {
        $segments = array_slice($cycle, 0, 6);
        if (count($cycle) > count($segments)) {
            $segments[] = '…';
        }

        return $message . ' ' . implode(' → ', $segments);
    }

    private function downloadCsv(int $shopId, array $rules, bool $example): void
    {
        $filename = $example ? 'vzor-presmerovani.csv' : 'presmerovania-obchod-' . $shopId . '.csv';
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        $stream = fopen('php://output', 'wb');
        RedirectCsv::write($stream, $rules);
        fclose($stream);
        exit;
    }

    private function listing(array $rules, array $analysis, RedirectRules $engine, string $url): array
    {
        $search = mb_substr($this->query('psur_search'), 0, 4096);
        $target = $this->query('psur_target');
        $grouped = $target === '' && $this->query('psur_view') === 'targets';
        $params = ['psur_view' => $grouped ? 'targets' : 'rules', 'psur_search' => $search, 'psur_target' => $target];
        $list = [];
        ksort($rules, SORT_STRING);
        foreach ($rules as $source => $rule) {
            $catalogTarget = isset($rule['target_type']);
            $resolved = $catalogTarget ? $engine->targetUrl($rule, $source) : $rule['target'];
            $label = $catalogTarget ? CatalogTargets::TYPES[$rule['target_type']] . ' #' . $rule['target_id'] : '';
            $group = $resolved === null ? 'Nedostupný cieľ · ' . $label : $engine->targetGroup($resolved);
            if (($target !== '' && $target !== $group)
                || ($search !== '' && mb_stripos($source, $search) === false && mb_stripos($group, $search) === false
                    && mb_stripos($label, $search) === false)
            ) {
                continue;
            }

            if ($grouped) {
                $list[$group] ??= ['target' => $group, 'count' => 0, 'active' => 0];
                ++$list[$group]['count'];
                $list[$group]['active'] += (int) $rule['active'];
            } else {
                $list[] = [
                    'target' => $resolved ?? 'Nedostupný cieľ',
                    'catalog_label' => $label,
                    'source' => $source,
                    'depth' => $analysis['depth'][$source] ?? 0,
                ] + $rule;
            }
        }
        if ($grouped) {
            ksort($list, SORT_STRING);
        }

        $count = count($list);
        $pages = max(1, (int) ceil($count / self::PAGE_SIZE));
        $page = max(1, min($pages, (int) $this->query('psur_page')));
        $rows = array_slice($list, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        foreach ($rows as &$row) {
            $row['link'] = $grouped
                ? $this->link($url, ['psur_target' => $row['target']])
                : $this->link($url, ['psur_edit' => $row['source']]);
        }
        unset($row);

        parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $routeParams);
        $filterFields = $routeParams + ['psur_view' => $params['psur_view'], 'psur_target' => $target];

        return [
            'psur_rows' => $rows,
            'psur_grouped' => $grouped,
            'psur_group_target' => $target,
            'psur_search' => $search,
            'psur_filter_url' => explode('?', $url, 2)[0],
            'psur_filter_fields' => $filterFields,
            'psur_rules_url' => $this->link($url, ['psur_search' => $search]),
            'psur_targets_url' => $this->link($url, ['psur_view' => 'targets', 'psur_search' => $search]),
            'psur_page' => $page,
            'psur_pages' => $pages,
            'psur_prev' => $page > 1 ? $this->link($url, $params + ['psur_page' => $page - 1]) : '',
            'psur_next' => $page < $pages ? $this->link($url, $params + ['psur_page' => $page + 1]) : '',
        ];
    }

    private function link(string $url, array $params): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    private function ruleEngine(Shop $shop, ?CatalogTargets $catalog = null): RedirectRules
    {
        $ssl = (bool) Configuration::get('PS_SSL_ENABLED', null, null, (int) $shop->id);
        $origin = $ssl && $shop->domain_ssl ? 'https://' . $shop->domain_ssl : 'http://' . $shop->domain;

        $catalog ??= new CatalogTargets($this->context->link, $shop, (int) $this->context->language->id);

        return new RedirectRules([$shop->domain, $shop->domain_ssl], $shop->getBaseURI(), $origin, $catalog);
    }

    private function store(): RuleStore
    {
        return new RuleStore(_PS_ROOT_DIR_ . '/var/psurlredirects');
    }

    private function query(string $key): string
    {
        return is_string($_GET[$key] ?? null) ? $_GET[$key] : '';
    }

    private function post(string $key): string
    {
        return is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
    }
}
