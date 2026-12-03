<?php
/**
 * Catalog-quality evaluator: the PHP version of Chooza's shared catalog-quality rules.
 *
 * Generated from Chooza's shared catalog-quality rules, which are the source of truth.
 * Never edit this copy: changes are made upstream and generated again.
 *
 * Plain PHP 7.4+, no dependencies. Products are associative arrays in the shared product
 * shape: a missing key means "we couldn't read this" (status unknown); null,
 * "" or [] mean "read, and empty".
 *
 * @package ChoozaCatalogQuality
 */

namespace Chooza\AiReadyCatalog\Model\CatalogQuality;

// GENERATED from Chooza's shared catalog-quality rules. Do not edit.
// phpcs:disable PSR1.Methods.CamelCapsMethodName,Magento2.Functions.StaticFunction,Magento2.Functions.DiscouragedFunction,Magento2.Annotation.MethodArguments,Magento2.Annotation.MethodAnnotationStructure,Generic.Files.LineLength -- the shared evaluator keeps one API and docblock style on every platform.
// Restyled for Magento. Source sha256: fed875f9ff5b22f7cdceac53c20af86978fbb81348eac8b1f0d70eb104ec135b. Body sha256: 62db4c644a347202ec4e73ff153ad84ff11a7f15c000d5d09613a6a8137c238d.

// phpcs:disable WordPress.Files.FileName -- shared file, named for both platforms.

/**
 * Judges products against the shared rules.
 */
class Evaluator
{

    /**
     * The decoded rules file.
     *
     * @var array<string, mixed>
     */
    private $rules;

    /**
     * Evaluator for one rules file.
     *
     * @param array<string, mixed> $rules The decoded rules.json.
     */
    public function __construct(array $rules)
    {
        $this->rules = $rules;
    }

    /**
     * Loads rules.json from a path.
     *
     * @param string $path Path to rules.json.
     * @return self
     * @throws \RuntimeException When the file can't be read or decoded.
     */
    public static function from_file(string $path): self
    {
     // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
        $json = file_get_contents($path);
        if (false === $json) {
            throw new \RuntimeException('Catalog-quality rules not readable');
        }
        $rules = json_decode($json, true);
        if (! is_array($rules) || ! isset($rules['rules']) || ! is_array($rules['rules'])) {
            throw new \RuntimeException('Catalog-quality rules not valid');
        }
        return new self($rules);
    }

    /**
     * The rules, in order.
     *
     * @return array<int, array<string, mixed>>
     */
    public function rules(): array
    {
        return $this->rules['rules'];
    }

    /**
     * A rule source's address and the date it was checked (null when unknown).
     *
     * @param string $id Source id from a rule.
     * @return array{url: string, checkedOn: string}|null
     */
    public function source(string $id): ?array
    {
        $source = $this->rules['sources'][ $id ] ?? null;
        return is_array($source) && isset($source['url'], $source['checkedOn'])
            ? [
                'url'       => (string) $source['url'],
                'checkedOn' => (string) $source['checkedOn'],
            ]
            : null;
    }

    // --- Value helpers (same as the TypeScript evaluator) ----------------------------------------

    /**
     * Whether a value counts as filled: non-blank text, a non-empty list, any number or boolean.
     *
     * @param mixed $value Any value.
     */
    private static function is_present($value): bool
    {
        if (null === $value) {
            return false;
        }
        if (is_string($value)) {
            return '' !== self::trim($value);
        }
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value);
        }
        if (is_array($value)) {
            if (self::is_list($value)) {
                foreach ($value as $item) {
                    if (is_string($item) && '' !== self::trim($item)) {
                        return true;
                    }
                }
                return false;
            }
            return count($value) > 0;
        }
        return false;
    }

    /**
     * Whether an array is a list (0..n-1 keys), not a map.
     *
     * @param array<mixed> $value An array.
     */
    private static function is_list(array $value): bool
    {
        return [] === $value || array_keys($value) === range(0, count($value) - 1);
    }

    /**
     * A number above zero, or text that is a plain decimal above zero.
     *
     * @param mixed $value Any value.
     */
    private static function positive_number($value): bool
    {
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) && $value > 0;
        }
        if (is_string($value) && preg_match('/^\s*\d+(\.\d+)?\s*$/', $value)) {
            return (float) $value > 0;
        }
        return false;
    }

    /**
     * Unicode-aware trim (JavaScript's String.prototype.trim).
     *
     * @param string $value Text.
     */
    private static function trim(string $value): string
    {
        return (string) preg_replace('/^[\s\p{Z}\x{FEFF}]+|[\s\p{Z}\x{FEFF}]+$/u', '', $value);
    }

    /**
     * Length in Unicode characters, as JavaScript counts code points.
     *
     * @param string $value Text.
     */
    private static function chars(string $value): int
    {
        return (int) mb_strlen($value, 'UTF-8');
    }

    /**
     * Text compared case- and space-insensitively.
     *
     * @param string $value Text.
     */
    private static function normalise_text(string $value): string
    {
        return mb_strtolower((string) preg_replace('/[\s\p{Z}\x{FEFF}]+/u', ' ', self::trim($value)), 'UTF-8');
    }

    /**
     * "pa_Colour", "Colour " and "colour" are the same attribute.
     *
     * @param string $key Attribute name.
     */
    public static function normalise_key(string $key): string
    {
        $key = mb_strtolower(self::trim($key), 'UTF-8');
        $key = (string) preg_replace('/^pa_/u', '', $key);
        return (string) preg_replace('/[\s\p{Z}\x{FEFF}-]+/u', '_', $key);
    }

    /**
     * Whether the product has one of these attributes filled.
     *
     * @param array<string, mixed> $product Product.
     * @param array<int, string>   $keys    Attribute names.
     */
    private static function has_attribute(array $product, array $keys): bool
    {
        $wanted = array_map([ self::class, 'normalise_key' ], $keys);
        foreach ([ 'attributes', 'variationAttributes' ] as $field) {
            if (! isset($product[ $field ]) || ! is_array($product[ $field ])) {
                continue;
            }
            foreach ($product[ $field ] as $key => $value) {
                if (in_array(self::normalise_key((string) $key), $wanted, true) && is_string($value) && '' !== self::trim($value)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * A variation's options as one comparable string ("*" for "Any").
     *
     * @param array<string, mixed> $product Product.
     */
    private static function variant_signature(array $product): string
    {
        $entries = [];
        $values  = isset($product['variationAttributes']) && is_array($product['variationAttributes']) ? $product['variationAttributes'] : [];
        foreach ($values as $key => $value) {
            $entries[] = self::normalise_key((string) $key) . '=' . ( null === $value ? '*' : self::normalise_text((string) $value) );
        }
        sort($entries, SORT_STRING);
        return implode('|', $entries);
    }

    /**
     * The parent product an item belongs to: its variation group, or itself.
     *
     * @param array<string, mixed> $product Product.
     */
    private static function group_key(array $product): string
    {
        $kind = $product['kind'] ?? null;
        if ('variation' === $kind && isset($product['groupId']) && is_string($product['groupId']) && '' !== $product['groupId']) {
            return $product['groupId'];
        }
        return (string) $product['id'];
    }

    // --- Context -------------------------------------------------------------------

    /**
     * What one product contributes to the context. A store too large to hold in memory
     * saves these per product while it scans in batches, then builds the context from
     * them (context_from_facts); build_context() does the same in one go.
     *
     * @param array<string, mixed> $product Product.
     * @return array{group: string, category: string|null, filled: array<int, string>, variant: array{group: string, signature: string}|null}
     */
    public function context_facts(array $product): array
    {
        $filled = [];
        foreach ($this->rules() as $rule) {
            if ('peerAttribute' === $rule['check']['type'] && self::has_attribute($product, $rule['check']['keys'])) {
                $filled[] = $rule['id'];
            }
        }
        $kind    = $product['kind'] ?? null;
        $variant = null;
        if ('variation' === $kind && isset($product['groupId']) && is_string($product['groupId']) && '' !== $product['groupId'] && array_key_exists('variationAttributes', $product)) {
            $variant = [
                'group'     => $product['groupId'],
                'signature' => self::variant_signature($product),
            ];
        }
        return [
            'group'    => self::group_key($product),
            'category' => isset($product['category']) && self::is_present($product['category']) ? (string) $product['category'] : null,
            'filled'   => $filled,
            'variant'  => $variant,
        ];
    }

    /**
     * The context from every product's facts, in catalog order. Accepts a generator, so a
     * store can stream saved facts without loading them all.
     *
     * @param iterable<array<string, mixed>> $facts From context_facts().
     * @return array{peers: array<string, array{products: int, filled: array<string, int>}>, variants: array<string, array<string, int>>}
     */
    public function context_from_facts(iterable $facts): array  // phpcs:ignore Squiz.Commenting.FunctionComment.IncorrectTypeHint -- a generator streams saved facts.
    {
        $groups   = [];
        $variants = [];
        foreach ($facts as $fact) {
            $key = (string) $fact['group'];
            if (! isset($groups[ $key ])) {
                $groups[ $key ] = [
                    'category' => null,
                    'filled'   => [],
                ];
            }
            if (null === $groups[ $key ]['category'] && null !== $fact['category']) {
                $groups[ $key ]['category'] = (string) $fact['category'];
            }
            foreach ($fact['filled'] as $id) {
                $groups[ $key ]['filled'][ $id ] = true;
            }
            if (null !== $fact['variant']) {
                $group                            = $fact['variant']['group'];
                $signature                        = $fact['variant']['signature'];
                $variants[ $group ][ $signature ] = ( $variants[ $group ][ $signature ] ?? 0 ) + 1;
            }
        }
        $peers = [];
        foreach ($groups as $group) {
            if (null === $group['category']) {
                continue;
            }
            $name = self::normalise_text($group['category']);
            if (! isset($peers[ $name ])) {
                $peers[ $name ] = [
                    'products' => 0,
                    'filled'   => [],
                ];
            }
            ++$peers[ $name ]['products'];
            foreach (array_keys($group['filled']) as $id) {
                $peers[ $name ]['filled'][ $id ] = ( $peers[ $name ]['filled'][ $id ] ?? 0 ) + 1;
            }
        }
        return [
            'peers'    => $peers,
            'variants' => $variants,
        ];
    }

    /**
     * Category peers and variation siblings, from the whole catalog (or one language).
     *
     * @param array<int, array<string, mixed>> $products Products.
     * @return array{peers: array<string, array{products: int, filled: array<string, int>}>, variants: array<string, array<string, int>>}
     */
    public function build_context(array $products): array
    {
        return $this->context_from_facts(array_map([ $this, 'context_facts' ], $products));
    }

    // --- One rule ------------------------------------------------------------------

    /**
     * One rule's status for one product.
     *
     * @param array<string, mixed> $rule    Rule.
     * @param array<string, mixed> $product Product.
     * @param array<string, mixed> $context From build_context().
     * @return string pass, attention, fail, unknown or na.
     * @throws \InvalidArgumentException For a check type this evaluator doesn't know.
     */
    public function evaluate_rule(array $rule, array $product, array $context): string
    {
        $kind = $product['kind'] ?? null;
        if (! empty($rule['variationOnly']) && 'variation' !== $kind) {
            return 'na';
        }
        if (! empty($rule['physicalOnly'])) {
            if (! array_key_exists('physical', $product) || null === $product['physical']) {
                return 'unknown';
            }
            if (! $product['physical']) {
                return 'na';
            }
        }
        if (isset($rule['requires'])) {
            if (! array_key_exists($rule['requires'], $product)) {
                return 'unknown';
            }
            if (! self::is_present($product[ $rule['requires'] ])) {
                return 'na';
            }
        }
        $level = $rule['level'];
        $has   = array_key_exists($rule['field'], $product);
        $value = $has ? $product[ $rule['field'] ] : null;
        $check = $rule['check'];
        $met   = static function (bool $ok) use ($level): string {
            return $ok ? 'pass' : $level;
        };

        switch ($check['type']) {
            case 'present':
                return $has ? $met(self::is_present($value)) : 'unknown';
            case 'maxLength':
                return $has ? $met(is_string($value) && self::chars(self::trim($value)) <= $check['max']) : 'unknown';
            case 'notCopyOf':
                if (! $has) {
                    return 'unknown';
                }
                $other = $product[ $check['other'] ] ?? null;
                if (! is_string($value) || ! is_string($other) || ! self::is_present($other)) {
                    return 'pass';
                }
                return $met(self::normalise_text($value) !== self::normalise_text($other));
            case 'positiveNumber':
                return $has ? $met(self::positive_number($value)) : 'unknown';
            case 'currencyCode':
                return $has ? $met(is_string($value) && 1 === preg_match('/^[A-Z]{3}$/', self::trim($value))) : 'unknown';
            case 'oneOf':
                return $has ? $met(is_string($value) && in_array(self::trim($value), $check['values'], true)) : 'unknown';
            case 'httpUrl':
                return $has ? $met(is_string($value) && 1 === preg_match('/^https?:\/\/[^\s\p{Z}\x{FEFF}\/?#]+[^\s\p{Z}\x{FEFF}]*$/iu', self::trim($value))) : 'unknown';
            case 'minCount':
                if (! $has) {
                    return 'unknown';
                }
                $count = 0;
                if (is_array($value)) {
                    foreach ($value as $item) {
                        if (is_string($item) && '' !== self::trim($item)) {
                            ++$count;
                        }
                    }
                }
                return $met($count >= $check['min']);
            case 'gtinValid':
                return $has ? $met(is_string($value) && self::is_valid_gtin(self::trim($value))) : 'unknown';
            case 'anyPresent':
                $missing_key = false;
                foreach ($check['fields'] as $field) {
                    if (! array_key_exists($field, $product)) {
                        $missing_key = true;
                    } elseif (self::is_present($product[ $field ])) {
                        return 'pass';
                    }
                }
                return $missing_key ? 'unknown' : $level;
            case 'allPresent':
                $missing_key = false;
                foreach ($check['fields'] as $field) {
                    if (! array_key_exists($field, $product)) {
                        $missing_key = true;
                    } elseif (! self::is_present($product[ $field ])) {
                        return $level;
                    }
                }
                return $missing_key ? 'unknown' : 'pass';
            case 'peerAttribute':
                if (! array_key_exists('attributes', $product) && ! array_key_exists('variationAttributes', $product)) {
                    return 'unknown';
                }
                if (! isset($product['category']) || ! self::is_present($product['category'])) {
                    return 'na';
                }
                $name = self::normalise_text((string) $product['category']);
                if (! isset($context['peers'][ $name ])) {
                    return 'na';
                }
                $stats = $context['peers'][ $name ];
                if ($stats['products'] < $this->rules['peer']['minProducts']) {
                    return 'na';
                }
                if (( $stats['filled'][ $rule['id'] ] ?? 0 ) / $stats['products'] < $this->rules['peer']['minShare']) {
                    return 'na';
                }
                return $met(self::has_attribute($product, $check['keys']));
            case 'variantGrouped':
                if (! array_key_exists('groupId', $product) || ! array_key_exists('variationAttributes', $product)) {
                    return 'unknown';
                }
                if (! self::is_present($product['groupId'])) {
                    return $level;
                }
                $count = $context['variants'][ (string) $product['groupId'] ][ self::variant_signature($product) ] ?? 1;
                return $met($count <= 1);
            case 'noAnyValue':
                if (! array_key_exists('variationAttributes', $product)) {
                    return 'unknown';
                }
                $values = is_array($product['variationAttributes']) ? $product['variationAttributes'] : [];
                foreach ($values as $item) {
                    if (! is_string($item) || '' === self::trim($item)) {
                        return $level;
                    }
                }
                return 'pass';
            case 'richAttributes':
                // A bonus only: fewer extra attributes never count against a product.
                if (! isset($product['attributes']) || ! is_array($product['attributes']) || [] === $product['attributes']) {
                    return 'na';
                }
                $excluded = array_map([ self::class, 'normalise_key' ], $check['exclude']);
                $extra    = 0;
                foreach ($product['attributes'] as $key => $item) {
                    if (! in_array(self::normalise_key((string) $key), $excluded, true) && is_string($item) && '' !== self::trim($item)) {
                        ++$extra;
                    }
                }
                return $extra >= $check['min'] ? 'pass' : 'na';
        }
        throw new \InvalidArgumentException('Unknown check type');
    }

    /**
     * GTIN-8, -12, -13 or -14 with a valid GS1 mod-10 check digit (same as the TypeScript evaluator).
     *
     * @param string $raw Digits.
     */
    public static function is_valid_gtin(string $raw): bool
    {
        if (1 !== preg_match('/^\d+$/', $raw) || ! in_array(strlen($raw), [ 8, 12, 13, 14 ], true)) {
            return false;
        }
        $digits = array_map('intval', str_split($raw));
        $check  = array_pop($digits);
        $sum    = 0;
        $weight = 3;
        for ($i = count($digits) - 1; $i >= 0; $i--) {
            $sum   += $digits[ $i ] * $weight;
            $weight = 3 === $weight ? 1 : 3;
        }
        return ( 10 - ( $sum % 10 ) ) % 10 === $check;
    }

    // --- Products and catalog ------------------------------------------------------

    /**
     * A score from statuses: pass 1, attention 0.5, fail 0; unknown leaves the denominator.
     *
     * @param array<string, string> $statuses Rule id to status.
     * @return float|null Unrounded 0–100, or null when too little could be checked.
     */
    public function score_statuses(array $statuses): ?float
    {
        $points     = [
            'pass'      => 1,
            'attention' => 0.5,
            'fail'      => 0,
        ];
        $applicable = 0;
        $checked    = 0;
        $earned     = 0;
        foreach ($this->rules() as $rule) {
            $status = $statuses[ $rule['id'] ] ?? null;
            if (null === $status || 'na' === $status) {
                continue;
            }
            $applicable += $rule['weight'];
            if ('unknown' === $status) {
                continue;
            }
            $checked += $rule['weight'];
            $earned  += $rule['weight'] * $points[ $status ];
        }
        if (0 === $checked || $checked / $applicable < $this->rules['minCheckedShare']) {
            return null;
        }
        return ( 100 * $earned ) / $checked;
    }

    /**
     * Every rule's status for one product, and its score.
     *
     * @param array<string, mixed> $product Product.
     * @param array<string, mixed> $context From build_context().
     * @return array{id: string, groupKey: string, statuses: array<string, string>, score: int|null, rawScore: float|null}
     */
    public function evaluate_product(array $product, array $context): array
    {
        $statuses = [];
        foreach ($this->rules() as $rule) {
            $statuses[ $rule['id'] ] = $this->evaluate_rule($rule, $product, $context);
        }
        $raw = $this->score_statuses($statuses);
        return [
            'id'       => (string) $product['id'],
            'groupKey' => self::group_key($product),
            'statuses' => $statuses,
            'score'    => null === $raw ? null : (int) round($raw),
            'rawScore' => $raw,
        ];
    }

    /**
     * Scores a catalog: averaged per parent product, so variations don't outweigh
     * simple products.
     *
     * @param array<int, array<string, mixed>> $products Products.
     * @return array<string, mixed> score, products, items, scoredProducts, issues, results.
     */
    public function evaluate_catalog(array $products): array
    {
        $context = $this->build_context($products);
        $results = [];
        $groups  = [];
        foreach ($products as $product) {
            $result                          = $this->evaluate_product($product, $context);
            $results[]                       = $result;
            $groups[ $result['groupKey'] ][] = $result;
        }
        $total  = 0;
        $scored = 0;
        foreach ($groups as $members) {
            $sum   = 0;
            $count = 0;
            foreach ($members as $member) {
                if (null !== $member['rawScore']) {
                    $sum += $member['rawScore'];
                    ++$count;
                }
            }
            if (0 === $count) {
                continue;
            }
            $total += $sum / $count;
            ++$scored;
        }
        $issues = [];
        foreach ($this->rules() as $rule) {
            $items    = 0;
            $unknown  = 0;
            $affected = 0;
            foreach ($groups as $members) {
                $hit = false;
                foreach ($members as $member) {
                    $status = $member['statuses'][ $rule['id'] ];
                    if ('fail' === $status || 'attention' === $status) {
                        ++$items;
                        $hit = true;
                    } elseif ('unknown' === $status) {
                        ++$unknown;
                    }
                }
                if ($hit) {
                    ++$affected;
                }
            }
            $issues[ $rule['id'] ] = [
                'items'        => $items,
                'products'     => $affected,
                'unknownItems' => $unknown,
            ];
        }
        return [
            'score'          => 0 === $scored ? null : (int) round($total / $scored),
            'products'       => count($groups),
            'items'          => count($results),
            'scoredProducts' => $scored,
            'issues'         => $issues,
            'results'        => $results,
        ];
    }
}
