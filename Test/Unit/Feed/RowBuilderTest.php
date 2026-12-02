<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Test\Unit\Feed;

use Chooza\AiReadyCatalog\Model\Feed\RowBuilder;
use PHPUnit\Framework\TestCase;

/**
 * OpenAI feed rows against the spec: the same cases as the WooCommerce plugin's tests.
 */
class RowBuilderTest extends TestCase
{
    private const SETTINGS = [
        'seller_name' => 'Example Store',
        'seller_url' => 'https://shop.example.com/',
        'store_country' => 'US',
        'target_countries' => ['US'],
    ];

    /**
     * @var RowBuilder
     */
    private $builder;

    protected function setUp(): void
    {
        $this->builder = new RowBuilder();
    }

    /**
     * A complete product.
     *
     * @param array $over Fields to change.
     * @return array
     */
    private function item(array $over = []): array
    {
        return array_merge([
            'id' => '42',
            'kind' => 'simple',
            'url' => 'https://shop.example.com/p/mug',
            'title' => 'Blue mug',
            'description' => 'A blue mug, 350 ml.',
            'price' => '18',
            'currency' => 'USD',
            'availability' => 'in_stock',
            'imageUrl' => 'https://shop.example.com/i/mug.jpg',
            'additionalImageUrls' => [
                'https://shop.example.com/i/mug-2.jpg', 'https://shop.example.com/i/a,b.jpg', 'not a url',
            ],
            'brand' => 'Northline',
            'gtin' => '4006381333931',
            'mpn' => 'MUG-350',
            'attributes' => ['Colour' => 'Blue', 'Material' => 'Stoneware'],
            'length' => '10',
            'width' => '8',
            'height' => null,
            'weight' => '0.35',
        ], $over);
    }

    /**
     * Extra fields.
     *
     * @param array $over Fields to change.
     * @return array
     */
    private function extra(array $over = []): array
    {
        return array_merge([
            'regularPrice' => '18',
            'salePrice' => null,
            'categoryPath' => 'Kitchen > Mugs',
            'weightUnit' => 'kgs',
            'dimensionUnit' => 'cm',
        ], $over);
    }

    public function testACompleteProductGivesEveryRequiredFieldInSpecFormat(): void
    {
        $result = $this->builder->build($this->item(), $this->extra(), self::SETTINGS);
        $this->assertSame([], $result['errors']);
        $row = $result['row'];
        $required = [
            'item_id', 'title', 'description', 'url', 'brand', 'seller_name', 'image_url', 'availability',
            'price', 'target_countries', 'store_country',
        ];
        foreach ($required as $field) {
            $this->assertArrayHasKey($field, $row, $field);
        }
        $this->assertSame('18.00 USD', $row['price']);
        $this->assertSame(['US'], $row['target_countries']);
        $this->assertSame('4006381333931', $row['gtin']);
        $this->assertSame('Blue', $row['color']);
        $this->assertSame('Stoneware', $row['material']);
        $this->assertSame('Kitchen > Mugs', $row['product_category']);
        $this->assertSame(
            ['https://shop.example.com/i/mug-2.jpg', 'https://shop.example.com/i/a%2Cb.jpg'],
            $row['additional_image_urls']
        );
        $this->assertSame(['length' => '10', 'width' => '8', 'unit' => 'cm'], $row['dimensions']);
        $this->assertSame('0.35', $row['weight']);
        // Magento's "kgs" weight unit is the spec's "kg".
        $this->assertSame('kg', $row['item_weight_unit']);
        $this->assertArrayNotHasKey('sale_price', $row);
    }

    public function testMissingRequiredFieldsLeaveTheRowOutWithEveryReason(): void
    {
        $result = $this->builder->build(
            $this->item(['title' => '', 'brand' => null, 'imageUrl' => '/relative.jpg', 'availability' => 'In Stock']),
            $this->extra(),
            self::SETTINGS
        );
        $this->assertNull($result['row']);
        $this->assertSame(
            ['No title.', 'No brand.', 'No valid main image.', 'No valid stock status.'],
            $result['errors']
        );
        $this->assertSame(['no_title', 'no_brand', 'no_image', 'no_availability'], $result['reasons']);
    }

    public function testLimitsTitle150AndDescription5000CharactersCountedInUnicode(): void
    {
        $arabic = "\u{0628}";
        $ok = $this->builder->build($this->item(['title' => str_repeat($arabic, 150)]), $this->extra(), self::SETTINGS);
        $bad = $this->builder->build(
            $this->item(['title' => str_repeat($arabic, 151), 'description' => str_repeat('x', 5001)]),
            $this->extra(),
            self::SETTINGS
        );
        $this->assertNotNull($ok['row']);
        $this->assertSame(
            ['Title is longer than 150 characters.', 'Description is longer than 5000 characters.'],
            $bad['errors']
        );
        $this->assertSame(['title_too_long', 'description_too_long'], $bad['reasons']);
    }

    public function testPriceZeroOrUnreadableIsRefusedAndCurrenciesUseTheirDecimals(): void
    {
        $zero = $this->builder->build(
            $this->item(['price' => '0']),
            $this->extra(['regularPrice' => '0']),
            self::SETTINGS
        );
        $this->assertSame(['No price above zero.'], $zero['errors']);
        $comma = $this->builder->build($this->item(['price' => '12,50']), $this->extra(), self::SETTINGS);
        $this->assertSame(['No price above zero.'], $comma['errors']);
        $lower = $this->builder->build($this->item(['currency' => 'usd']), $this->extra(), self::SETTINGS);
        $this->assertSame(['No valid currency.'], $lower['errors']);
        $this->assertSame('1500 JPY', $this->builder->money(1500, 'JPY'));
        $this->assertSame('1234.50 EUR', $this->builder->money(1234.5, 'EUR'));
    }

    public function testASaleWritesTheRegularPriceAndTheLowerSalePrice(): void
    {
        $row = $this->builder->build(
            $this->item(['price' => '15']),
            $this->extra(['salePrice' => '15']),
            self::SETTINGS
        )['row'];
        $this->assertSame('18.00 USD', $row['price']);
        $this->assertSame('15.00 USD', $row['sale_price']);
    }

    public function testAnInvalidGtinIsLeftOutWithAWarningNotARefusal(): void
    {
        $result = $this->builder->build($this->item(['gtin' => '4006381333932']), $this->extra(), self::SETTINGS);
        $this->assertNotNull($result['row']);
        $this->assertArrayNotHasKey('gtin', $result['row']);
        $this->assertCount(1, $result['warnings']);
    }

    public function testVariationsGetGroupIdListingFlagAndVariantDictAndAnyIsRefused(): void
    {
        $variation = $this->item([
            'id' => '43',
            'kind' => 'variation',
            'groupId' => '40',
            'variationAttributes' => ['Size' => 'M', 'Colour' => 'Red'],
        ]);
        $row = $this->builder->build($variation, $this->extra(), self::SETTINGS)['row'];
        $this->assertSame('40', $row['group_id']);
        $this->assertTrue($row['listing_has_variations']);
        $this->assertSame(['Size' => 'M', 'Colour' => 'Red'], $row['variant_dict']);
        $this->assertSame('M', $row['size']);

        $any = $this->builder->build(
            array_merge($variation, ['variationAttributes' => ['Size' => null]]),
            $this->extra(),
            self::SETTINGS
        );
        $this->assertNull($any['row']);
        $this->assertStringContainsString('"Any"', $any['errors'][0]);
        $this->assertSame(['variation_any'], $any['reasons']);
    }

    public function testSettingsMustNameSellerAndCountries(): void
    {
        $result = $this->builder->build(
            $this->item(),
            $this->extra(),
            ['seller_name' => '', 'store_country' => 'usa', 'target_countries' => ['us']]
        );
        $this->assertSame(
            ['No seller name (Settings).', 'No target countries (Settings).', 'No store country (Settings).'],
            $result['errors']
        );
        $this->assertSame(['no_seller_name', 'no_target_countries', 'no_store_country'], $result['reasons']);
    }

    public function testUnitsTheSpecDoesNotAllowAreLeftOut(): void
    {
        $row = $this->builder->build(
            $this->item(),
            $this->extra(['weightUnit' => 'stone', 'dimensionUnit' => 'yd']),
            self::SETTINGS
        )['row'];
        $this->assertArrayNotHasKey('weight', $row);
        $this->assertArrayNotHasKey('dimensions', $row);
        $lbs = $this->builder->build($this->item(), $this->extra(['weightUnit' => 'lbs']), self::SETTINGS)['row'];
        $this->assertSame('lb', $lbs['item_weight_unit']);
    }
}
