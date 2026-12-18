---
name: wp-module-htaccess
title: Development
description: Lint, test, and workflow.
updated: 2026-12-18
---

# Development

PHP: `composer run lint`, `composer run fix`. i18n: see composer scripts. When cutting a release, update **docs/changelog.md**.

## Backward compatibility

Sites may run code that extends `Updater` or `Scanner`, and PHP 8 stops with a fatal error when a subclass's override doesn't match the parent's signature. Don't change the parameters of an existing public or protected method, and don't remove one: add a new method and keep the old one as a wrapper. Say in its docblock if the module no longer calls it, since an override of it then has no effect. `CompatibilityWPUnitTest` declares subclasses with every 1.1.0 signature and checks each method still exists.
