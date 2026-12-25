# Connecting a client

There are two ways to connect:

| | Local (stdio) | Remote (HTTP) |
|---|---|---|
| Use it when | the client runs on the same machine as TYPO3 | the client reaches TYPO3 over the network |
| Address | `vendor/bin/typo3 mcp:server` | `https://example.com/mcp` |
| Login | the backend user named with `--user` | OAuth with the TYPO3 backend login |

Clients read the tools and their descriptions when they connect. Restart the client or reconnect the server after an update of the extension and after changes to the [extension tables](ExtensionTables.md).

## Local connection

The client starts the server itself:

```bash
vendor/bin/typo3 mcp:server --user=editor
```

Without `--user` the server runs as the backend user `admin`. Anyone who can run this command can act as any backend user, as with every TYPO3 console command.

Most clients take this configuration:

```json
{
  "mcpServers": {
    "typo3": {
      "type": "stdio",
      "command": "php",
      "args": ["/path/to/project/vendor/bin/typo3", "mcp:server", "--user=editor"]
    }
  }
}
```

Use the absolute path of the project, because clients differ in the directory they start the server in. If `php` is not the version TYPO3 needs, use the absolute path of the right binary.

| Client | Where the configuration goes |
|--------|------------------------------|
| Claude Code | `.mcp.json` in the project, or `claude mcp add typo3 -- php /path/to/project/vendor/bin/typo3 mcp:server --user=editor` |
| Claude Desktop | `~/Library/Application Support/Claude/claude_desktop_config.json` on macOS, `%APPDATA%\Claude\claude_desktop_config.json` on Windows |
| Cursor | `.cursor/mcp.json` in the project, or `~/.cursor/mcp.json` |
| GitHub Copilot in VS Code | `~/.copilot/mcp-config.json`; add `"tools": ["*"]` to the entry |

## Remote connection

The server uses the [Streamable HTTP transport](https://modelcontextprotocol.io/specification/2025-03-26/basic/transports#streamable-http), MCP protocol version 2025-03-26 or later. The client opens a browser window, where you log in to the TYPO3 backend and authorize it. See [Authentication and access](Authentication.md).

```json
{
  "mcpServers": {
    "typo3": {
      "type": "http",
      "url": "https://example.com/mcp"
    }
  }
}
```

| Client | Where the configuration goes |
|--------|------------------------------|
| Claude Code | `.mcp.json` in the project, or `claude mcp add --transport http typo3 https://example.com/mcp` |
| Claude Desktop | **Settings > Connectors > Add custom connector**, with the URL `https://example.com/mcp` |
| Cursor | `.cursor/mcp.json` in the project, or `~/.cursor/mcp.json` |
| GitHub Copilot in VS Code | `~/.copilot/mcp-config.json`; add `"tools": ["*"]` to the entry |

Any other client that supports MCP over HTTP and OAuth 2.1 with PKCE can connect as well. It finds the OAuth endpoints through `/.well-known/oauth-authorization-server/mcp`.

If the site already uses the path `/mcp`, change it with the [`mcpBasePath`](Configuration.md#endpoint) setting.
