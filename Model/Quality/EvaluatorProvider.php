<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\Quality;

use Chooza\AiReadyCatalog\Model\CatalogQuality\Evaluator;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\Module\Dir;
use Magento\Framework\Module\Dir\Reader;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * The shared catalog-quality evaluator, with this module's copy of the rules.
 */
class EvaluatorProvider
{
    /**
     * @var Reader
     */
    private $moduleReader;

    /**
     * @var File
     */
    private $file;

    /**
     * @var Json
     */
    private $json;

    /**
     * @var Evaluator|null
     */
    private $evaluator;

    /**
     * @param Reader $moduleReader Module folders.
     * @param File $file File reader.
     * @param Json $json JSON decoder.
     */
    public function __construct(Reader $moduleReader, File $file, Json $json)
    {
        $this->moduleReader = $moduleReader;
        $this->file = $file;
        $this->json = $json;
    }

    /**
     * The evaluator (built once per request).
     *
     * @return Evaluator
     */
    public function get(): Evaluator
    {
        if ($this->evaluator === null) {
            $path = $this->moduleReader->getModuleDir(Dir::MODULE_ETC_DIR, 'Chooza_AiReadyCatalog')
                . '/../Model/CatalogQuality/rules.json';
            $rules = $this->json->unserialize($this->file->fileGetContents($path));
            $this->evaluator = new Evaluator(is_array($rules) ? $rules : []);
        }
        return $this->evaluator;
    }
}
