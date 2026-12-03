<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Setup;

use Chooza\AiReadyCatalog\Model\Connect\Connection;
use Chooza\AiReadyCatalog\Model\Feed\Builder;
use Chooza\AiReadyCatalog\Model\Scan\ItemStore;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem;
use Magento\Framework\Setup\ModuleContextInterface;
use Magento\Framework\Setup\SchemaSetupInterface;
use Magento\Framework\Setup\UninstallInterface;

/**
 * bin/magento module:uninstall Chooza_AiReadyCatalog --remove-data: disconnects from Chooza (if connected;
 * your products there are hidden and kept, disconnect with deletion first to remove them),
 * then removes the module's tables, settings, saved state, queued and scheduled jobs, grid
 * bookmarks and feed files.
 */
class Uninstall implements UninstallInterface
{
    /**
     * @var Filesystem
     */
    private $filesystem;

    /**
     * @var Connection
     */
    private $connection;

    /**
     * @param Filesystem $filesystem Files.
     * @param Connection $connection Connection to Chooza.
     */
    public function __construct(Filesystem $filesystem, Connection $connection)
    {
        $this->filesystem = $filesystem;
        $this->connection = $connection;
    }

    /**
     * @inheritdoc
     */
    public function uninstall(SchemaSetupInterface $setup, ModuleContextInterface $context)
    {
        $setup->startSetup();
        // Best effort, before the key is deleted: Chooza stops accepting this store's key.
        try {
            if ($this->connection->isConnected()) {
                $this->connection->request('POST', '/disconnect', ['deleteData' => false]);
            }
        } catch (\Throwable $e) {
            // Offline or Chooza unreachable: uninstalling goes on.
            unset($e);
        }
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
            $db->delete($setup->getTable('queue'), ['id IN (?)' => $queues]);
        }
        $db->delete($setup->getTable('queue_message'), ['topic_name = ?' => 'chooza_arc.scan.step']);
        $db->delete($setup->getTable('cron_schedule'), ['job_code LIKE ?' => 'chooza\_arc\_%']);
        $db->delete($setup->getTable('ui_bookmark'), ['namespace = ?' => 'chooza_arc_report_listing']);
        foreach ([DirectoryList::VAR_DIR, DirectoryList::MEDIA] as $dir) {
            $write = $this->filesystem->getDirectoryWrite($dir);
            if ($write->isExist(Builder::DIR)) {
                $write->delete(Builder::DIR);
            }
        }
        $setup->endSetup();
    }
}
