<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Test\Unit\LlmsTxt;

use Chooza\AiReadyCatalog\Model\LlmsTxt\Format;
use PHPUnit\Framework\TestCase;

/**
 * The llms.txt text: llmstxt.org format with the AI visibility checker's draft rules (the
 * same cases as the WooCommerce plugin's tests).
 */
class FormatTest extends TestCase
{
    private const ORIGIN = 'https://shop.example.com';

    /**
     * @var Format
     */
    private $format;

    protected function setUp(): void
    {
        $this->format = new Format();
    }

    /**
     * One link.
     *
     * @param string $label Label.
     * @param string $url Address.
     * @return array
     */
    private function link(string $label, string $url): array
    {
        return ['label' => $label, 'url' => $url];
    }

    public function testNameSummaryAndSectionsInLlmstxtFormat(): void
    {
        $text = $this->format->render(
            self::ORIGIN,
            'Example Store',
            'Mugs and bags, made in Lisbon.',
            [
                'Pages' => [$this->link('Home', self::ORIGIN . '/'), $this->link('About us', self::ORIGIN . '/about/')],
                'Product categories' => [$this->link('Mugs', self::ORIGIN . '/mugs.html')],
            ]
        );
        $this->assertSame(
            "# Example Store\n\n> Mugs and bags, made in Lisbon.\n\n## Pages\n\n- [Home](https://shop.example.com/)\n"
            . "- [About us](https://shop.example.com/about/)\n\n## Product categories\n\n"
            . "- [Mugs](https://shop.example.com/mugs.html)\n",
            $text
        );
    }

    public function testValuesStayOnOneLineWithoutMarkdownMarks(): void
    {
        $text = $this->format->render(self::ORIGIN, "# Evil\nName", "> quoted\r\n\r\n## heading", []);
        $this->assertSame("# Evil Name\n\n> quoted ## heading\n", $text);
    }

    public function testNoSummaryLineWhenEmptyAndHostWhenNoName(): void
    {
        $this->assertSame("# shop.example.com\n", $this->format->render(self::ORIGIN, '  ', '', []));
    }

    public function testOnlySameSiteHttpLinksWithoutDuplicates(): void
    {
        $text = $this->format->render(self::ORIGIN, 'Store', '', [
            'Pages' => [
                $this->link('Home', self::ORIGIN . '/'),
                $this->link('Home again', self::ORIGIN . '/'),
                $this->link('Other site', 'https://evil.example.net/'),
                $this->link('Script', 'javascript:alert(1)'),
                $this->link('www is the same site', 'https://www.shop.example.com/contact/'),
            ],
        ]);
        $this->assertSame(
            "# Store\n\n## Pages\n\n- [Home](https://shop.example.com/)\n"
            . "- [www is the same site](https://www.shop.example.com/contact/)\n",
            $text
        );
    }

    public function testBracketsAndParenthesesCannotBreakALink(): void
    {
        $text = $this->format->render(self::ORIGIN, 'Store', '', [
            'Pages' => [$this->link('Sale [50%]', self::ORIGIN . '/sale-(today)/')],
        ]);
        $this->assertStringContainsString('- [Sale 50%](https://shop.example.com/sale-%28today%29/)', $text);
    }

    public function testEmptyTitleFallsBackToThePath(): void
    {
        $text = $this->format->render(self::ORIGIN, 'Store', '', [
            'Pages' => [$this->link('', self::ORIGIN . '/shipping/'), $this->link('', self::ORIGIN . '/')],
        ]);
        $this->assertStringContainsString(
            "- [/shipping/](https://shop.example.com/shipping/)\n- [Home](https://shop.example.com/)",
            $text
        );
    }

    public function testAtMost30LinksAndNoEmptySection(): void
    {
        $pages = [];
        for ($i = 1; $i <= 40; $i++) {
            $pages[] = $this->link("Page $i", self::ORIGIN . "/p$i/");
        }
        $text = $this->format->render(self::ORIGIN, 'Store', '', [
            'Pages' => $pages,
            'Product categories' => [$this->link('Mugs', self::ORIGIN . '/c/mugs/')],
        ]);
        $this->assertSame(30, substr_count($text, "\n- ["));
        $this->assertStringNotContainsString('Product categories', $text);
    }

    public function testLongValuesAreCut(): void
    {
        $text = $this->format->render(self::ORIGIN, str_repeat('n', 200), str_repeat('d', 400), []);
        $this->assertStringContainsString('# ' . str_repeat('n', 120) . "\n", $text);
        $this->assertStringContainsString('> ' . str_repeat('d', 300) . "\n", $text);
    }
}
