<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\Feed;

use Chooza\AiReadyCatalog\Model\CatalogQuality\Evaluator;

/**
 * One row of the OpenAI product feed, validated against the published spec
 * (developers.openai.com/commerce/specs/file-upload/products, checked 2026-11-21).
 *
 * A row missing a required field, or with a value the spec doesn't allow, is not written:
 * it comes back with the reasons, and the feed screen counts them. Nothing is ever filled
 * in with a placeholder. Plain PHP (no Magento calls), so it is unit-tested on its own.
 */
class RowBuilder
{
    /** Why a row is left out: one code per kind of error, counted by the feed. */
    public const REASONS = [
        'no_title', 'title_too_long', 'no_description', 'description_too_long', 'no_link', 'no_brand',
        'no_seller_name', 'no_image', 'no_availability', 'no_currency', 'no_price', 'no_target_countries',
        'no_store_country', 'variation_any',
    ];
    public const AVAILABILITY = ['in_stock', 'out_of_stock', 'pre_order', 'backorder'];
    public const MAX_TITLE = 150;
    public const MAX_DESC = 5000;
    /** ISO 4217 currencies without minor units (prices are written without decimals). */
    public const ZERO_DECIMAL = [
        'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
    ];
    public const WEIGHT_UNITS = ['g' => 'g', 'kg' => 'kg', 'kgs' => 'kg', 'oz' => 'oz', 'lbs' => 'lb', 'lb' => 'lb'];
    public const LENGTH_UNITS = ['in', 'cm', 'ft', 'm', 'mm'];
    /** Attribute names the optional colour, size and material fields are read from. */
    private const OPTIONAL_FIELDS = [
        'color' => ['color', 'colour', 'اللون'],
        'size' => ['size', 'المقاس'],
        'material' => ['material', 'الخامة', 'المادة'],
    ];

    /**
     * Builds a row.
     *
     * @param array $item The product in the shared shape.
     * @param array $extra regularPrice, salePrice, categoryPath, weightUnit, dimensionUnit.
     * @param array $settings seller_name, seller_url, store_country, target_countries.
     * @return array row (null when left out), errors, reasons, warnings.
     */
    public function build(array $item, array $extra, array $settings): array
    {
        $errors = [];
        $codes = [];
        $warnings = [];
        $row = ['item_id' => (string) ($item['id'] ?? '')];

        $title = $this->text($item['title'] ?? null);
        if ($title === '') {
            $errors[] = 'No title.';
            $codes[] = 'no_title';
        } elseif (mb_strlen($title, 'UTF-8') > self::MAX_TITLE) {
            $errors[] = sprintf('Title is longer than %d characters.', self::MAX_TITLE);
            $codes[] = 'title_too_long';
        }
        $row['title'] = $title;

        $description = $this->text($item['description'] ?? null);
        if ($description === '') {
            $errors[] = 'No description.';
            $codes[] = 'no_description';
        } elseif (mb_strlen($description, 'UTF-8') > self::MAX_DESC) {
            $errors[] = sprintf('Description is longer than %d characters.', self::MAX_DESC);
            $codes[] = 'description_too_long';
        }
        $row['description'] = $description;

        $row['url'] = $this->text($item['url'] ?? null);
        if (!$this->isHttpUrl($row['url'])) {
            $errors[] = 'No valid product page address.';
            $codes[] = 'no_link';
        }

        $row['brand'] = $this->text($item['brand'] ?? null);
        if ($row['brand'] === '') {
            $errors[] = 'No brand.';
            $codes[] = 'no_brand';
        }

        $row['seller_name'] = $this->text($settings['seller_name'] ?? null);
        if ($row['seller_name'] === '') {
            $errors[] = 'No seller name (Settings).';
            $codes[] = 'no_seller_name';
        }

        $row['image_url'] = $this->text($item['imageUrl'] ?? null);
        if (!$this->isHttpUrl($row['image_url'])) {
            $errors[] = 'No valid main image.';
            $codes[] = 'no_image';
        }

        $row['availability'] = $this->text($item['availability'] ?? null);
        if (!in_array($row['availability'], self::AVAILABILITY, true)) {
            $errors[] = 'No valid stock status.';
            $codes[] = 'no_availability';
        }

        $this->addPrice($row, $errors, $codes, $item, $extra);
        $this->addCountries($row, $errors, $codes, $settings);

        $sellerUrl = $this->text($settings['seller_url'] ?? null);
        if ($this->isHttpUrl($sellerUrl)) {
            $row['seller_url'] = $sellerUrl;
        }

        $gtin = $this->text($item['gtin'] ?? null);
        if ($gtin !== '') {
            if (Evaluator::is_valid_gtin($gtin)) {
                $row['gtin'] = $gtin;
            } else {
                $warnings[] = 'GTIN left out: it fails its length or check digit.';
            }
        }
        $mpn = $this->text($item['mpn'] ?? null);
        if ($mpn !== '') {
            $row['mpn'] = $mpn;
        }

        $images = [];
        foreach ((array) ($item['additionalImageUrls'] ?? []) as $url) {
            $url = str_replace(',', '%2C', $this->text($url));
            if ($this->isHttpUrl($url) && $url !== $row['image_url']) {
                $images[] = $url;
            }
        }
        if ($images !== []) {
            $row['additional_image_urls'] = array_slice(array_values(array_unique($images)), 0, 10);
        }

        $category = $this->text($extra['categoryPath'] ?? null);
        if ($category !== '') {
            $row['product_category'] = $category;
        }

        $options = is_array($item['variationAttributes'] ?? null) ? $item['variationAttributes'] : [];
        $this->addOptionalFields($row, $item, $options);
        if (($item['kind'] ?? null) === 'variation') {
            $this->addVariation($row, $errors, $codes, $item, $options);
        }
        $this->addMeasures($row, $item, $extra);

        return [
            'row' => $errors === [] ? $row : null,
            'errors' => $errors,
            'reasons' => array_values(array_unique($codes)),
            'warnings' => $warnings,
        ];
    }

    /**
     * "79.99 USD": a decimal point, no thousands separator, the currency's decimals.
     *
     * @param float $amount Amount.
     * @param string $currency ISO 4217 code.
     * @return string
     */
    public function money(float $amount, string $currency): string
    {
        $decimals = in_array($currency, self::ZERO_DECIMAL, true) ? 0 : 2;
        return number_format($amount, $decimals, '.', '') . ' ' . $currency;
    }

    /**
     * Price and sale price: the regular price is the price when a lower sale price applies.
     *
     * @param array $row Row being built.
     * @param array $errors Errors so far.
     * @param array $codes Reason codes so far.
     * @param array $item Product.
     * @param array $extra Extra fields.
     * @return void
     */
    private function addPrice(array &$row, array &$errors, array &$codes, array $item, array $extra): void
    {
        $currency = $this->text($item['currency'] ?? null);
        $sale = $this->number($extra['salePrice'] ?? null);
        $regular = $this->number($extra['regularPrice'] ?? null);
        $current = $this->number($item['price'] ?? null);
        $price = $sale !== null && $regular !== null && $sale < $regular ? $regular : $current;
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            $errors[] = 'No valid currency.';
            $codes[] = 'no_currency';
        } elseif ($price === null || $price <= 0) {
            $errors[] = 'No price above zero.';
            $codes[] = 'no_price';
        } else {
            $row['price'] = $this->money($price, $currency);
            if ($sale !== null && $sale > 0 && $sale < $price) {
                $row['sale_price'] = $this->money($sale, $currency);
            }
        }
    }

    /**
     * Target and store countries (from the settings).
     *
     * @param array $row Row being built.
     * @param array $errors Errors so far.
     * @param array $codes Reason codes so far.
     * @param array $settings Feed settings.
     * @return void
     */
    private function addCountries(array &$row, array &$errors, array &$codes, array $settings): void
    {
        $countries = array_values(array_filter(
            (array) ($settings['target_countries'] ?? []),
            fn ($code): bool => $this->isCountry($code)
        ));
        if ($countries === []) {
            $errors[] = 'No target countries (Settings).';
            $codes[] = 'no_target_countries';
        }
        $row['target_countries'] = $countries;
        $row['store_country'] = $this->text($settings['store_country'] ?? null);
        if (!$this->isCountry($row['store_country'])) {
            $errors[] = 'No store country (Settings).';
            $codes[] = 'no_store_country';
        }
    }

    /**
     * Colour, size and material, from the product's attributes or its variation options.
     *
     * @param array $row Row being built.
     * @param array $item Product.
     * @param array $options Variation options.
     * @return void
     */
    private function addOptionalFields(array &$row, array $item, array $options): void
    {
        $attributes = array_merge(
            is_array($item['attributes'] ?? null) ? $item['attributes'] : [],
            array_filter($options, 'is_string')
        );
        foreach (self::OPTIONAL_FIELDS as $field => $names) {
            foreach ($attributes as $name => $value) {
                if (in_array(Evaluator::normalise_key((string) $name), $names, true) && $this->text($value) !== '') {
                    $row[$field] = $this->text($value);
                    break;
                }
            }
        }
    }

    /**
     * A variation's group and exact options ("Any" isn't allowed: each row is one option).
     *
     * @param array $row Row being built.
     * @param array $errors Errors so far.
     * @param array $codes Reason codes so far.
     * @param array $item Product.
     * @param array $options Variation options.
     * @return void
     */
    private function addVariation(array &$row, array &$errors, array &$codes, array $item, array $options): void
    {
        $dict = [];
        foreach ($options as $name => $value) {
            if ($value === null || $this->text($value) === '') {
                $errors[] = sprintf(
                    'Variation option "%s" is set to "Any": each row must be one exact option.',
                    (string) $name
                );
                $codes[] = 'variation_any';
                continue;
            }
            $dict[(string) $name] = $this->text($value);
        }
        $row['group_id'] = $this->text($item['groupId'] ?? null);
        $row['listing_has_variations'] = true;
        if ($dict !== []) {
            $row['variant_dict'] = $dict;
        }
    }

    /**
     * Weight and dimensions, when the unit is one the spec accepts.
     *
     * @param array $row Row being built.
     * @param array $item Product.
     * @param array $extra Extra fields.
     * @return void
     */
    private function addMeasures(array &$row, array $item, array $extra): void
    {
        $weight = $this->number($item['weight'] ?? null);
        $unit = self::WEIGHT_UNITS[strtolower((string) ($extra['weightUnit'] ?? ''))] ?? null;
        if ($weight !== null && $weight > 0 && $unit !== null) {
            $row['weight'] = $this->decimal($weight);
            $row['item_weight_unit'] = $unit;
        }
        $dimensionUnit = strtolower((string) ($extra['dimensionUnit'] ?? ''));
        $dimensions = [];
        foreach (['length', 'width', 'height'] as $axis) {
            $value = $this->number($item[$axis] ?? null);
            if ($value !== null && $value > 0) {
                $dimensions[$axis] = $this->decimal($value);
            }
        }
        if (count($dimensions) >= 2 && in_array($dimensionUnit, self::LENGTH_UNITS, true)) {
            $dimensions['unit'] = $dimensionUnit;
            $row['dimensions'] = $dimensions;
        }
    }

    /**
     * A positive decimal as a plain string ("1.5", not "1.50000").
     *
     * @param float $value Value.
     * @return string
     */
    private function decimal(float $value): string
    {
        return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
    }

    /**
     * Trimmed text ('' for anything else).
     *
     * @param mixed $value Value.
     * @return string
     */
    private function text($value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * A plain decimal number, or null.
     *
     * @param mixed $value Value.
     * @return float|null
     */
    private function number($value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        $text = $this->text($value);
        return preg_match('/^\d+(\.\d+)?$/', $text) ? (float) $text : null;
    }

    /**
     * Absolute http(s) address.
     *
     * @param string $url Address.
     * @return bool
     */
    private function isHttpUrl(string $url): bool
    {
        return preg_match('#^https?://[^\s/?\#]+[^\s]*$#i', $url) === 1;
    }

    /**
     * Uppercase ISO 3166-1 alpha-2.
     *
     * @param mixed $code Code.
     * @return bool
     */
    private function isCountry($code): bool
    {
        return is_string($code) && preg_match('/^[A-Z]{2}$/', $code) === 1;
    }
}
