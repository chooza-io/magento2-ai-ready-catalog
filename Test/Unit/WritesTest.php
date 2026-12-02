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
 * Static check: the module writes only to its own flags, tables, settings and folders.
 *
 * Every write call in the module's code (not Test/) must either name one of the module's own
 * constants (a flag code or table name starting with chooza_arc_), or be on the reviewed list
 * below with the reason it is ours. A new write that is neither fails this test until it has
 * been looked at. Saving products, categories, orders or customers, or Magento settings
 * outside the module's section, is never allowed.
 */
class WritesTest extends TestCase
{
    /** Write calls: the first argument is what is written to. */
    private const CALLS = 'saveFlag|deleteFlag|insert|insertMultiple|insertOnDuplicate|insertArray|update|delete'
        . '|dropTable|truncateTable|query|writeFile|copyFile|renameFile|openFile|create|touch';

    /** The variables that hold a writable directory (create() elsewhere is a factory). */
    private const DIRECTORIES = ['$var', '$media', '$write'];

    /** Reviewed writes whose target isn't a constant: "file: call(first argument" => why it is ours. */
    private const REVIEWED = [
        'Model/Connect/Connection.php: deleteFlag($flag' => 'loops over the class\'s own flag constants',
        'Model/Connect/Sync.php: deleteFlag($flag' => 'loops over the class\'s own flag constants',
        'Model/Scan/ItemStore.php: update($products' => '$products is $this->table(self::PRODUCTS)',
        'Model/Scan/ItemStore.php: query($db->updateFromSelect(' => 'updates chooza_arc_ tables from a select',
        'Model/Scan/ItemStore.php: delete($this->table($table)' => '$table loops over ITEMS and ISSUES',
        'Model/Scan/ItemStore.php: update(' => 'the table is on the next line: $this->table(self::PRODUCTS)',
        'Setup/Uninstall.php: dropTable($setup->getTable($table)' => '$table loops over ITEMS, ISSUES, PRODUCTS',
        'Setup/Uninstall.php: delete($setup->getTable(\'core_config_data\')' => 'only path LIKE chooza_arc/%',
        'Setup/Uninstall.php: delete($setup->getTable(\'flag\')' => 'only flag_code LIKE chooza_arc_%',
        'Setup/Uninstall.php: delete($setup->getTable(\'queue_message_status\')' => 'only our scan queue',
        'Setup/Uninstall.php: delete($setup->getTable(\'queue\')' => 'only the chooza_arc.scan.step queue',
        'Setup/Uninstall.php: delete($setup->getTable(\'queue_message\')' => 'only topic chooza_arc.scan.step',
        'Setup/Uninstall.php: delete($setup->getTable(\'cron_schedule\')' => 'only job codes chooza_arc_%',
        'Setup/Uninstall.php: delete($setup->getTable(\'ui_bookmark\')' => 'only the grid chooza_arc_report_listing',
        'Model/Feed/Builder.php: openFile($temp' => 'var/chooza_arc/feed-<store>.jsonl.tmp',
        'Model/Feed/Builder.php: renameFile($temp' => 'var/chooza_arc/feed-<store>.jsonl.tmp to .jsonl',
        'Model/Feed/Builder.php: create($folder' => 'pub/media/chooza_arc/<token>',
        'Model/Feed/Builder.php: writeFile($dir . \'/index.html\'' => 'pub/media/chooza_arc and its token folders',
        'Model/Feed/Builder.php: copyFile($source' => 'var/chooza_arc to pub/media/chooza_arc/<token>/',
        'Model/Feed/Builder.php: delete($path' => 'entries read from pub/media/chooza_arc',
        'Model/Feed/Builder.php: delete($inner' => 'entries read from a pub/media/chooza_arc folder',
    ];

    /**
     * @return void
     */
    public function testEveryWriteIsTheModulesOwn(): void
    {
        $files = $this->files();
        $constants = $this->constants($files);
        $unknown = [];
        $seen = [];
        // The rest of the line is read ahead without consuming it: every call on a line counts.
        $pattern = '/(\$[A-Za-z]+|\$this->[A-Za-z]+(?:\(\))?)->(' . self::CALLS . ')\((?=([^\n]*))/';
        foreach ($files as $relative => $code) {
            preg_match_all($pattern, $code, $matches, PREG_SET_ORDER);
            foreach ($matches as [, $receiver, $call, $rest]) {
                if (in_array($call, ['create', 'touch'], true) && !in_array($receiver, self::DIRECTORIES, true)) {
                    continue;
                }
                $arg = $this->firstArgument($rest);
                if ($this->ownConstant($arg, $constants) || $this->ownTable($arg, $constants)) {
                    continue;
                }
                $key = "$relative: $call($arg";
                if (isset(self::REVIEWED[$key])) {
                    $seen[$key] = true;
                    continue;
                }
                $unknown[] = $key;
            }
        }
        $this->assertSame([], $unknown, 'Writes to something that may not be the module\'s own');
        $stale = array_values(array_diff(array_keys(self::REVIEWED), array_keys($seen)));
        $this->assertSame([], $stale, 'Reviewed entries that no longer match a write');
    }

    /**
     * @return void
     */
    public function testNeverSavesCatalogOrSettingsOutsideItsSection(): void
    {
        $forbidden = '/->save\(|->saveAttribute\(|Config\\\\Storage\\\\WriterInterface|ProductRepositoryInterface'
            . '|CategoryRepositoryInterface|OrderRepositoryInterface|CustomerRepositoryInterface/';
        $found = [];
        foreach ($this->files() as $relative => $code) {
            if (preg_match($forbidden, $code) === 1) {
                $found[] = $relative;
            }
        }
        $this->assertSame([], $found);
    }

    /**
     * Whether an argument is one of the module's constants with a chooza_arc value.
     *
     * @param string $arg First argument.
     * @param array<string, string> $constants Constant name to value.
     * @return bool
     */
    private function ownConstant(string $arg, array $constants): bool
    {
        return preg_match('/^(?:self|static|[A-Z][A-Za-z]*)::([A-Z_]+)$/', $arg, $m) === 1
            && strpos($constants[$m[1]] ?? '', 'chooza_arc') === 0;
    }

    /**
     * Whether an argument is $this->table(<own constant>) or $setup->getTable(<own constant>).
     *
     * @param string $arg First argument.
     * @param array<string, string> $constants Constant name to value.
     * @return bool
     */
    private function ownTable(string $arg, array $constants): bool
    {
        return preg_match('/^\$(?:this|setup)->(?:table|getTable)\(([A-Za-z]+::[A-Z_]+)\)$/', $arg, $m) === 1
            && $this->ownConstant($m[1], $constants);
    }

    /**
     * The call's first argument: up to the first comma or closing bracket outside brackets.
     *
     * @param string $rest The rest of the line after "(".
     * @return string
     */
    private function firstArgument(string $rest): string
    {
        $depth = 0;
        $out = '';
        foreach (str_split($rest) as $char) {
            if ($depth === 0 && ($char === ',' || $char === ')')) {
                break;
            }
            $depth += $char === '(' ? 1 : ($char === ')' ? -1 : 0);
            $out .= $char;
        }
        return trim($out);
    }

    /**
     * Constant name to string value across the module (a chooza_arc value wins a clash).
     *
     * @param array<string, string> $files Code by path.
     * @return array<string, string>
     */
    private function constants(array $files): array
    {
        $out = [];
        foreach ($files as $code) {
            preg_match_all('/const\s+([A-Z_]+)\s*=\s*\'([^\']*)\'/', $code, $m, PREG_SET_ORDER);
            foreach ($m as [, $name, $value]) {
                if (!isset($out[$name]) || strpos($value, 'chooza_arc') === 0) {
                    $out[$name] = $value;
                }
            }
        }
        return $out;
    }

    /**
     * The module's PHP code by path; Test/ and the generated shared evaluator left out.
     *
     * @return array<string, string>
     */
    private function files(): array
    {
        $root = dirname(__DIR__, 2);
        $out = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            $relative = str_replace('\\', '/', substr((string) $file, strlen($root) + 1));
            if (!preg_match('/\.(php|phtml)$/', $relative)
                || strpos($relative, 'Test/') === 0
                || strpos($relative, 'Model/CatalogQuality/') === 0
            ) {
                continue;
            }
            $out[$relative] = (string) file_get_contents((string) $file);
        }
        ksort($out);
        return $out;
    }
}
