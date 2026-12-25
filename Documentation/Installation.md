# Installation

## Requirements

- PHP 8.3 or later
- TYPO3 13.4.42 or later, or TYPO3 14.3.14 or later, installed with Composer

These are the first TYPO3 releases that include all security fixes published up to 2026-12-15. An installation without Composer is not supported, because the package in the TYPO3 Extension Repository does not contain the MCP SDK.

## Install

```bash
composer require marekskopal/typo3-mcp-server
vendor/bin/typo3 extension:setup
```

`extension:setup` creates the database tables.

Then [connect a client](Clients.md) and set up the [daily cleanup](Administration.md#cleanup).

## Update

```bash
composer update marekskopal/typo3-mcp-server
vendor/bin/typo3 extension:setup
```

Run `extension:setup` after every update, because a new version can add tables or columns. Restart the connected clients as well, since most of them read the list of tools only when they connect. The changes of each version are in the [changelog](https://github.com/marekskopal/typo3-mcp-server/blob/main/CHANGELOG.md).
