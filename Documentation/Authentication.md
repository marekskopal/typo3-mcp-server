# Authentication and access

Every connection acts as a backend user. TYPO3's permissions apply to everything it does: tables, fields, page permissions, page and file mounts, languages and workspaces.

A local connection names its user on the command line and needs no login. A remote connection uses OAuth 2.1 with PKCE (S256).

## Authorizing a client

1. The client opens `/mcp/oauth/authorize` in the browser.
2. If you are not logged in to the TYPO3 backend, you are sent to the backend login. Multi-factor authentication, account lockout and login logging work as usual. A user who is required to set up MFA has to do so first.
3. A consent screen shows the name of the client and the host the authorization goes to. A client that registered itself is marked as not verified by an administrator.
4. After you confirm, the client receives an access token and a refresh token for your user.

The authorization ends when a token is revoked, when the user's password is changed in the backend, or when it reaches its maximum lifetime. On TYPO3 v14 it also ends when the password is reset with the "forgot password" function.

## Registering clients

Clients can register themselves ([RFC 7591](https://datatracker.ietf.org/doc/html/rfc7591)). Anyone can then register a client under any name, so check the host on the consent screen before you confirm.

To allow only clients that an administrator created in the [backend module](Administration.md#backend-module), set `dynamicClientRegistrationEnabled` to `0`.

A redirect URI has to be an HTTPS address, an `http` address of the local machine, or a private scheme such as `com.example.app:/oauth`. It must not contain a fragment, user name, password or backslash, and has to be plain ASCII (use the `xn--` form of an international domain name).

A client can be restricted to one backend user. Every other user is then refused on the consent screen. Assigning the client to another user ends the access of the previous one.

## Closing the backend

MCP follows TYPO3's switches for closing the backend:

| Switch | Remote | Local |
|--------|--------|-------|
| `[BE][adminOnly] = 1` | administrators only, others get `403` | refused |
| `[BE][adminOnly] = 2` | administrators only, others get `403` | allowed |
| `[BE][adminOnly] = -1` | refused with `503` | refused |
| `backend:lock` | refused with `503` | allowed |

The consent screen follows the same rules. Tokens stay valid and work again once the backend is open. A local server checks this only when it starts.

`[BE][IPmaskList]` is not applied, because hosted clients connect from the servers of their vendor.

## Restricted tables and fields

- A table marked `adminOnly` in TCA, such as `sys_template`, is available to administrators only.
- A field marked `exclude` in TCA is available only to users who are allowed to edit it in the backend. Write tools report such a field in `ignoredFields`, and `table_schema` leaves it out.
- Pages outside the user's page mounts are reported as not found.

## Endpoints

| Path | Purpose |
|------|---------|
| `/mcp` | MCP server |
| `/mcp/oauth/authorize` | Authorization |
| `/mcp/oauth/token` | Tokens |
| `/mcp/oauth/revoke` | Revocation ([RFC 7009](https://datatracker.ietf.org/doc/html/rfc7009)) |
| `/mcp/oauth/register` | Client registration |
| `/.well-known/oauth-authorization-server/mcp` | Authorization server metadata ([RFC 8414](https://datatracker.ietf.org/doc/html/rfc8414)) |
| `/.well-known/oauth-protected-resource/mcp` | Resource metadata ([RFC 9728](https://datatracker.ietf.org/doc/html/rfc9728)) |

With another [`mcpBasePath`](Configuration.md#endpoint) the paths change accordingly. For `/api/mcp`, for example, the metadata is at `/.well-known/oauth-authorization-server/api/mcp`. Make sure the web server passes the `/.well-known/` paths to TYPO3.
