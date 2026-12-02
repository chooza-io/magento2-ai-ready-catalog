<?php
/**
 * Chooza AI-Ready Catalog.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Block\Adminhtml\System\Config;

use Chooza\AiReadyCatalog\Model\LlmsTxt\Service;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

/**
 * llms.txt, per store view: on or off, the address, and what stops it (with a link to what
 * already answers at /llms.txt, so the merchant can see it for themselves).
 */
class LlmsStatus extends Field
{
    /**
     * @var Service
     */
    private $llms;

    /**
     * @param Context $context Context.
     * @param Service $llms llms.txt.
     * @param array $data Data.
     */
    public function __construct(Context $context, Service $llms, array $data = [])
    {
        $this->llms = $llms;
        parent::__construct($context, $data);
    }

    /**
     * The status list.
     *
     * @param AbstractElement $element The field.
     * @return string
     */
    protected function _getElementHtml(AbstractElement $element)
    {
        $escaper = $this->_escaper;
        $html = '<ul class="chooza-arc-llms-status">';
        foreach ($this->_storeManager->getStores(false) as $store) {
            if (!$store->getIsActive()) {
                continue;
            }
            $storeId = (int) $store->getId();
            $url = rtrim((string) $store->getBaseUrl(), '/') . '/llms.txt';
            $conflicts = $this->llms->conflicts($store);
            $check = $this->llms->lastCheck($storeId);
            $html .= '<li dir="auto"><strong><bdi>' . $escaper->escapeHtml($store->getName()) . '</bdi>:</strong> ';
            if ($conflicts !== []) {
                $html .= $escaper->escapeHtml(__('can’t be turned on here:')) . '<ul>';
                foreach ($conflicts as $code => $reason) {
                    $html .= '<li dir="auto">' . $escaper->escapeHtml($reason);
                    if ($code === 'served') {
                        $html .= ' <a href="' . $escaper->escapeUrl($url) . '" target="_blank" rel="noopener"><bdi>'
                            . $escaper->escapeHtml($url) . '</bdi></a>';
                    }
                    $html .= '</li>';
                }
                $html .= '</ul>';
            } elseif ($this->llms->isEnabled($storeId)) {
                $html .= $escaper->escapeHtml(__('on. Available to AI tools that read llms.txt at'))
                    . ' <a href="' . $escaper->escapeUrl($url) . '" target="_blank" rel="noopener"><bdi>'
                    . $escaper->escapeHtml($url) . '</bdi></a>';
            } else {
                $html .= $escaper->escapeHtml(__('off.'));
            }
            if ($check['result'] === 'any_page' && !$this->llms->isEnabled($storeId)) {
                $html .= '<br/>' . $escaper->escapeHtml(__(
                    'Your site answers /llms.txt with a web page (%1), and it answers a made-up address the same '
                    . 'way, so this looks like your theme’s page for missing addresses, not an llms.txt. It doesn’t '
                    . 'stop us. See it for yourself:',
                    $this->llms->found($check)
                )) . ' <a href="' . $escaper->escapeUrl($url) . '" target="_blank" rel="noopener"><bdi>'
                    . $escaper->escapeHtml($url) . '</bdi></a>';
            } elseif ($check['result'] === 'unknown' && (int) $check['at'] > 0) {
                $html .= '<br/>' . $escaper->escapeHtml(__(
                    'We couldn’t read /llms.txt from your site to double-check it (your server may block requests '
                    . 'to itself). The other checks still apply.'
                ));
            }
            $html .= '</li>';
        }
        // A POST with the form key (it makes requests and saves the result); this block sits
        // inside the configuration form, so the button posts a form of its own.
        $init = ['Chooza_AiReadyCatalog/js/post-button' => ['url' => $this->getUrl('chooza_arc/llms/check')]];
        $html .= '</ul><p><button type="button" class="action-secondary" data-mage-init="'
            . $escaper->escapeHtmlAttr((string) json_encode($init)) . '">'
            . $escaper->escapeHtml(__('Check for another llms.txt again')) . '</button></p>';
        return $html;
    }
}
