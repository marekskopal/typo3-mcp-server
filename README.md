# TYPO3 extension `ms_mcp_server`

[![Latest version](https://img.shields.io/packagist/v/marekskopal/typo3-mcp-server?label=version)](https://packagist.org/packages/marekskopal/typo3-mcp-server)
[![TYPO3 13](https://img.shields.io/badge/TYPO3-13-orange.svg)](https://get.typo3.org/version/13)
[![TYPO3 14](https://img.shields.io/badge/TYPO3-14-orange.svg)](https://get.typo3.org/version/14)
[![Downloads](https://img.shields.io/packagist/dt/marekskopal/typo3-mcp-server)](https://packagist.org/packages/marekskopal/typo3-mcp-server)
[![CI](https://github.com/marekskopal/typo3-mcp-server/actions/workflows/ci.yml/badge.svg)](https://github.com/marekskopal/typo3-mcp-server/actions/workflows/ci.yml)

This extension adds an [MCP (Model Context Protocol)](https://modelcontextprotocol.io/) server to TYPO3. AI clients such as Claude, Cursor or GitHub Copilot can use it to manage pages, content, files and extension records with the permissions of a backend user.

Features:

* Tools for pages, content elements, files, translations, redirects, Scheduler tasks and TypoScript
* Tools for the tables of other extensions, such as `news`, based on their TCA
* Remote access with OAuth 2.1 and the TYPO3 backend login, including MFA
* Local access over the TYPO3 console, without OAuth
* Support for workspaces
* Audit log in the TYPO3 log

|                    | URL                                                                                        |
|--------------------|--------------------------------------------------------------------------------------------|
| **Repository:**    | https://github.com/marekskopal/typo3-mcp-server                                            |
| **Documentation:** | [Documentation/Index.md](Documentation/Index.md)                                           |
| **TER:**           | https://extensions.typo3.org/extension/ms_mcp_server                                       |
| **Changelog:**     | [CHANGELOG.md](CHANGELOG.md)                                                               |

## Compatibility

| Version | TYPO3                  | PHP       | Support                              |
|---------|------------------------|-----------|--------------------------------------|
| 1.x     | 13.4.42+ and 14.3.14+  | 8.3 - 8.5 | features, bugfixes, security updates |
| 0.x     | 13.4 and 14            | 8.3+      | none                                 |

## Installation

```bash
composer require marekskopal/typo3-mcp-server
vendor/bin/typo3 extension:setup
```

The extension requires a Composer-based TYPO3 installation, because the package in the TYPO3 Extension Repository does not contain the MCP SDK.

## Quick start

These examples use Claude Code. For Claude Desktop, Cursor, GitHub Copilot and other clients see [Connecting a client](Documentation/Clients.md).

**Local**, on the machine TYPO3 runs on, as the backend user `editor`:

```bash
claude mcp add typo3 -- php /path/to/project/vendor/bin/typo3 mcp:server --user=editor
```

**Remote**, with a login to the TYPO3 backend in the browser:

```bash
claude mcp add --transport http typo3 https://example.com/mcp
```

You can then give the client tasks such as:

* "Create a page 'Services' below the homepage with three subpages and a short introduction on each."
* "Translate page 12 and its content into German."
* "List all hidden pages below 'Products'."

## Security

* A client can only do what its backend user is allowed to do. Create a separate user with limited permissions for AI clients instead of using an administrator.
* **Changes are live immediately**, unless the user works in a workspace. To review changes first, install `typo3/cms-workspaces` and give the user access to a workspace only.
* Tables of other extensions are not available until an administrator enables them.

More about this in [Authentication and access](Documentation/Authentication.md). Please report security issues as described in [SECURITY.md](SECURITY.md), not in a public issue.

## Documentation

* [Installation](Documentation/Installation.md)
* [Connecting a client](Documentation/Clients.md)
* [Authentication and access](Documentation/Authentication.md)
* [Configuration](Documentation/Configuration.md)
* [Tools](Documentation/Tools.md)
* [Extension tables](Documentation/ExtensionTables.md)
* [Administration](Documentation/Administration.md)
* [Development](Documentation/Development.md)

## Contributing

Bug reports and pull requests are welcome on [GitHub](https://github.com/marekskopal/typo3-mcp-server/issues). See [Development](Documentation/Development.md) for the setup and the checks.

## License

GPL-2.0-or-later, see [LICENSE](LICENSE).
