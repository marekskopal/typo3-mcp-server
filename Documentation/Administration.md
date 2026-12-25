# Administration

## Backend module

The module **MCP Server** in the group **System** is used to

- create and edit OAuth clients, including their redirect URIs and the backend user they are restricted to,
- view the tokens of a client and revoke them (revoking one token ends the whole authorization),
- enable [extension tables](ExtensionTables.md).

## Cleanup

`mcp:cleanup` removes data that is no longer needed:

- expired authorization codes and tokens
- expired MCP sessions
- old rate limit entries
- self-registered clients that have had no authorization for 30 days

Clients created in the backend module are kept. A revoked token is kept until its authorization would have expired, because its reuse is a sign that it was stolen.

Run the command once a day, either in the TYPO3 Scheduler with a task of the type **Execute console commands**, or with cron:

```cron
0 3 * * * cd /path/to/project && vendor/bin/typo3 mcp:cleanup >/dev/null 2>&1
```

## Audit log

Calls of tools, resources and prompts are written to TYPO3's log (`sys_log`) with the user, the duration, the result and the affected record. The setting `auditLogLevel` controls which ones:

| Value | Logged calls |
|-------|--------------|
| `all` | all |
| `mutations` (default) | writes, and all calls that failed |
| `errors` | only calls that failed |
| `off` | none |

`all` can produce thousands of entries in a single session, and `mcp:cleanup` does not remove them.

Simple arguments such as UIDs and search terms are logged with up to 100 characters. Of the fields that are written, only the names are logged, not the values.

Administrators can read the log in the backend or with the tool [`log_list`](Tools.md#backend-log).

## Errors

If TYPO3 refuses a write, the client gets TYPO3's own message. If an extension fails while reacting to a change, the client is told that the change may already have been saved. The details of such an error are only written to the TYPO3 log.
