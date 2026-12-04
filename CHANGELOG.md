# Changelog

## 1.0.1

Release packaging fix; no functional changes from 1.0.0.

## 1.0.0

First release.

- Product data report, per store view: a score for each product and for the catalog, "Feed-ready: X of Y products" from the feed's own checks (with a warning when no product can go in the feed), and the issues to fix first: what OpenAI's feed requires first, then what helps, each labelled. A product grid with a filter per issue, CSV export (cells never read as spreadsheet formulas) and a link to edit each product.
- Product feed in OpenAI's format (JSONL), one per store view, rebuilt daily and after product changes, with the rows left out and why, a download in the admin, and an optional hard-to-guess public address that can be replaced. We don't submit anything to OpenAI: using the feed needs OpenAI's approval, and OpenAI's standard upload is US-first.
- llms.txt, optional and off by default, served by a router (no file written). It stays off, and says why in one sentence naming the store views, when something else already provides llms.txt: a file in pub/, a URL rewrite, another module (7 known llms.txt modules are recognised by name and setting) or any other answer at /llms.txt. Pages to list come from your CMS pages, without Magento's system pages.
- Connect to Chooza, optional: nothing is sent before you click Connect. Then one store view's products (never customers or orders) are sent, with your store's website address, catalog size and quality score, and kept in step after product edits, stock changes, disabling (including the product grid's mass actions) and deletes. Chooza's shopping assistant is a paid service with a free trial.
- Uninstall with `bin/magento module:uninstall Chooza_AiReadyCatalog --remove-data`: disconnects (best effort) and removes the module's tables, settings, saved state, queued and scheduled jobs, grid bookmarks and feed files.
- Adds nothing to your storefront (no layout, templates, JavaScript or CSS), so it works with any theme, including Hyvä.
- Admin in English and Arabic. Magento 2.4.6 to 2.4.9, PHP 8.1 to 8.5.

Not affiliated with or endorsed by OpenAI.
