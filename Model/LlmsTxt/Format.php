<?php
/**
 * AI-Ready Catalog by Chooza.
 *
 * @copyright Chooza
 * @license   https://opensource.org/license/osl-3-0 OSL-3.0
 */
declare(strict_types=1);

namespace Chooza\AiReadyCatalog\Model\LlmsTxt;

/**
 * The llms.txt text (llmstxt.org format), with the same rules as the Chooza AI visibility
 * checker's draft and the WooCommerce plugin: a "# name" line, an optional "> summary",
 * then link lists; one line per value, same-site http(s) links only, no duplicates, at most
 * 30 links. Plain PHP, so it is unit-tested on its own.
 */
class Format
{
    /** At most this many links in the file. */
    public const MAX_LINKS = 30;

    /**
     * The llms.txt text.
     *
     * @param string $origin The site's address (scheme and host, maybe a path).
     * @param string $name The store's name.
     * @param string $description One-line summary (may be empty).
     * @param array $sections Section heading to a list of ['label' => ..., 'url' => ...], in order.
     * @return string
     */
    public function render(string $origin, string $name, string $description, array $sections): string
    {
        $host = $this->host($origin);
        $name = $this->oneLine($name, 120);
        $lines = ['# ' . ($name !== '' ? $name : $host), ''];
        $summary = $this->oneLine($description, 300);
        if ($summary !== '') {
            $lines[] = '> ' . $summary;
            $lines[] = '';
        }
        $seen = [];
        $count = 0;
        foreach ($sections as $heading => $links) {
            $rows = [];
            foreach ($links as $link) {
                if ($count >= self::MAX_LINKS) {
                    break;
                }
                $href = $this->href((string) ($link['url'] ?? ''), $host);
                if ($href === null || isset($seen[$href])) {
                    continue;
                }
                $seen[$href] = true;
                $label = str_replace(['[', ']'], '', $this->oneLine((string) ($link['label'] ?? ''), 120));
                $rows[] = '- [' . ($label !== '' ? $label : $this->pathLabel($href)) . '](' . $href . ')';
                ++$count;
            }
            if ($rows !== []) {
                $lines[] = '## ' . $this->oneLine((string) $heading, 80);
                $lines[] = '';
                foreach ($rows as $row) {
                    $lines[] = $row;
                }
                $lines[] = '';
            }
        }
        while (end($lines) === '') {
            array_pop($lines);
        }
        return implode("\n", $lines) . "\n";
    }

    /**
     * Text safe for one Markdown line: no newlines, no leading heading, quote or list marks.
     *
     * @param string $value Text.
     * @param int $max Characters kept.
     * @return string
     */
    public function oneLine(string $value, int $max): string
    {
        $value = (string) preg_replace('/[\r\n]+/', ' ', $value);
        $value = (string) preg_replace('/\s+/u', ' ', $value);
        $value = trim((string) preg_replace('/^[#>\-*\s]+/u', '', $value));
        return mb_substr($value, 0, $max);
    }

    /**
     * The host without "www.", or '' for an address that doesn't parse.
     *
     * @param string $url Address.
     * @return string
     */
    private function host(string $url): string
    {
        $host = $this->parts($url)['host'];
        return $host !== '' ? (string) preg_replace('/^www\./i', '', strtolower($host)) : '';
    }

    /**
     * The link's address for Markdown, or null when it isn't an http(s) address on this site.
     *
     * @param string $url Address.
     * @param string $host The site's host, without "www.".
     * @return string|null
     */
    private function href(string $url, string $host): ?string
    {
        $scheme = strtolower($this->parts($url)['scheme']);
        if ($host === '' || !in_array($scheme, ['http', 'https'], true) || $this->host($url) !== $host) {
            return null;
        }
        return str_replace(['(', ')', ' '], ['%28', '%29', '%20'], $url);
    }

    /**
     * Scheme, host (without port or user) and path of an address.
     *
     * Parsed with the RFC 3986 appendix B expression; '' for a part that isn't there.
     *
     * @param string $url Address.
     * @return array
     */
    private function parts(string $url): array
    {
        $parts = ['scheme' => '', 'host' => '', 'path' => ''];
        if (preg_match('#^(?:([^:/?\#]+):)?(?://([^/?\#]*))?([^?\#]*)#', $url, $m) === 1) {
            $authority = (string) preg_replace('/^[^@]*@/', '', $m[2] ?? '');
            $parts = [
                'scheme' => $m[1] ?? '',
                'host' => (string) preg_replace('/:\d*$/', '', $authority),
                'path' => $m[3] ?? '',
            ];
        }
        return $parts;
    }

    /**
     * A label from the address when a page has no title: its path, "Home" for the root.
     *
     * @param string $href Address.
     * @return string
     */
    private function pathLabel(string $href): string
    {
        $path = $this->parts($href)['path'];
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- shows a readable path (e.g. Arabic) as a label.
        $path = $path === '' ? '/' : rawurldecode($path);
        return $path === '/' ? 'Home' : str_replace(['[', ']'], '', $path);
    }
}
