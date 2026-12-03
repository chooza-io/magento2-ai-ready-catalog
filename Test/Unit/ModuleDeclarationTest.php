<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Test\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The module's declaration files agree with each other and with the published package.
 */
class ModuleDeclarationTest extends TestCase
{
    private const MODULE = 'Chooza_AiReadyCatalog';

    /**
     * The module root.
     *
     * @return string
     */
    private function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * The decoded composer.json.
     *
     * @return array
     */
    private function composer(): array
    {
        $json = json_decode((string) file_get_contents($this->root() . '/composer.json'), true);
        $this->assertIsArray($json);
        return $json;
    }

    public function testComposerPackage(): void
    {
        $composer = $this->composer();
        $this->assertSame('chooza/module-ai-ready-catalog', $composer['name']);
        $this->assertSame('magento2-module', $composer['type']);
        $this->assertSame('OSL-3.0', $composer['license']);
        $this->assertArrayNotHasKey('version', $composer, 'Packagist reads the version from the tag');
        $this->assertSame([['name' => 'Chooza', 'homepage' => 'https://chooza.io']], $composer['authors']);
        $this->assertSame(['Chooza\\AiReadyCatalog\\' => ''], $composer['autoload']['psr-4']);
    }

    public function testSupportedPhpAndMagento(): void
    {
        $require = $this->composer()['require'];
        $this->assertSame('~8.1.0||~8.2.0||~8.3.0||~8.4.0||~8.5.0', $require['php']);
        // magento/framework 103.0.6 is Magento 2.4.6; ^ includes 2.4.7 to 2.4.9 (103.0.7-103.0.9).
        $this->assertSame('^103.0.6', $require['magento/framework']);
        $this->assertArrayHasKey('ext-sodium', $require);
    }

    public function testModuleXmlAndRegistration(): void
    {
        $xml = simplexml_load_file($this->root() . '/etc/module.xml');
        $this->assertNotFalse($xml);
        $this->assertSame(self::MODULE, (string) $xml->module['name']);
        $this->assertStringContainsString(
            "'" . self::MODULE . "'",
            (string) file_get_contents($this->root() . '/registration.php')
        );
    }

    public function testLicenceIsOsl3(): void
    {
        $licence = (string) file_get_contents($this->root() . '/LICENSE');
        $this->assertStringStartsWith('Open Software License ("OSL") v. 3.0', $licence);
    }

    /**
     * A preview's README opens with the pre-release notice; a release's README (the block
     * removed) has none, and opens with the module's name.
     *
     * @return void
     */
    public function testReadmePreReleaseNoticeOnlyInPreviews(): void
    {
        $readme = (string) file_get_contents($this->root() . '/README.md');
        if (strpos($readme, '<!-- pre-release -->') !== false) {
            $visible = trim((string) preg_replace('/<!--.*?-->/s', '', $readme));
            $this->assertStringStartsWith('**Pre-release, not for production stores.**', $visible);
            $readme = (string) preg_replace('/<!-- pre-release -->.*?<!-- \/pre-release -->\n*/s', '', $readme);
        }
        $this->assertStringNotContainsStringIgnoringCase('pre-release', $readme);
        $this->assertStringStartsWith('# Chooza AI-Ready Catalog for Magento 2', $readme);
    }

    /**
     * module:uninstall runs Setup\Uninstall only for a module in setup_module, and Magento
     * writes that row only for a module with a setup_version.
     *
     * @return void
     */
    public function testModuleHasASetupVersionSoUninstallRuns(): void
    {
        $xml = simplexml_load_file($this->root() . '/etc/module.xml');
        $this->assertNotFalse($xml);
        $this->assertNotSame('', (string) $xml->module['setup_version']);
    }
}
