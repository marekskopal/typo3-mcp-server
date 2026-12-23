# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

TYPO3 CMS extension (`ms_mcp_server`) that implements an MCP (Model Context Protocol) server for TYPO3 administration. It exposes tools for CRUD operations on pages, content elements, files, and dynamically configured extension tables via the MCP protocol, using OAuth 2.1 with PKCE for authentication linked to backend users.

## Commands

```bash
# Static analysis (level max, strict)
vendor/bin/phpstan analyse

# Code style check
vendor/bin/phpcs

# Code style fix
vendor/bin/phpcbf

# Run tests
vendor/bin/phpunit

# Install dependencies
composer install

# Clean up expired tokens and sessions
vendor/bin/typo3 mcp:cleanup

# Serve MCP over stdio for a local AI client (the README's recommended local setup)
vendor/bin/typo3 mcp:server --user=admin
```

## Architecture

**Flow:** HTTP request to `/mcp` → `McpServerMiddleware` (Bearer token auth via OAuth) → `AuthorizationService` → `BackendUserBootstrap` → `McpServerFactory` → MCP SDK `Server` with `StreamableHttpTransport` → Tool execution → JSON response.

**Stdio Flow:** `mcp:server --user=<username>` → `BackendUserBootstrap` → `McpServerFactory` → MCP SDK `Server` with `StdioTransport`. No OAuth: the CLI caller is already trusted, and the backend user is named on the command line. This is the path the README recommends for local AI clients.

**OAuth Flow:** `/.well-known/oauth-authorization-server/mcp` (RFC 8414 path-insert) → `OAuthMiddleware` handles `/mcp/oauth/authorize`, `/mcp/oauth/token`, `/mcp/oauth/register`, `/mcp/oauth/revoke` endpoints. Uses PKCE (S256), dynamic client registration (RFC 7591), token revocation (RFC 7009), protected resource metadata (RFC 9728), and IP-based rate limiting (configurable per-endpoint, 429 Too Many Requests with Retry-After). Authentication is delegated to TYPO3's real backend login: an unauthenticated `authorize` GET sets an HMAC-signed `mcp_oauth_continuation` cookie carrying the authorize URL and 302s to `/typo3/login`; the same middleware is also registered in the backend stack and bounces `/typo3/main` post-login back to the authorize endpoint, where a single-click consent screen renders outside the backend shell (so the localhost-callback 302 isn't subject to the backend's CSP).

**Key classes (all in `Classes/`):**
- `Middleware/McpServerMiddleware` — PSR-15 middleware intercepting `/mcp` requests, handles auth and delegates to MCP SDK
- `Middleware/OAuthMiddleware` — Handles OAuth 2.1 flows (authorize, token, register, revoke, metadata) with IP-based rate limiting
- `OAuth/AuthorizationService` — Creates auth codes, exchanges codes for tokens, validates access tokens, refreshes tokens, revokes tokens. Token lifetimes are configurable via extension settings.
- `OAuth/ClientRepository` — Manages OAuth clients (find, validate redirect URIs, register)
- `OAuth/RateLimitService` — IP-based rate limiting for OAuth endpoints with configurable per-endpoint limits and fixed-window counters
- `OAuth/PkceVerifier` — S256 PKCE verification
- `OAuth/OAuthTokenPair` — DTO for access/refresh token pairs
- `OAuth/AuthorizeParamsValidator` — Shared OAuth authorize-param validation (used by `OAuthMiddleware` on both GET and POST)
- `OAuth/DynamicRegistrationPolicy` — Reads the `dynamicClientRegistrationEnabled` setting; when off, `OAuthMiddleware` answers `/mcp/oauth/register` with 403 and drops `registration_endpoint` from the RFC 8414 metadata. The consent screen always shows the redirect target host and flags `dynamically_registered` clients as unverified; `ClientRepository::normalizeClientName()` strips control/format characters from registrant-supplied names
- `OAuth/OAuthContinuationCookie` — HMAC-signed cookie that carries the relative authorize URL across the `/typo3/login` round-trip; signed with `$GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey']`, 600s TTL, `HttpOnly; SameSite=Lax; Secure` when on HTTPS
- `Authentication/BackendUserBootstrap` — Bootstraps a `BackendUserAuthentication` from a be_users record (via `createBackendUser()`, which uses `makeInstance()` so the `LoggerAware` user gets its logger — `writeUC()` logs unconditionally and is on the same redirects slug-hook path, #35) and gives it an anonymous, never-persisted session (`initializeSession()`). Core code reached from DataHandler hooks assumes one: EXT:redirects reacts to a slug change with `BackendUtility::setUpdateSignal()`, which hashes the session id in `getModuleData(…, 'ses')`. Core skips that on CLI only, so over HTTP a `pages_update` with a new slug wrote the row and then died in the hook.
- `Authentication/BackendAccessGuard` — `[BE][adminOnly]` and the `LOCK_BACKEND` file for MCP over HTTP, which core checks only in the backend middleware stack and login: `503` when locked or `adminOnly` < 0, `403` for a non-admin otherwise (never a 401, which would send the client into re-authorization). stdio needs no check, core refuses every CLI command unless `adminOnly` is `0` or `2`. Used by `McpServerMiddleware` and by the authorize GET/POST of `OAuthMiddleware`; the token endpoint is left open so clients survive a maintenance window. `[BE][IPmaskList]` is deliberately not applied
- `Server/McpServerFactory` — Builds the MCP Server instance; tools/resources/prompts are auto-discovered via DI tags, no hardcoded registration needed. Hands the builder **every** field of the `#[McpTool]`/`#[McpPrompt]`/`#[McpResource]` attribute — given only a name, the SDK falls back to the `execute` docblock, which is empty, and clients got tools without descriptions (#36). Wires `DatabaseSessionStore` so MCP sessions survive container restarts, and `Typo3SessionLock` (`setSessionLock()`, opt-in in the SDK) so parallel requests of one session are serialized.
- `Server/Session/DatabaseSessionStore` — `Mcp\Server\Session\SessionStoreInterface` implementation backed by `tx_msmcpserver_mcp_session`. Bumps `last_activity` on read/exists for sliding TTL.
- `Server/Session/Typo3SessionLock` — `Mcp\Server\Session\SessionLockInterface` over TYPO3's `LockFactory` (exclusive + non-blocking, polled until a 30 s timeout; the SDK answers a timeout with 503). Used instead of the SDK's `SymfonyLockSessionLock` because symfony/lock is not part of a TYPO3 install. Its strategies only work within one machine. A new instance per `create()`, since it tracks the locks it holds. `mcp/sdk` 0.8 had no lock and sent responses through the session queue, so parallel tool calls on one session got each other's responses (#32).
- `Server/ErrorHandlingContainer` — Decorating PSR-11 container that wraps tool/resource instances with centralized error handling
- `Server/ErrorHandlingProxy` — Proxy that catches `\Throwable` from tool/resource methods, logs it, and converts to `ToolCallException`/`ResourceReadException`
- `Service/DataHandlerService` — Wraps TYPO3 DataHandler for create/update/delete operations (single and batch). `createRecord`/`updateRecord`/`updateRecords` run the field data through `MmFieldNormalizer` first, so every writer (generated tools, `pages_*`/`content_*`, `record_update_batch`) accepts MM fields in the same shapes. Every `process_datamap()`/`process_cmdmap()` goes through `run()`: DataHandler's `errorLog` (TYPO3's own editor-facing refusals) is relayed as a `ToolCallException`, and a `\Throwable` from a hook becomes a `ToolCallException` naming the exception class and code and warning that the change may already have been applied — hooks run after the row is written. In a workspace, deletes go through `deleteInWorkspace()`: core's `deleteAction()` *discards* a record's delete placeholder or move pointer instead of deleting, so an already deleted record is refused (`deleteRecords()` skips it), a moved one has its move undone and is then deleted in one transaction (so a refusal keeps the move and edits; its version uid, which reads return on the new page, is accepted), any other version uid is refused, and batches run record by record because deleting a parent also marks its translations as deleted (TMS-77). The raw message goes to the injected `LoggerInterface` only, since it can embed SQL.
- `Service/RecordService` — Read operations via QueryBuilder (findByUid, findByPid, search with pagination capped at 500, count). `findByPid` orders by the table's TCA `sortby` (`TcaSchemaService::getSortByField()`), then uid, so the list tools match the page tree and page module. Outside the live workspace, `findByPid`/`search` fetch-overlay-slice and return `hasMore` instead of `total` (a SQL COUNT cannot be workspace-overlaid), and `count()` returns `array{count: int, exact: bool}` from the overlaid set. Every row that leaves it passes through `MmRelationResolver` for the fields that were selected; `search()`/`count()` reject a condition on an MM field with a `ToolCallException`, because the column only holds the relation count.
- `Service/MmRelationResolver` — Replaces the value of a selected MM select/group field with the list of related UIDs (a `group` allowing several tables gets `table_uid` strings). Uses core's `RelationHandler` (`start()` with the MM table, then `processDeletePlaceholder()`), never hand-written SQL, so `MM_opposite_field`/`MM_match_fields` and the workspace purge match the backend. In a workspace it reads under `_ORIG_uid`, the version's uid, because DataHandler keys a version's MM rows by it. Resolves nothing unless an MM field was actually selected, so plain reads stay one query.
- `Service/MmFieldNormalizer` — Write-side counterpart: turns a JSON array or comma-separated string of UIDs into the comma list DataHandler expects, clears on empty, and rejects non-integer entries (or a bare uid on a multi-table `group`) with a `ToolCallException` naming the field. Non-MM fields pass through untouched.
- `Service/FlexFormFieldConverter` — FlexForm (`flex`) columns as objects (#40). `toWire()` turns the stored XML into `{"<sheet>": {"<field>": value}}` for every row `RecordService` returns; `toDataHandler()` (called from `DataHandlerService` create/update/batch-update/localize, only when a flex value is an array) turns the sheet-keyed or flat object into DataHandler's native `['data' => [sheet => ['lDEF' => [field => ['vDEF' => v]]]]]` after checking every name against the record's data structure, resolved from the stored row with the new values on top. DataHandler merges that into the stored XML, so partial objects are safe. Sections pass through as native arrays. FlexFormTools takes the raw TCA as a trailing argument that only exists on v14 (`TcaSchemaFactory` is internal on v13), hence the `arguments.count` ignore scoped to this file
- `Service/InlineRelationResolver` — The child UIDs of a record's inline (IRRE) fields (`TcaSchemaService::getInlineFields()`, only the ones the user may read) through core's `RelationHandler`, under the version uid in a workspace like `MmRelationResolver`. Child tables outside `tables_select` are skipped. Reached through `RecordService::findInlineChildren()`, which only `GetHandler` calls, and only when `TableToolConfig::$inlineFields` is non-empty, so lists and plain gets stay one query (#41)
- `Service/FileService` — File operations via TYPO3 ResourceStorage (storage/mount discovery, list, upload, copy, delete, move, rename, directory ops). Every operation on an existing file goes through `getFile()`, which checks the read permission and the mounts on the bare path first, because core's `getFileByIdentifier()` checks nothing and indexes an unknown file. `file_upload_from_url` accepts only plainly spelled hosts (cURL percent-decodes a host after our check) that resolve to a public address
- `Service/StoragePermissionService` — Applies a backend user's filemounts, `evaluatePermissions` and `file_permissions` to a `ResourceStorage`. Core's `StoragePermissionsAspect` only runs for backend requests; the MCP endpoint is a frontend/CLI context, so without this a non-admin would reach an entire storage rather than just their mounts.
- `Service/TcaSchemaService` — TCA field metadata extraction for schema introspection and dynamic tools. A column marked `exclude` is only reported to a user holding the matching `non_exclude_fields` grant (read from `$GLOBALS['BE_USER']`, fail-closed when absent), mirroring `BackendUtility::getAllowedFieldsForTable()`, which is what decides the columns of core's list module. `getLabelField()` returns TCA `ctrl.label`, which the search tools LIKE-match a plain-text `search` against. `select`/`group` columns are readable and writable whether or not they have an `MM` table; `getMMFields()` names the ones that do, and the schema marks them with `relation: mm`, `mm`, `foreignTable`/`allowed`, `minitems`/`maxitems`. `inline`, `file`, `category` and select/group **without** MM are unchanged.
- `Service/PermissionService` — Wraps `$GLOBALS['BE_USER']` permission APIs for table/page access checks and permission summaries. `getPermissionSummary()` reports `["*"]` for an admin's tables and languages and `[0]` for the web mounts, since an admin's empty group grants read as "no access" (#41). `canSelectTable()` also refuses a non-admin on a table marked `ctrl.adminOnly` (`isTableAdminOnly()`), not just one outside `tables_select`: core's list module hides such a table from them and `DataHandler::checkModifyAccessList()` refuses their writes, so the read path has to agree. `checkTableAccess()` (behind `permission_check_table`) routes `canSelect` through it and `getPermissionSummary()` drops such tables from `tablesSelect`, so the tools that predict the read path cannot disagree with it. This is what keeps the `typoscript_*` tools admin-only without any check of their own
- `Service/TypoScriptCompilerService` — Resolves the sys_template chain for a page (`resolveTemplateChain()`) and compiles the effective constants/setup (`compile()`), returned as flat dotted maps. Copies the sequence in core's own non-frontend caller, `Extbase\Configuration\BackendConfigurationManager::getTypoScriptSetup()`: `RootlineUtility` → `SysTemplateRepository::getSysTemplateRowsByRootline()` (**two arguments only** — v14 added a trailing `?VisibilityAspect`) → `FrontendTypoScriptFactory::createSettingsAndSetupConditions()` → `createSetupConfigOrFullSetup()`, with `cache.typoscript` wired in Services.yaml. Nearly everything it touches is `@internal` in core, which is why `phpstan.neon` carries four `internalClass`/`internal` ignores scoped to this one file — there is no public alternative. Since v13.1 a site and its sets provide TypoScript ahead of any `sys_template` row, so the site is resolved too (`NullSite` when the page is outside one) and the rootline is truncated at the site root for a `isTypoScriptRoot()` site. `resolveTemplateChain()` deliberately summarises each row rather than returning it: `constants`/`config` hold the full source. **`RootlineUtility::get()` is depth-keyed and `krsort()`ed** — iteration runs requested-page-first but key `0` is the site root, so never index it: `reset()` is the requested page (what the frontend passes as `page` to the condition matcher) and `ksort()` on a copy gives the top-down `fullRootLine`; truncation keeps the keys. The global-only fallback row is added when there are no sys_template rows and `SetRegistry::getSets(...)` resolves nothing — the *resolved* sets, as core checks, not the names in config.yaml. A `RootLineException` (unknown page) becomes a `ToolCallException` naming the page.
- `Service/WorkspaceContextService` — Current workspace id, workspace-awareness of a table, the `WorkspaceRestriction` applied to every read, and `overlay()`/`overlayMany()`. `overlay()` drops delete placeholders itself, because `BackendUtility::workspaceOL()` returns them with `t3ver_state` 2 rather than dropping the row (TMS-77). `isLive()` treats any id `<= 0` as live: `0` is the live workspace and a negative id is core's "no workspace access" sentinel (`-99`), not a workspace to overlay into.
- `Service/CacheService` — Thin wrapper over `CacheManager` for flushing all caches, the `pages` group, or one page by tag
- `Service/SiteLanguageService` — Resolves a page's site and returns its configured languages (id, title, locale, flag, enabled, hreflang)
- `Service/McpPathProvider` — Single source of truth for the endpoint paths, derived from the `mcpBasePath` setting. Everything that builds or matches an MCP/OAuth URL goes through it rather than hardcoding `/mcp`.
- `Service/BackendLayoutService` — Resolves the effective BackendLayout for a page via BackendLayoutView, returns structured DTOs with column positions and grid structure
- `Tool/Pages/*` — CRUD tools for pages table (use `#[McpTool]` attributes)
- `Tool/Content/*` — CRUD tools for tt_content table (use `#[McpTool]` attributes)
- `Tool/File/*` — File management tools (storage/mount list, list, search, get info, upload, upload from URL, copy, delete, move, rename, directory create/delete/move/rename, file reference add/list/remove — `file_reference_add` takes an optional `metadata` with the references' own values, one object for all or a per-file list keyed by sys_file uid; the references go on the parent's page — the page itself for `pages`, its `l10n_parent` for a page translation, as core's `TcaInline::addInlineFirstPid()` — and the field is written as the existing references followed by the new ones, under NEW ids **without an underscore** (`DataHandler::processRemapStack()` reads `NEW_x_y` as `<table>_<id>` and drops it, #51). DataHandler silently discards a reference whose file type the field's `allowed`/`disallowed` rules out, so the tool reads the field back and throws for those). Non-admins are confined to their filemounts; `file_storage_list` reports the valid roots and `file_list` on `/` returns the mount folders.
- `Tool/Schema/TableSchemaTool` — TCA field introspection for any table
- `Tool/Search/RecordSearchTool` — Search records in any table by field values with operators (eq, neq, like, gt, gte, lt, lte, in, null, notNull) and sorting
- `Tool/Search/RecordCountTool` — Count records without fetching them, with optional pid and search condition filtering
- `Tool/Search/PagesSearchTool` — Search pages by title (plain text LIKE) or JSON conditions
- `Tool/Search/ContentSearchTool` — Search content elements by header with language filtering
- `Tool/Search/SearchConditionParser` — Shared condition parsing for search tools. Per field it accepts a plain value (LIKE), an operator-keyed object (`{"like": "x"}`), the long `{"op", "value"}` form, a list (IN), a bool (eq 1/0) and null (IS NULL); **anything else is rejected** with a `ToolCallException` naming the field. It used to degrade an unrecognised object into `LIKE '%%'`, which matched every non-NULL row — `{"TSconfig":{"like":"msasl"}}` returned every page with any TSconfig.
- `Tool/Record/RecordCreateTool` — `record_create`, the generic create for any TCA table (`sys_category` and other tables with no create tool of their own); same field filtering, language field and `CreatePosition` as `content_create`, with DataHandler as the authority on whether the user may write the table (#41)
- `Tool/Batch/*` — Batch operations (record_delete_batch, record_update_batch, record_move_batch) for any table. All take `dryRun`, which reports the affected set without calling DataHandler; the result DTOs carry a `dryRun` flag so a preview is distinguishable from a real change.
- `Tool/Redirect/RedirectToolRegistrar` — Conditionally registers redirect management tools when `typo3/cms-redirects` is installed. Get/update/delete come from `TableToolFactory`; only the filtered list and the explicit-parameter create are hand-written.
- `Tool/Scheduler/SchedulerToolRegistrar` — Conditionally registers scheduler task tools when `typo3/cms-scheduler` is installed, with field lists introspected from the table because the columns vary by TYPO3 version. Get/update/delete come from `TableToolFactory`; only the task-type list is hand-written.
- `Tool/TypoScript/TypoScriptToolRegistrar` — CRUD tools for `sys_template` (`typoscript_list`/`_get`/`_create`/`_update`/`_delete`). Unlike the redirect and scheduler groups there is no extension to check: the TCA ships in `typo3/cms-frontend`, a hard dependency, not in the optional `typo3/cms-tstemplate`, so the gate is on the TCA itself. Get/update/delete come from `TableToolFactory`; only the filtered list and the explicit-parameter create are hand-written. No move and no batch tools — a `sys_template` move silently changes which pages inherit it. Field lists are hardcoded constants (as in the redirect registrar), not introspected: `basedOn` and `include_static_file` are plain CSV columns with **no** MM table, and `clear` is a bitmask (1 constants, 2 setup). Excluded from the `mcp.tool` tag by its own path in Services.yaml, so the two `#[McpTool]` classes beside it stay auto-discovered
- `Tool/TypoScript/TypoScriptRootlineTool`, `Tool/TypoScript/TypoScriptActiveTool` — Plain `#[McpTool]` classes over `TypoScriptCompilerService`. `typoscript_rootline` answers "why does this page get this TypoScript"; `typoscript_active` returns the compiled constants/setup as a flat dotted map, with `type` (`setup` default / `constants` / `both`) and an optional `path` filter, capped at `MAX_ENTRIES = 2000` per section with `truncated: true`. The compile is always whole-tree — `path` narrows the answer, not the work — which is why the core TypoScript cache is passed through
- `Tool/Workspace/WorkspaceToolRegistrar` — Conditionally registers workspace tools (`workspace_list`, `_get`, `_switch`, `_changes_list`, `_publish`, `_discard`, `_stage_set`) when `typo3/cms-workspaces` is installed. `workspace_switch` persists to `be_users.workspace_id`, so every later read and write in the session runs in that workspace. The version-level tools (`_publish`, `_discard`, `_stage_set`) take a free-form `table`, so `loadVersionRow()` requires it to be workspace-aware and pass `tables_select`, and binds the lookup to the caller's own `t3ver_wsid`; every refusal returns one message so the pair cannot be used as a uid oracle. `_stage_set` runs the `version`/`setStage` command: DataHandler ignores `t3ver_stage` in a datamap and resets it to 0.
- `Tool/Translation/*` — `record_translate` (localize a record into a target language via DataHandler, optionally with the translated `fields` in the same run) and `site_languages` (the languages configured for a page's site)
- `Tool/Permission/*` — Permission checking tools (check table read/write access, page-level permissions, full permission summary)
- `Tool/BackendUser/*` — Admin-only tools to list and inspect `be_users` (list with username/active/admin filters, get by uid). Sensitive fields (`password`, `mfa`) are never selected.
- `Tool/BackendGroup/*` — Admin-only tools to list and inspect `be_groups` (list with title filter, get by uid).
- `Tool/Helper/RowField` — Internal helper for typed extraction of fields from DB rows (excluded from `mcp.tool` auto-discovery)
- `Tool/Helper/MoveTarget` — Internal helper that translates the user-facing `targetPid`/`afterUid` pair into TYPO3 DataHandler's move/copy target convention (excluded from `mcp.tool` auto-discovery)
- `Tool/Helper/CreatePosition` — Turns the create tools' `pid` / `afterUid` / `position` into DataHandler's insert target. Default `bottom` resolves to "after `RecordService::findLastSortedUid()`" (last default/all-language record in TCA `sortby` order), because DataHandler's own default for a positive pid is *first* on the page (#38); `afterUid` must be on `pid`; a negative `pid` keeps its DataHandler meaning. Used by `pages_create`, `content_create` and `RecordCreation` (the generated create tools); `redirect_create`/`typoscript_create` do not take a position
- `Tool/Helper/UidListParser` — Parses the batch tools' comma-separated UID strings, capped at `MAX_UIDS = 500` so one call cannot enqueue an unbounded DataHandler pass
- `Tool/Helper/ExplicitFields` — `merge($explicit, $fields, $writableFields)` for the create tools that take required values as parameters plus an optional `fields` JSON blob (`redirect_create`, `typoscript_create`): explicit wins, filtered to writable, dropped names returned as `ignoredFields`. Was pasted into each registrar before — the drift class behind TMS-31
- `Tool/Helper/FieldRejection` — Builds the one `ToolCallException` every writer throws when the writable-field filter leaves nothing, naming the table and the dropped fields. The filtering itself differs per tool (the create tools inject the language field), so only the refusal is shared — but it is the part a client reads, and it used to drift
- `Tool/Result/*` — The typed results every tool returns; see **Tool Result Convention**
- `Tool/Helper/JsonObjectParser` — Decodes and **validates** a tool's JSON-object parameter (`fields`, `search`). `JSON_THROW_ON_ERROR` guarantees valid JSON, not a JSON *object*, so use this rather than annotating the decode with `@var` — the annotation only suppresses PHPStan while a scalar still reaches `array_intersect_key()` and raises a `TypeError`.
- `Tool/Helper/RegistrarToolRunner` — Execution wrapper for registrar (closure) tools, which bypass `ErrorHandlingProxy`. Brings them to parity: every call is audited to `sys_log` and raw exception messages are not relayed. Decode arguments **inside** the wrapped closure, or the failure escapes both guarantees.
- `Tool/Search/SearchParamResolver` — Shared `search` / `orderBy` / `orderDirection` handling for all four search tools, so they cannot drift apart again. A value opening with `{` or `[` is read as JSON and parse failures are reported; anything else is a plain-text LIKE term on `$fallbackField` — `pages_search`/`content_search` pass `title`/`header`, `record_search`/`record_count` pass the table's `getLabelField()`, and when a table has none the term is rejected with an example of the JSON shape instead of a JSON syntax error.
- `Tool/Log/LogListTool` — `log_list`, admin-only read of the backend log (`sys_log`), newest first, filtered through a `Service/LogFilter`. `sys_log` has no TCA, so it cannot go through `RecordService`/`record_search`; `Service/LogService` queries it directly and looks up the authors' usernames (deleted accounts included). **Two writers share the table**: `writelog()` (and `AuditLogger`) fill `details`/`log_data` with a `type`, while core's PSR-3 `DatabaseWriter` fills `message`/`data`/`component` with `type` 0 — exposed as type `logger`, interpolated PSR-3-style (`{placeholder}` only, no vsprintf), and covered by `errorsOnly` through its `level`. The data columns hold `json_encode()` output (`\/`, `\u00e4`), so `search` also LIKEs the JSON-encoded term, with backslashes doubled since `escapeLikeWildcards()` leaves them alone. `Service/LogMessageFormatter` decodes `log_data` (JSON, or legacy `serialize()` with `allowed_classes: false`, objects replaced by their type name) and builds the message the Log module shows — the substitution is copied from core's `LogDataTrait` rather than used, because its methods are protected and a trait `use` trips two contradicting Slevomat sniffs. Type names are kept in the tool because core's `SysLog\Type` is `@internal`
- `Tool/Cache/CacheClearTool` — Flush TYPO3 caches (all, pages, or specific cache groups)
- `Logging/AuditLogger` — Writes tool/resource invocations to `sys_log` with user, timing, redacted arguments and the affected table/record. Gated by the `auditLogLevel` setting **before** any work happens, since the INSERT sits in the hot path of the tool call.
- `Logging/AuditLogLevel` — `all` / `mutations` (default) / `errors` / `off`. `mutations` keeps every failure, including failed reads — successful reads are the unbounded part.
- `Logging/MutationClassifier` — Decides read vs write from the handler name. **Fail-closed**: it enumerates the read shapes and treats anything else as a write, so a new tool with an unfamiliar name is logged rather than silently dropped. Has to grade two naming conventions, because `ErrorHandlingProxy` reports a class short name (`PagesListTool`) while `RegistrarToolRunner` reports the MCP tool name (`item_list`).
- `Resource/BackendLayoutResource` — MCP Resource Template exposing backend layout and column positions for a page (`typo3://pages/{pageId}/backend-layout`)
- `Resource/TcaTablesResource`, `Resource/TcaTableSchemaResource` — Schema introspection over MCP resources. Both gate on `PermissionService::canSelectTable()`, matching `TableSchemaTool`: the listing omits tables the user may not read, the template refuses them
- `Tool/Dynamic/DynamicToolRegistrar` — Decides which tables get tools (from `EXTCONF` and the enabled rows of `tx_msmcpserver_discovered_table`) and resolves their field lists from TCA; the tools themselves come from `TableToolFactory`
- `Tool/Table/TableToolConfig` — Value object describing a table to the generated tools: name, label, prefix, list/read/writable fields, translation fields, the `noun` its rows are called in tool text (`record`, or `task` for the scheduler), and `mmFields`, which `writableFieldList()` marks as `name (uid list)` and the create/update/get/list descriptions explain
- `Tool/Table/TableToolFactory` — Builds and registers the CRUD + batch tools from a `TableToolConfig`. Shared by the dynamic, redirect and scheduler registrars, which each used to hand-roll the same get/update/delete bodies — the drift between those copies is what produced the TMS-31 bug.
- `Tool/Table/Handler/*` — One invokable object per generated tool, registered as `[$handler, '__invoke']` (the SDK's instance-handler form) so `__invoke`'s signature *is* the tool's input schema. List and create have a `Translatable*` variant because the translatable form differs in signature. Each handler owns its name and description and runs its body through `AbstractTableToolHandler::run()`, the only path to `RegistrarToolRunner` — so a decode can no longer end up outside the audit wrapper.
- `Service/ExtensionTableDiscoveryService` — Scans TCA for extension tables, generates label/prefix, filters system tables
- `Repository/DiscoveredTableRepository` — CRUD for `tx_msmcpserver_discovered_table` (discovered extension tables with enable/disable)
- `Repository/McpSessionRepository` — CRUD for `tx_msmcpserver_mcp_session` (persistent MCP session storage)
- `Prompt/*` — Six guided workflows exposed as MCP prompts: `translate_page_content`, `audit_page_seo`, `summarize_page`, `check_translation_status`, `audit_content_structure`, `migrate_content`. Auto-discovered via the `mcp.prompt` DI tag.
- `DataHandling/LocalizationFieldOverrideHook` — `processDatamap_preProcessFieldArray` hook that puts `record_translate`'s `fields` into the NEW record core's `localize` hands to its nested DataHandler, matched by table, translation pointer and language and consumed once. That nested datamap is where a page's slug is generated, so an update afterwards is too late: the slug is already built from the "[Translate to …:]" title and changing it leaves EXT:redirects' redirects behind (#37). Shared + `public: true`, because DataHandler resolves hooks via `makeInstance()` and must get the instance `DataHandlerService::localizeRecord()` registered the overrides with; if the hook never fired, that method falls back to a plain update
- `DataHandling/BackendUserPasswordChangeHook` — DataHandler `processDatamapClass` hook that revokes a backend user's MCP authorizations when their password changes
- `EventListener/PasswordResetTokenRevocationListener` — Same revocation for TYPO3's `PasswordReset` service (the "forgot password" email and `backend:resetpassword`), which writes `be_users` directly and never reaches DataHandler. `PasswordHasBeenResetEvent` is **v14+ only**, so that flow is uncovered on v13.
- `Command/CleanupExpiredTokensCommand` — CLI command (`mcp:cleanup`) to purge expired OAuth tokens and stale MCP sessions
- `Command/McpServerCommand` — CLI command (`mcp:server --user=<username>`) serving MCP over `StdioTransport` for local AI clients
- `Controller/OAuthClientController` — Backend module for managing OAuth clients (create, edit, delete) and tokens (view, revoke)
- `Controller/ExtensionTableController` — Backend module for extension table discovery and management (discover, enable/disable, edit label/prefix)

**Configuration:**
- `Configuration/Services.yaml` — DI config with tagged services (`mcp.tool`, `mcp.resource`, `mcp.prompt`) for auto-discovery. Tool/resource/prompt classes are `public: true` for MCP SDK container resolution.
- `Configuration/RequestMiddlewares.php` — Registers OAuthMiddleware and McpServerMiddleware in frontend stack
- `Configuration/Backend/Modules.php` — Backend module registration (OAuth client + extension table routes)
- `Configuration/TCA/tx_msmcpserver_oauth_client.php` — TCA for OAuth client table
- `ext_conf_template.txt` — Extension settings for the endpoint base path (mcpBasePath, default `/mcp`, read through `McpPathProvider`), dynamic client registration (dynamicClientRegistrationEnabled, default 1, read through `DynamicRegistrationPolicy`), token lifetimes (accessTokenLifetime, refreshTokenLifetime, refreshTokenMaxLifetime — the absolute cap past which a refresh chain cannot slide further, codeLifetime), session lifetime (sessionLifetime, sliding TTL in seconds, default 86400), audit log level (auditLogLevel), and rate limiting (rateLimitEnabled, per-endpoint limits and windows)

**SDK Workarounds:**
- Tool classes must be `public: true` in Services.yaml because the SDK's `ReferenceHandler` calls `container->has()` which returns false for private TYPO3 services.

## Tool Result Convention

**Every tool returns a typed result object from `Classes/Tool/Result/` and signals failure by throwing `ToolCallException`.** No tool builds a JSON string by hand, and none encodes an error into a value it returns — an MCP client sees a `{"error": …}` body as a *successful* call, which an agent reads as data and does not retry.

The line between the two:

- **Throw `ToolCallException`** when the tool could not do what was asked: a malformed `fields`/`search` payload, an unknown table or a field the user may not read, a denied permission, or a **write** whose target does not exist (`*_delete`, `record_translate`, `workspace_publish`). `FieldRejection::noValidFields()` is the one message every writer uses when the writable-field filter leaves nothing.
- **Return a result** for everything the tool did do, including a **read** that matched nothing: an empty `records` list, or `RecordNotFoundResult` (`found: false`) from the `*_get` tools and `permission_check_page`.

The DTOs are serialized by the SDK with `json_encode`, so a public property name *is* a wire key. `RecordResult`, `RecordListResult`, `RecordCountResult`, `SiteLanguagesResult`, `WorkspaceListResult` and `WorkspaceResult` implement `JsonSerializable` to keep the payloads byte-identical to what the tools returned as strings before — `RecordListResult` omits `total` vs `hasMore` depending on the workspace, `RecordResult` keeps the record's fields at the top level. Do not "tidy" those shapes; they are the client contract.

In tests, assert the serialized payload with `Tests/Unit/Support/JsonResult::of()` rather than on property names, so the wire shape stays covered.

## Adding a New Tool

1. Create a class in `Classes/Tool/<Category>/` with a `#[McpTool]` attribute on the `execute` method
2. Inject only the services you need (no `LoggerInterface` — error handling is automatic)
3. Return a result object from `Classes/Tool/Result/` (reuse one before adding another) and throw `ToolCallException` on refusal — see **Tool Result Convention**. Never `json_encode` a return value.
4. Set `annotations: new ToolAnnotations(...)` on the attribute (`ToolAnnotationsTest` fails otherwise, since an MCP client reads a missing hint as "destructive, open world"). A read: `readOnlyHint: true, openWorldHint: false`. A write: all four hints; `destructiveHint` is true when existing content is overwritten, moved or removed. `readOnlyHint` must agree with `MutationClassifier`. Generated tools return theirs from the handler's `annotations()`
5. The tool is auto-discovered via DI tags — no changes to `McpServerFactory` or `Services.yaml` needed
6. Add a test in `Tests/Unit/Tool/<Category>/`

Example minimal tool:
```php
readonly class MyTool
{
    public function __construct(private RecordService $recordService) {}

    #[McpTool(
        name: 'my_tool',
        description: 'Does something useful.',
        annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false),
    )]
    public function execute(int $uid): RecordResult|RecordNotFoundResult
    {
        $record = $this->recordService->findByUid('pages', $uid, ['uid', 'title']);

        return $record === null
            ? new RecordNotFoundResult('pages', $uid, 'Page not found')
            : new RecordResult($record);
    }
}
```

## Code Standards

- PHP 8.3+ with `declare(strict_types=1)`
- PHPStan at level **max** with bleeding edge, strict checks, and `checkImplicitMixed: true`
- PHPCS with SlevomatCodingStandard (140 char line limit)
- Classes are `readonly` where possible — do **not** use `final` (this is a library meant to be extended)
- Supports TYPO3 v13.4.42+ and v14.3.14+ — the floor is a security floor (the advisory batch of 2026-12-15, SA-2026-037 to -040 and -042, e.g. CVE-2026-149849; before it the batch of 2026-11-17, SA-2026-024, the 13.4.36 svg-sanitize update, SA-2026-022 and SA-2026-021), not just a compatibility one, so do not lower it without checking `composer audit`. The `Dependency Audit` workflow runs `composer audit` on every push and PR and once a day, against the newest versions and against the lowest TYPO3 of each branch that `composer.json` allows, so a new core advisory turns the build red until the floor is raised past it. The newest versions alone never show that: they already have the fix. The optional `cms-workspaces`, `cms-redirects` and `cms-scheduler` are included. `ext_emconf.php` takes a single version range, so the v14 floor is enforced by Composer only
- Tool descriptions use `#[McpTool]` attributes from MCP SDK — tools are auto-discovered via DI tags
- Error handling is centralized in `ErrorHandlingProxy` — tools do NOT need try/catch or `LoggerInterface`
- CI runs PHPStan, PHPCS, and PHPUnit via GitHub Actions on PHP 8.3/8.4/8.5 with TYPO3 v13/v14 matrix (every combination; the integration suite runs 8.3 and 8.5 on v13, 8.4 and 8.5 on v14). `phpVersion` in `phpstan.neon` is a min/max range, so raise its `max` when adding a PHP version. `composer.json` pins `platform.php` to 8.3, so only the integration jobs resolve dependencies for the PHP version they run on. **PHPStan and PHPUnit both matrix on TYPO3**, because a plain `composer install` always resolves to the highest supported version, so static analysis had only ever seen v14 (TMS-47). Where the two branches differ in a signature (`BackendLayoutView::getBackendLayoutForPage()` is nullable on v13 only, `DataHandler::$errorLog` is typed on v14 only), take the looser shape as a private method's parameter type: the check is honest on v13 and is not dead code on v14, which neither a `?->`/`??` nor an inline cast achieves. `PasswordHasBeenResetEvent` cannot be expressed that way (the class is simply absent on v13), so `phpstan.neon` carries two `ignoreErrors` entries scoped to that one file with `reportUnmatched: false`, which makes them inert rather than "unmatched" on the v14 legs

## Testing

1225 unit tests covering:
- All static MCP tools + batch tools (Pages/Content/File/Schema/Search/Translation/Cache/Permission/BackendUser/BackendGroup/Log/Batch CRUD)
- Dynamic tool registration and execution (DynamicToolRegistrar), including merged EXTCONF + discovered tables
- OAuth classes (AuthorizationService incl. revocation, ClientRepository, PkceVerifier, OAuthTokenPair, RateLimitService)
- OAuthMiddleware (metadata, authorize, register, revoke, token endpoints, rate limiting)
- OAuthClientController (create, edit, update, delete, revokeToken)
- ExtensionTableController (discover, toggle, edit, update)
- ExtensionTableDiscoveryService (TCA scanning, label/prefix generation, system table filtering)
- DiscoveredTableRepository (findAll, findEnabled, findByUid, insertIfNew, update, setEnabled)
- BackendUserBootstrap, McpServerFactory, McpServerMiddleware, DatabaseSessionStore, Typo3SessionLock, BackendAccessGuard
- Services (RecordService, LogService, LogMessageFormatter, DataHandlerService, FlexFormFieldConverter, InlineRelationResolver, FileService, StoragePermissionService, TcaSchemaService, MmRelationResolver, MmFieldNormalizer, BackendLayoutService, PermissionService, TypoScriptCompilerService, WorkspaceContextService, CacheService, SiteLanguageService, McpPathProvider)
- Resources (SystemInfo, SiteConfiguration, TcaTables, BackendUser, TcaTableSchema, BackendLayout)
- Prompts (all six), tool helpers (UidListParser, JsonObjectParser, FieldRejection, ExplicitFields), TableToolFactory + TableToolConfig
- Result DTOs whose serialization is the client contract (RecordResult, RecordListResult, RecordCountResult, RecordNotFoundResult, TypoScriptCompiledResult, TypoScriptRootlineResult)
- CleanupExpiredTokensCommand

Plus an **integration suite** under `Tests/Integration/` (`setup-typo3.sh` + `run-tests.mjs`) that drives the tools over `mcp:server` against a real TYPO3 and database, in both an admin and a non-admin (editor) scenario. It runs only in the `Integration Tests` GitHub Actions workflow — `vendor/bin/phpunit` does **not** exercise it. It is the only place that covers what unit tests structurally cannot: page/file mount containment for a real editor, workspace overlay behaviour (a record deleted in a workspace leaves a `DELETE_PLACEHOLDER` that only the overlay drops), and the MM relation round-trip through DataHandler. The latter runs against `Tests/Integration/Fixtures/mcp_mm_fixture`, a tiny extension the setup script installs as a path repository and registers via `EXTCONF` (`tx_mcpmmfixture_team` with a select MM `groups`, a group MM `partners`, a two-sheet FlexForm `settings` and an inline `members` pointing at the group table; prefixes `mm_team` / `mm_group`), so the test does not depend on a third-party table's TCA.

Classes are not `final`, so they can be mocked with PHPUnit. Uses `dg/bypass-finals` for TYPO3 final classes (ModuleTemplateFactory). Use `createStub()` (not `createMock()`) when no `expects()` is configured. `TcaSchemaService` is instantiated directly in tests with `$GLOBALS['TCA']` set up in `setUp()`.

## Releasing

1. Bump the version in **both** `ext_emconf.php` and `McpServerFactory::VERSION`, and add a `CHANGELOG.md` entry.
   Update **`CLAUDE.md` alongside `README.md`** — this file steers AI-assisted work on the repo, so drift here compounds. Check the key-class list, the settings list, and the test count against the tree.
2. Push the release commit to `main` and **wait until every GitHub Actions workflow passes on that commit before creating the tag or release.** There are three workflows — `CI` (PHPStan + PHPCS + PHPUnit), `Integration Tests` (runs the tools against a real TYPO3 + database) and `Dependency Audit`. The local `vendor/bin/phpunit` suite does **not** exercise the integration suite, so a green local run is not enough. Check with `gh run list` and only proceed once all are `success`.
3. Only then create the tag and GitHub release (`git tag -m vX.Y.Z vX.Y.Z` — tags carry a `v` prefix and must be annotated — then `gh release create`). Publishing the release triggers the `Publish to TER` workflow (`.github/workflows/ter.yml`), which uploads the tagged code to extensions.typo3.org with `typo3/tailor`. It refuses a tag whose version differs from `ext_emconf.php`, and needs the `TYPO3_API_TOKEN` repository secret. Check that it went green; for a failed run, re-run it or dispatch it by hand with the tag.
4. **Never move or re-tag a published version** — Packagist pins a tag to its original commit and will not pick up a moved tag. If a tagged release is broken, ship a new patch version instead.
