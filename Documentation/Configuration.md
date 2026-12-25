# Configuration

All settings are in the backend under the extension configuration of `ms_mcp_server`. Lifetimes and windows are in seconds.

## Endpoint

| Setting | Default | Description |
|---------|---------|-------------|
| `mcpBasePath` | `/mcp` | Path of the MCP server and its OAuth endpoints. It has to start with `/` and can have several segments, for example `/api/mcp`. |
| `dynamicClientRegistrationEnabled` | `1` | Allow clients to register themselves. With `0`, `/mcp/oauth/register` answers `403` and clients have to be created in the backend module. |

## Tokens and sessions

| Setting | Default | Description |
|---------|---------|-------------|
| `accessTokenLifetime` | `3600` (1 hour) | Lifetime of an access token |
| `refreshTokenLifetime` | `2592000` (30 days) | Lifetime of a refresh token. Each refresh issues a new one. |
| `refreshTokenMaxLifetime` | `7776000` (90 days) | Maximum lifetime of an authorization. After it, the user has to authorize the client again. |
| `codeLifetime` | `60` | Lifetime of an authorization code |
| `sessionLifetime` | `86400` (1 day) | Time after which an unused MCP session expires |

The requests of one session run one after another; different sessions run in parallel. A request that waits longer than 30 seconds gets `503`. The lock uses TYPO3's locking API and works within one server only.

## Rate limits

The OAuth endpoints are limited per IP address. A client over the limit gets `429` with a `Retry-After` header. Set `rateLimitEnabled` to `0` to turn the limits off.

| Endpoint | Setting | Default | Window setting | Default |
|----------|---------|---------|----------------|---------|
| Consent screen | `rateLimitAuthorizeGet` | `20` | `rateLimitAuthorizeGetWindow` | `300` |
| Confirming the consent | `rateLimitAuthorize` | `5` | `rateLimitAuthorizeWindow` | `300` |
| Token | `rateLimitToken` | `20` | `rateLimitTokenWindow` | `300` |
| Registration | `rateLimitRegister` | `10` | `rateLimitRegisterWindow` | `3600` |
| Revocation | `rateLimitRevoke` | `20` | `rateLimitRevokeWindow` | `300` |

## Audit log

| Setting | Default | Description |
|---------|---------|-------------|
| `auditLogLevel` | `mutations` | Which calls are written to TYPO3's log, see [Audit log](Administration.md#audit-log) |
