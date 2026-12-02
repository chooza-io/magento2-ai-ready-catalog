<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Setup;

use Chooza\AiReadyCatalog\Model\Feed\Builder;
use Chooza\AiReadyCatalog\Model\Scan\ItemStore;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\UninstallInterface;

/**
 * bin/magento module:uninstall Chooza_AiReadyCatalog: removes the module's tables, settings,
 * saved state and feed files. Disconnect first if you want Chooza to delete your products too.
 */
class Uninstall implements UninstallInterface
{
    /**
     * @var Filesystem
     */
    private $filesystem;

    /**
     * @param Filesystem $filesystem Files.
     */
    public function __construct(Filesystem $filesystem)
    {
        $this->filesystem = $filesystem;
    }

    /**
     * @inheritdoc
     */
    public function uninstall(SchemaSetupInterface $setup, ModuleContextInterface $context)
    {
        $setup->startSetup();
        $db = $setup->getConnection();
        foreach ([ItemStore::ITEMS, ItemStore::ISSUES, ItemStore::PRODUCTS] as $table) {
            $db->dropTable($setup->getTable($table));
        }
        $db->delete($setup->getTable('core_config_data'), ['path LIKE ?' => 'chooza_arc/%']);
        $db->delete($setup->getTable('flag'), ['flag_code LIKE ?' => 'chooza\\_arc\\_%']);
        $queues = $db->fetchCol(
            $db->select()->from($setup->getTable('queue'), ['id'])->where('name = ?', 'chooza_arc.scan.step')
        );
        if ($queues !== []) {
            $db->delete($setup->getTable('queue_message_status'), ['queue_id IN (?)' => $queues]);
        }
        foreach ([DirectoryList::VAR_DIR, DirectoryList::MEDIA] as $dir) {
            $write = $this->filesystem->getDirectoryWrite($dir);
            if ($write->isExist(Builder::DIR)) {
                $write->delete(Builder::DIR);
            }
        }
        $setup->endSetup();
    }
}
