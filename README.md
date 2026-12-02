<!-- pre-release -->

**Pre-release, not for production stores.**

This is the `next` branch: work in progress, published so its tests run in public CI. It can change or break at any time. There is no release yet; when there is, install a tagged version instead.

<!-- /pre-release -->

# AI-Ready Catalog by Chooza for Magento 2

A free Magento 2 module that checks your product data for AI shopping tools and builds a product feed in OpenAI's format for ChatGPT.

## What it does (planned for 1.0)

- **Product data report:** a score for each product and for your catalog, per store view, with the issues to fix first (missing GTINs, brands, images, attributes and more), filters, CSV export and a link to edit each product.
- **Product feed in OpenAI's format:** one file per store view, rebuilt in the background. We don't submit anything to OpenAI. To use the feed you have to apply to OpenAI and be approved, and OpenAI's standard upload is US-first; other markets need OpenAI's confirmation.
- **llms.txt (optional, off by default):** a short text file at the root of your site that lists your key pages. It is available to AI tools that read llms.txt. If your store already has one, or another module provides it, this module says so and doesn't replace it.
- **Connect to Chooza (optional):** only if you click Connect, your products are sent to Chooza, an AI shopping assistant for your store. Nothing leaves your store before that. Chooza's shopping assistant is a paid service with a free trial.

The module adds nothing to your product pages or the rest of your storefront.

## Requirements

- Magento Open Source or Adobe Commerce 2.4.6 to 2.4.9
- PHP 8.1 to 8.5, with the `sodium` extension

## Installation

After the first release:

```
composer require chooza/module-ai-ready-catalog
bin/magento module:enable Chooza_AiReadyCatalog
bin/magento setup:upgrade
```

## Development

This repository is a published copy: Chooza develops the module elsewhere and publishes each version here. Issues are welcome; pull requests are read, and accepted changes come back in a later published version.

The rules behind the report are Chooza's shared catalog-quality rules (`Model/CatalogQuality/rules.json`), the same rules as the WooCommerce plugin and the Chooza AI visibility checker. They are tested against shared fixtures in `Test/CatalogQuality/`.

## Licence

[Open Software License 3.0](LICENSE) (OSL-3.0).

OpenAI and ChatGPT are trademarks of OpenAI. This module is not affiliated with or endorsed by OpenAI.
