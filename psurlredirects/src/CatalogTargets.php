<?php

namespace PsUrlRedirects;

use Category;
use CMS;
use Configuration;
use Db;
use DbQuery;
use DomainException;
use Language;
use Link;
use PrestaShopException;
use Product;
use Shop;

if (!defined('_PS_VERSION_')) {
    exit;
}

final class CatalogTargets
{
    public const TYPES = [
        'product' => 'Produkt',
        'category' => 'Kategória',
        'cms' => 'CMS stránka',
    ];

    private array $items = [];
    private array $urls = [];
    private ?array $languages = null;
    private ?bool $rewriting = null;

    public function __construct(private Link $link, private Shop $shop, private int $languageId)
    {
    }

    public function search(string $type, string $term): array
    {
        $query = $this->query($type, $this->languageFor(null));
        $name = $type === 'cms' ? 'meta_title' : 'name';
        $term = pSQL(mb_substr(trim($term), 0, 100), true);
        if ($term !== '') {
            $matches = "LOCATE('" . $term . "', lang.`" . $name . "`) > 0";
            if ($type === 'product') {
                $matches .= " OR LOCATE('" . $term . "', item.reference) > 0";
                $matches .= ' OR EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'product_attribute` variant
                    INNER JOIN `' . _DB_PREFIX_ . 'product_attribute_shop` variant_shop
                        ON variant_shop.id_product_attribute = variant.id_product_attribute
                        AND variant_shop.id_shop = ' . (int) $this->shop->id . '
                    WHERE variant.id_product = item.id_product
                        AND LOCATE(\'' . $term . '\', variant.reference) > 0)';
                $query->orderBy("CASE WHEN item.reference = '" . $term . "' THEN 0 ELSE 1 END");
            }
            $query->where('(' . $matches . ')');
        }
        $query->orderBy('name ASC, id ASC')->limit(20);

        return Db::getInstance()->executeS($query) ?: [];
    }

    public function item(string $type, int $id, ?string $requestKey = null): ?array
    {
        return $this->loadItem($type, $id, $this->languageFor($requestKey));
    }

    public function url(string $type, int $id, ?string $requestKey = null): ?string
    {
        $language = $this->languageFor($requestKey);
        $shopId = (int) $this->shop->id;
        $key = $type . ':' . $id . ':' . $language;
        if (!array_key_exists($key, $this->urls)) {
            $this->urls[$key] = null;
            if ($this->loadItem($type, $id, $language) !== null) {
                try {
                    $this->urls[$key] = match ($type) {
                        // An empty preview parameter prevents Link from copying a product preview token.
                        'product' => $this->link->getProductLink(
                            new Product($id, false, $language, $shopId),
                            null, null, null, $language, $shopId, null, false, false, false, ['preview' => []]
                        ),
                        'category' => $this->link->getCategoryLink(
                            new Category($id, $language, $shopId), null, $language, null, $shopId
                        ),
                        'cms' => $this->link->getCMSLink(new CMS($id, $language, $shopId), null, null, $language, $shopId),
                    };
                } catch (PrestaShopException $exception) {
                    error_log('psurlredirects: ' . $exception->getMessage());
                }
            }
        }

        return $this->urls[$key];
    }

    private function loadItem(string $type, int $id, int $language): ?array
    {
        $key = $type . ':' . $id . ':' . $language;
        if (!array_key_exists($key, $this->items)) {
            $row = Db::getInstance()->getRow($this->query($type, $language)->where('item.id_' . $type . ' = ' . $id));
            $this->items[$key] = $row ?: null;
        }

        return $this->items[$key];
    }

    private function query(string $type, int $language): DbQuery
    {
        if (!isset(self::TYPES[$type])) {
            throw new DomainException('Vyberte produkt, kategóriu alebo CMS stránku.');
        }
        $shopId = (int) $this->shop->id;
        $id = 'id_' . $type;
        $name = $type === 'cms' ? 'meta_title' : 'name';

        return (new DbQuery())
            ->select("item.`$id` AS id, lang.`$name` AS name, " . ($type === 'product' ? 'item.reference' : "''") . ' AS reference')
            ->from($type, 'item')
            ->innerJoin($type . '_shop', 'store', "store.`$id` = item.`$id` AND store.id_shop = " . $shopId)
            ->innerJoin(
                $type . '_lang',
                'lang',
                "lang.`$id` = item.`$id` AND lang.id_shop = " . $shopId . ' AND lang.id_lang = ' . $language
            )
            ->where($type === 'product' ? 'store.active = 1' : 'item.active = 1');
    }

    private function languageFor(?string $requestKey): int
    {
        $shopId = (int) $this->shop->id;
        if ($this->languages === null) {
            $this->languages = [];
            foreach (Language::getLanguages(true, $shopId) as $language) {
                $this->languages[$language['iso_code']] = (int) $language['id_lang'];
            }
        }
        $default = (int) Configuration::get('PS_LANG_DEFAULT', null, null, $shopId);
        $contextLanguage = in_array($this->languageId, $this->languages, true) ? $this->languageId : $default;
        if ($requestKey === null) {
            return $contextLanguage;
        }

        $this->rewriting ??= (bool) Configuration::get('PS_REWRITING_SETTINGS', null, null, $shopId);
        [$path, $query] = array_pad(explode('?', $requestKey, 2), 2, '');
        if ($this->rewriting && count($this->languages) > 1) {
            $path = substr($path, strlen(rtrim($this->shop->getBaseURI(), '/')));
            $firstSegment = explode('/', ltrim($path, '/'), 2)[0];

            return $this->languages[$firstSegment] ?? $default;
        }

        parse_str($query, $parameters);
        $language = $parameters['id_lang'] ?? '';
        if (is_string($language) && ctype_digit($language) && in_array((int) $language, $this->languages, true)) {
            return (int) $language;
        }

        return $contextLanguage;
    }
}
