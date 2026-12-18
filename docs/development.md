---
name: wp-module-htaccess
title: Development
description: Lint, test, and workflow.
updated: 2026-12-18
---

# Development

PHP: `composer run lint`, `composer run fix`. i18n: see composer scripts. When cutting a release, update **docs/changelog.md**.

## Backward compatibility

Sites may run code that extends `Updater` or `Scanner`, and PHP 8 stops with a fatal error when a subclass's override doesn't match the parent's signature. Don't change the parameters of an existing public or protected method: add a new method and keep the old one as a wrapper. `CompatibilityWPUnitTest` declares subclasses with every 1.1.0 signature to check this.
