# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/), and this project adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [1.8.0] - 2026-12-25

### Added
- New tool `pages_resolve_url` finds the page behind a frontend URL. It returns the page UID, site and language, and what a route enhancer reads from the path, such as the record of a detail page. A path without a domain is looked up in every site and returns all matches. Pages the user may not read are never reported.
- `pages_update`, `content_update` and the generated `<prefix>_update` tools can change part of a text field without resending it: pass a list of edits such as `[{"search": "old", "replace": "new"}]` as the field's value. The edits run in order, and each search text must match exactly once unless `"replaceAll": true` is set; otherwise nothing is written. Because repeating such a call is not safe, these tools no longer set `idempotentHint`.

### Security
- `file_search` keeps to the user's file mounts exactly. The comparison ignored case and accents, so a user with a mount on `/team/` also found the names, paths and sizes of files in a separate folder `/Team/` or `/téam/`. A user without permission to read folders no longer finds any files, and neither does anyone in a storage that is not browsable, as in the backend.
- Revoking a token always ends its whole grant. When the token had already been replaced by a refresh, the revoke endpoint and "Revoke" in the backend module reported success, but the tokens that replaced it kept working. A grant from before token families were introduced is covered from its next refresh on.
- A revocation that runs at the same moment as a token refresh or a code exchange no longer misses the new tokens. Until now they could survive a password change, for example.
- OAuth refuses a redirect URI whose host is a number that browsers turn into an IPv4 address, such as `https://3221226219/cb`, because the consent screen showed the number. Write the address as `192.0.2.235`.
- `mcp:cleanup` keeps revoked tokens until their grant expires (`refreshTokenMaxLifetime`, 90 days by default). It deleted them at once, but they are what tells a stolen refresh token apart: when an already used one is presented again, the whole grant is revoked. After a cleanup, that token was only unknown and the grant stayed active. A grant from before 0.12.4 that never got an end date gets one at its next refresh. The table keeps more rows as a result, and a self-registered client without a valid token is removed later.
- Reads about a page check that the user may see it. `site_languages`, the backend layout resource and the two translation prompts answered for any page, `typo3://sites` listed every site, and `workspace_changes_list` included uid, pid and stage of changes outside the user's web mounts. A page or version out of reach is now answered like a missing one, also by `workspace_publish`, `workspace_discard` and `workspace_stage_set`, and `typo3://sites` lists the sites that overlap the user's web mounts. Nothing changes for administrators.
- MCP access follows `[BE][adminOnly]` and `backend:lock`. An editor's token kept working while the backend was restricted to administrators or locked for maintenance. Over HTTP a user who is kept out now gets `403`, and `503` while the backend is locked, on `/mcp` and on the consent screen, so an open backend session can no longer be used to authorize a new client either. Existing tokens stay valid. The stdio transport is unchanged: TYPO3 already refuses every CLI command while `adminOnly` is `1` or `-1`.

### Changed
- The README is now a short overview, and the details have moved to `Documentation/`. The setup of the AI clients is corrected, `extension:setup` is the only installation step, and the documentation states that a Composer installation is required.
- `workspace_stage_set` lets a workspace member send a version to the next stage or back, as the backend does. Until now only owners and admins could set "ready to publish". A refusal lists the stages of the workspace in order.
- Reads by a non-admin are much faster on large sites. The database now walks the user's page tree itself, instead of receiving the UID of every page the user can reach with every query. On a tree of 30,000 pages an editor's `content_get` went from about 850 ms to 50 ms.
- `pages_tree` loads the tree with one query per level instead of two per page. A tree of 500 pages took an editor on a site with 30,000 pages up to 12 s and now takes about 0.5 s or less in the live workspace.
- Lists, searches, counts and `pages_tree` are faster in a workspace. The versions of all records are looked up together instead of one by one: a `record_count` over 10,000 records went from 9 s to about 0.1 s.
- Lists and searches count the matching records only when needed: a page with fewer records than `limit` already tells the total. With the new parameter `includeTotal=false`, `pages_list`, `content_list`, the generated `<prefix>_list` tools, `pages_search`, `content_search` and `record_search` never count and return `hasMore` instead of `total`.
- Lists and searches that select many-to-many fields read each field with one query for all records instead of one per record. A list of 500 records with two such fields went from about 300 ms to 25 ms.

### Fixed
- `workspace_list` and `workspace_get` work for workspace members. They failed with an internal error for everyone but admins since 1.4.0. `workspace_get` also returns the stages in order, and gives the owners, members and mounts to admins only. `workspace_list` includes the live workspace only if the user may work in it.
- Over stdio, a page created by a non-admin can be read right away. It stayed invisible to them until the server was restarted.
- In a workspace, a moved record is listed once, at its new place and under its live UID. Lists, searches, counts, `pages_tree` and `file_reference_list` also returned it at its old place, and `pages_tree` showed a moved page without its subpages.
- In a workspace, a record created at the bottom of a page stays on that page when the page's last record was moved away. It was created on the page that record had been moved to.
- Search terms with a backslash, such as a PHP namespace, match in all search tools and in `file_search`.
- `file_search` no longer returns files that TYPO3 has marked as missing.
- `file_list` and `file_search` treat a negative `offset` as 0.
- Paging through a search sorted by a field with equal values no longer skips or repeats records. All search tools and `file_search` now sort by uid last.
- `record_move_batch` and the generated `<prefix>_move_batch` tools keep the order in which the UIDs are given. The records ended up in reverse, or in the order the database returned them. The `migrate_content` prompt now also names the tool's real parameter, `targetPid`.
- OAuth works with a redirect URI that has a query string. The authorization code was appended with a second `?`, so a client registered with e.g. `https://app.example/cb?tenant=1` never received it. A `state` of `0` is no longer dropped either.

## [1.7.2] - 2026-12-24

### Security
- OAuth refuses a redirect URI that PHP and browsers can read differently. With such a URI the redirect check and the consent screen saw a trusted host while the browser sent the authorization code to another one, so an attacker could obtain a token for a backend user who opened a prepared link and clicked "Authorize". A redirect URI must now be plain ASCII without a backslash, user name, password or fragment, and its host must not be percent-encoded. This is checked at registration and at every authorization, so it also covers clients that are already registered; write an international domain name in its `xn--` form.

## [1.7.1] - 2026-12-23

### Security
- Minimum TYPO3 version raised from 13.4.40 / 14.3.12 to 13.4.42 / 14.3.14. Older releases are affected by the TYPO3 security advisories of 2026-12-15 (TYPO3-CORE-SA-2026-037 to -040 and -042, e.g. CVE-2026-149849). The v14 minimum is enforced by Composer only; `ext_emconf.php` can declare just one version range, so check the version yourself in a classic-mode installation.
- `file_upload_from_url` no longer reaches internal addresses through a percent-encoded host. The host was checked as written, but cURL decodes it before connecting, so on systems whose resolver accepts such names (Alpine Linux, for example) a user allowed to add files could make the server fetch from an internal address. Only plainly spelled host names are accepted now, for redirects as well; write an international domain name in its `xn--` form.
- `file_upload_from_url` also refuses shared address space (`100.64.0.0/10`, which includes Alibaba Cloud's metadata service), multicast, the other address ranges that are not public, and Azure's platform address `168.63.129.16`.
- `file_get_info` keeps a non-admin inside their file mounts. It returned the metadata and public URL of any file in a storage the user had access to, and added a file TYPO3 did not know yet to its index. A file outside the mounts is now answered like a missing one. `file_copy`, `file_move`, `file_rename` and `file_delete` already refused such files, but only after looking them up; they now check first as well.

### Fixed
- `workspace_stage_set` changes the stage. It reported success, but TYPO3 ignores the stage in a plain record update and resets it to "editing", so a version never became "ready to publish". The change now goes through the workspace command the backend uses, which also writes it to the record history and sends the workspace's stage notifications. Stage `-20`, described as "ready to review", is refused: in TYPO3 it stands for the act of publishing and is never stored.

### Changed
- The dependency audit is now its own workflow that also runs daily. It covers the lowest TYPO3 version of each supported branch, including the optional workspaces, redirects and scheduler extensions, so an advisory that affects a version the extension still allows fails the build.

## [1.7.0] - 2026-12-22

### Added
- Every tool now carries MCP annotations, including the generated table tools and the redirect, scheduler, TypoScript and workspace tools, so a client can tell reads from writes without parsing descriptions, e.g. to ask for confirmation only where it matters. Reads set `readOnlyHint`. Writes set `destructiveHint` (true when existing content is overwritten, moved or removed; false for create, copy, upload and translate, and for clearing caches, switching the workspace and setting a stage) and `idempotentHint`. Only `file_upload_from_url` is marked `openWorldHint`. These are hints for the client; permission checks are unchanged.

### Changed
- CI now also tests PHP 8.5, with both TYPO3 v13 and v14: PHPStan, the unit tests and the integration suite. The unit tests now also cover PHP 8.3 with TYPO3 v14, and PHPStan checks the code against the whole PHP 8.3 to 8.5 range.

### Fixed
- **Deleting in a workspace no longer undoes earlier changes while reporting success.** TYPO3's DataHandler discards a record's workspace version instead of deleting the record when that version is a delete placeholder or a move, so deleting a record twice restored it, and deleting a moved record only moved it back. All delete tools now refuse a record that is already deleted in the workspace, and delete a moved one. A batch with a record and its own translation deletes both; before, the translation came back. If TYPO3 refuses to delete a moved record, its move and edits are kept.
- The single delete tools refuse a uid that does not exist or that the user may not read, in the live workspace too. Before, a missing uid was reported as deleted.
- **Records deleted in the current workspace are no longer returned by the read tools.** The get, list, search and count tools, `file_reference_list` and the `dryRun` previews still treated them as existing, because TYPO3's `BackendUtility::workspaceOL()` returns a delete placeholder instead of dropping it.
- The `translations` list of the get tools (`pages_get`, `content_get` and the generated ones) matches the current workspace: it omits translations deleted there, lists a moved translation once instead of twice, and gives live uids when the record is read under the uid that lists return for a moved record.
- The batch tools report records that are deleted in the current workspace in `skippedUids` instead of treating them as existing.

## [1.6.0] - 2026-12-20

### Added
- `log_list` tool: admins can read the TYPO3 backend log (`sys_log`), newest first, filtered by user, type, error, level, channel, record, time range and text. Each entry has its message formatted as the backend Log module shows it, the decoded data and the author's username. Both kinds of entry are covered: those written by TYPO3's own `writelog()`, which include the MCP audit trail, and those from the PSR-3 `DatabaseWriter` (type `logger`). Searching also finds paths and non-ASCII text inside the JSON-encoded log data (#55).

### Fixed
- The TYPO3 constraint in `ext_emconf.php` (used by TER and classic-mode installations) and the README now match the 13.4.40 / 14.3.12 floor that `composer.json` has required since 1.5.2.

## [1.5.2] - 2026-12-13

### Added
- TYPO3 v14 extension metadata in `composer.json`: the description now starts with the extension title (`MCP Server - …`), which TYPO3 v14 shows as the extension title, and `extra.typo3/cms` declares `version` and `Package.providesPackages`, which take over from `ext_emconf.php` (deprecated in TYPO3 v14.2). `providesPackages` lists `mcp/sdk`, a plain Composer library, so classic-mode installations do not treat it as a missing extension (#53).

### Changed
- Development dependencies updated (PHPStan ^2.4, phpstan/extension-installer ^1.4, slevomat/coding-standard ^8.32).

### Security
- Minimum TYPO3 version raised from 13.4.36 / 14.3.9 to 13.4.40 / 14.3.12. Older releases are affected by published TYPO3 security advisories (latest batch 2026-11-17, e.g. CVE-2026-125161) (#54).

## [1.5.1] - 2026-12-02

### Fixed
- **`file_reference_add` stores the references like the backend form does.** The references were written with `pid` 0, and the parent field only listed the new ones under ids like `NEW_ref_…`. `DataHandler::processRemapStack()` reads an underscore in such an id as `<table>_<id>`, so the new references dropped out of the list: the parent's reference count stayed 0 and `sorting_foreign` was the tool's own index, starting at 1 again on every call. The references now go to the parent's page (the page itself for `pages`, and its default-language page for a page translation, as the backend form picks it), the NEW ids have no underscore, and the field lists the existing references followed by the new ones, so DataHandler sets the sorting and the count. A parent record that does not exist is refused. Rows already written with `pid` 0 are not migrated; their sorting is corrected the next time a reference is added to the field. Reported and fixed by @lunacasa (#51).
- **`file_reference_add` refuses a file the field does not allow.** With the references reaching DataHandler's field processing, a file whose type the field's `allowed`/`disallowed` list rules out (a `.txt` on `tt_content.image`) is now discarded by TYPO3 — before, it slipped past that check. DataHandler does so without an error, so the tool reads the field back and refuses with the sys_file uids it discarded and the references it did attach (#51).

## [1.5.0] - 2026-11-03

### Added
- **`record_translate` takes the translated values in the same call.** A new optional `fields` argument (a JSON object, filtered to the table's writable fields like the update tools; the language and translation pointer fields are dropped) is applied to the record core's `localize` creates, in the same DataHandler run. Before, a translated page got its slug from the prefixed title (`/translate-to-czech-features`), came out hidden and carried `[Translate to …:]` in its texts, so every translation needed a follow-up update, and changing the slug then left EXT:redirects' redirects behind for a slug that was never public. The values now reach the new record before its slug is generated, through the `LocalizationFieldOverrideHook` DataHandler hook. The result lists the applied fields in `updated` and the dropped ones in `ignoredFields` (#37).
- **Create tools take a position.** `pages_create`, `content_create` and the generated `<prefix>_create` tools accept `afterUid` (place the new record after that one, as the move tools do) and `position` (`bottom` or `top`) (#38).

- **`file_reference_add` sets the references' own values with them.** A new optional `metadata` argument is either one JSON object applied to every reference created (`{"alternative": "Team photo"}`) or a list with one object per file, matched by sys_file uid (`[{"uid": 2, "alternative": "Hall", "title": "Main hall"}]`); with the list form `fileUids` may be left empty. Values are filtered to the writable `sys_file_reference` fields, and the relation columns cannot be overridden. Before, alt text, title, caption and crop needed one `record_update_batch` per reference afterwards. The result lists the fields written in `updated` and the dropped ones in `ignoredFields` (#39).

- **FlexForm fields are objects, not XML.** `pi_flexform` (and any other TCA `flex` column) is read as `{"<sheet>": {"<field>": value}}` by every read tool, and written the same way or flat (`{"settings.templateLayout": "split"}`, resolved against the record's data structure). Every name is checked against the data structure, so a typo is refused with the available fields instead of being stored, and only the fields named change: DataHandler merges them into the stored values. A section field keeps its native array. XML strings are still accepted on write (#40).

- **`record_create` creates a record in any table.** The `record_*_batch` tools worked on any table, but there was no way to create a record in one without its own create tool, such as `sys_category` for grouping FAQ questions. It takes the same `fields`, `sysLanguageUid`, `position` and `afterUid` as `content_create` (#41).
- **`<prefix>_get` lists inline children.** A record's inline (IRRE) child records, e.g. an FAQ question's `answers`, come back as a UID list under their field name, read through core's `RelationHandler`. Children in a table the user may not read are left out (#41).

### Changed
- **`permission_check_summary` no longer reads as "no access" for an admin.** `tablesSelect`, `tablesModify` and `allowedLanguages` are `["*"]` and `webmounts` is `[0]`, the page tree root; they came back empty, because an admin's group grants usually are (#41).
- **FlexForm fields are returned as objects.** Clients that parsed the XML out of `pi_flexform` get the decoded object instead (#40).
- **New records go to the end of the page by default.** The create tools passed a positive pid to DataHandler, which puts the new record first, so a page built element by element came out in reverse order and every element had to be moved afterwards. They now place it after the record that is currently last in the table's `sortby` order (translations do not count). Pass `position: "top"` for the old behaviour. A negative `pid` still means "after the record with this uid" (#38).

### Fixed
- **List tools return records in page order.** `pages_list`, `content_list` and the generated `<prefix>_list` tools ordered by uid, so they did not show the order of the page tree, the menu or the page module. They now order by the table's TCA `sortby` field, then uid; tables without one keep uid order (#38).

## [1.4.2] - 2026-11-02

### Fixed
- **Tools, prompts and resources reach the client with their descriptions.** `McpServerFactory` passed only the attribute's `name` to the SDK builder. Without a description the SDK falls back to the handler's docblock, and the `execute` methods have none, so every `#[McpTool]` tool (`pages_*`, `content_*`, `file_*`, `record_*`, `cache_clear`, `table_schema`, …), every prompt and every resource was listed without a description, and agents had to guess what goes into parameters such as `fields`. The registrar-generated tools were unaffected. The factory now hands over every field of the attribute (#36).
- **Changing a page's slug over HTTP no longer fails after the row is written.** The bootstrapped backend user was created with `new BackendUserAuthentication()`, which leaves its logger unset (only `makeInstance()` injects it). EXT:redirects' slug hook reaches `writeUC()` through `setUpdateSignal()` → `pushModuleData()`, and `writeUC()` logs first, so `pages_update` with a new `slug` saved the row and the redirects, then died with `Call to a member function debug() on null`, and the rest of the slug rebuild for subpages did not run. The user is now built with `makeInstance()` (#35).

## [1.4.1] - 2026-10-18

### Changed
- Raised the dev tool floors to their current releases (PHPStan 2.3, phpstan-phpunit 2.1, PHPUnit 12.5, shipmonk/phpstan-rules 4.4, slevomat/coding-standard 8.31, dg/bypass-finals 1.11).

### Fixed
- **Parallel tool calls on one MCP session get their own responses.** `mcp/sdk` 0.8 sent a Streamable HTTP response through the session's outgoing queue, which every request read, cleared and saved back without a lock. Two `tools/call` requests on the same `Mcp-Session-Id` (Claude Code sends these routinely) could therefore receive each other's response, or the same one twice, and the client waited for its own until the tool timeout (#32). `mcp/sdk` is raised to `^0.9`: a POST is now answered with its own responses, and `Session::save()` writes only the keys it changed. On top of that, the server now enables the SDK's per-session lock with `Typo3SessionLock`, which serializes the requests of one session through TYPO3's `LockFactory`. Different sessions still run in parallel. A request that waits more than 30 s for the lock gets `503` with a JSON-RPC error. TYPO3's lock strategies work within one machine. On a multi-node setup the SDK's per-key session merge still applies, but requests of one session are not serialized across nodes.
- **An empty JSON object in a tool result stays `{}` in `structuredContent`.** The SDK decoded the result into PHP arrays, so an empty object went out as `[]`, which clients that prefer `structuredContent` (Claude Code among them) read as an array. Fixed by the same SDK upgrade.

### Security
- **Raised the TYPO3 requirement to the latest security releases.** `typo3/cms-*` now requires `^13.4.36 || ^14.3.9`, and `ext_emconf.php` requires `13.4.36-14.4.99` (it had been left at `13.4.24`). 14.3.9 fixes TYPO3-CORE-SA-2026-024 (CVE-2026-109162, Form Framework file uploads ignoring a custom `saveToFileMount`). 13.4.36 ships the security update of `enshrined/svg-sanitize`. Neither flaw is reachable through MCP, but a fresh `composer install` of this extension could otherwise land on an affected core. The `CI` and `Integration Tests` matrix legs are pinned to the same versions.

## [1.4.0] - 2026-09-19

### Added
- **TypoScript tools.** Nothing in the tool surface reached `sys_template`, and it never could have arrived through auto-discovery either — `ExtensionTableDiscoveryService` excludes the whole `sys_` prefix — so an agent could read and rewrite content but not the configuration that decides how any of it renders. The new `typoscript_*` group adds CRUD on `sys_template` (`typoscript_list` / `_get` / `_create` / `_update` / `_delete`, built on the same `TableToolFactory` as the redirect and scheduler groups, with `constants` and `config` as ordinary writable fields) plus two read-only views that a record listing cannot give: `typoscript_rootline` reports which templates apply to a page and in what order — including the site and its sets, which have provided TypoScript ahead of any record since v13.1 — and `typoscript_active` returns the effective, compiled constants and setup as a flat map of dotted paths, constants already substituted and conditions resolved, the equivalent of the backend's *Active TypoScript* view. `typoscript_active` takes `type` (`setup`, `constants`, `both`) and an optional `path` to return one object path and its children, and caps its answer at 2000 entries per section with `"truncated": true` rather than returning megabytes. Compilation follows the sequence core's own non-frontend caller (`BackendConfigurationManager`) uses, so conditions, workspaces and site sets resolve as the backend would; conditions reading the HTTP request take their default branch, since there is no request. No batch or move tool: a `sys_template` move silently changes which pages inherit it.

### Changed
- **A tool failure is now an MCP tool error, never a successful result describing one.** About half the tool surface returned a hand-built `json_encode` string and encoded refusals as `{"error": "..."}` payloads — `record_search`, `record_count`, `pages_search`, `content_search`, `table_schema`, `file_search`, the generated `*_get`, the workspace tools — while the other half returned typed DTOs. A client sees a `{"error": ...}` body as a *successful* call, so an agent reads it as data and does not retry; the two conventions also drifted apart wherever they were hand-copied. Every tool now returns a typed result object from `Classes/Tool/Result/` and throws `ToolCallException` when it could not do what was asked: a malformed `fields` or `search` payload, an unknown table or field, a denied permission, or a write whose target does not exist. What the tool *did* do is still data, including a read that matched nothing — `pages_get`, `content_get`, `backend_user_get`, `backend_group_get`, `workspace_get`, `permission_check_page` and the generated `*_get` now answer a missing uid with `{"found": false, "table": ..., "uid": ..., "message": ...}` in place of `{"error": ...}`, which is the only payload shape that changed. Every other response is byte-identical to before; the DTOs exist for type safety, not to reshape the wire format. `ErrorResult` is gone.
- **`No valid fields provided` now names the table and the fields that were dropped.** The six writers that filter a `fields` payload against the writable columns each carried their own copy of the refusal; they now share `FieldRejection::noValidFields()`, which reports `No valid fields provided for table "pages". Ignored, not writable: bogus. Call table_schema to see which fields can be written.` Previously the dropped names were in an `ignoredFields` key that a client had to think to read.

### Security
- **`ctrl.adminOnly` is now honoured on the read path.** `PermissionService::canSelectTable()` consulted only the `tables_select` grant, so a non-admin who held it on a table TYPO3 marks `adminOnly` — `sys_template` above all — could read the table through `record_search`, `record_count`, `table_schema` and the schema resources. That grant is not supposed to be enough: core's list module hides such a table from a non-admin entirely (`RecordListController`), and `DataHandler::checkModifyAccessList()` refuses their writes outright, so only the read side disagreed. It now refuses too, which is the same class of fix as the `non_exclude_fields` one below. `permission_check_table` reports `canSelect: false` for such a table and `permission_check_summary` leaves it out of `tablesSelect`, so the tools that exist to predict the read path say what it will do. Administrators are unaffected, and a table without the flag behaves exactly as before.
- **Record content no longer reaches the audit log.** `AuditLogger` dropped array arguments so that "free-text content never lands in the log", but nearly every write tool takes its payload as a JSON *string* (`fields` on `pages_update`, `content_create`, `record_update_batch`, the generated `*_create` / `*_update`; `search` on the search tools), so the string branch kept the first 100 characters of it — a bodytext, an e-mail address, whatever was being written — in `sys_log`, which every administrator can read and which installations routinely ship to an external log collector. A string holding a JSON object is now reduced to its top-level field names (`{header, bodytext, hidden}`), capped at 20 names, with control characters stripped. Scalars, uid lists and plain-text search terms are unchanged, and a malformed payload is still recorded literally so the failure stays diagnosable.
- **`file_upload_from_url` authorizes the destination before it fetches anything.** The storage and folder were resolved *after* `downloadToFile()`, so the checks that refuse an inaccessible storage or a path outside the user's filemounts ran only once up to 100 MB had already been pulled over five redirect hops. A backend user with no file access at all could therefore make the server fetch from any public URL on every tool call and only then be told no. The storage, the folder and the user's `file_permissions` (via `checkFolderActionPermission('add', …)`) are now checked first, so a denial costs no network I/O. The SSRF hardening on the fetch itself is unchanged.
- **The schema resources honour `tables_select`.** The `table_schema` tool has always refused a table the backend user may not read, but the MCP resources exposing the same information did not: `typo3://schema/tables/{tableName}` returned the full field schema of any TCA table, and `typo3://schema/tables` listed every table in the installation. A non-admin could therefore map structures the backend never shows them — `be_groups`, the `sys_*` tables, extension tables outside their grant. Both now apply `PermissionService::canSelectTable()`: the template refuses with "Access denied" before it reveals whether the table exists, and the listing omits what the user cannot read. Administrators pass the check unconditionally, so their view is unchanged. No row data was ever exposed by either resource.
- **`typo3://system/info` no longer hands the install path to every user.** The resource returned `projectPath` (`Environment::getProjectPath()`, the absolute filesystem path of the installation) and `applicationContext` to any authenticated MCP user, including a non-admin editor. Core gates its System Information toolbar — which shows exactly these — on `isAdmin()`, and a non-admin never sees the path in the backend at all; path disclosure is also the classic multiplier for a later file-write or include bug, while nothing in the MCP surface addresses files by filesystem path. Both fields are now `null` for non-administrators. `typo3Version` (in the About module for every backend user), `phpVersion` and `os` are unchanged, so a client can still tell which API shapes apply.
- **The workspace tools check read access on the table they are given.** `workspace_publish`, `workspace_discard` and `workspace_stage_set` take `table` as a free-form parameter and looked the version up with every query restriction removed and no `tables_select` check, so the difference between "Workspace version not found" and a successful lookup was a uid-existence oracle for tables the caller may not read. `workspace_changes_list` likewise listed uid, pid, state and stage for every workspace-aware table regardless of the grant. The lookup now requires the table to be workspace-aware *and* readable by the caller, and the listing is filtered the same way. The publish/discard/stage authorization itself was never affected — that has always been DataHandler's and the workspaces hook's decision.
- **A workspace version can only be acted on from its own workspace.** The lookup is now bound to `t3ver_wsid = <the caller's workspace>`, so a member of one workspace can no longer publish or discard another's work by uid. Every refusal — unknown uid, another workspace, an unreadable or non-versioned table — returns the same message, which names `workspace_switch` so a client can correct itself.
- **The backend module validates redirect URIs.** `ClientRepository::validateRedirectUrisForRegistration()` — HTTPS, an `http` loopback address or a reverse-domain private-use scheme, no fragment, length and count caps — was applied only to RFC 7591 self-registration. A client created or edited in the module stored whatever was typed, so an administrator could save `http://remote-host/cb` or a URI with a fragment and quietly weaken the exact-match guarantee the redirect matcher rests on. Both actions now run the same validator and report its message as a flash error instead of saving. One policy rather than two.
- **Columns marked `exclude` in TCA now require the `non_exclude_fields` grant.** The read surface returned every column of a value or relation type to anyone holding `tables_select` on the table, so a non-admin could read `pages.TSconfig`, `tt_content.pi_flexform`, the `starttime` / `endtime` / `fe_group` fields and usually `hidden` — columns TYPO3 withholds from them. `exclude` is not an edit-only flag: core's `DatabaseRecordList` builds its columns from `BackendUtility::getAllowedFieldsForTable()`, which applies exactly this check, so such a user is not shown the column in the list module either. `TcaSchemaService` now consults the grant in `getReadFields()`, `getListFields()`, `getWritableFields()`, `getFieldsSchema()` and `getMMFields()`, which covers every list, get, search and schema path as well as the generated tool descriptions. Administrators hold every grant, so their view is unchanged; with no authenticated backend user the fields are withheld rather than exposed. Writes were already safe — DataHandler applies the same check — but naming a withheld field now lands it in `ignoredFields` instead of being dropped inside DataHandler.

- **Raised the TYPO3 requirement past TYPO3-CORE-SA-2026-022.** `typo3/cms-*` was constrained to `^13.4.34 || ^14.3.6`, both of which permit versions of `typo3/cms-backend` affected by CVE-2026-77132 (Information Disclosure via Backend Localization Wizard, fixed in 13.4.35 / 14.3.7). The affected code is core's localization wizard and is not reachable through MCP, but a consumer's fresh `composer install` of this extension could land on a vulnerable core — the same failure the 1.2.0 floor raise closed for SA-2026-021. The floor is now `^13.4.35 || ^14.3.7`, and the `CI` and `Integration Tests` matrix legs are pinned to the same versions.
- **CI runs `composer audit`.** A new `Dependency audit` job fails the build on any published advisory against a resolved dependency, so the next core security release is caught when it is published rather than at the next manual audit.
- **The OAuth client's "Backend User" restriction is now enforced.** The backend module has always offered "Backend User (optional, restricts authorization to this user)" on a client and stored the choice in `tx_msmcpserver_oauth_client.be_user`, but nothing read it back: the consent screen, the code exchange and the refresh all took whichever backend user held the session. An administrator who bound a client to one account was relying on a control that did not exist. `ClientRepository::restrictsToAnotherUser()` is now asked at every point a client turns into a grant — the authorize GET renders an access-denied page instead of the consent form (naming the signed-in account, with an RFC 6749 `error=access_denied` link back to the application), the authorize POST refuses with `403 access_denied`, `exchangeCode()` refuses a code minted for a different account or for a client deleted since, and `refreshToken()` refuses and revokes the whole token family when the client has since been bound to someone else, so re-assigning a client cuts off the account it used to serve. Clients left at "Any user" (`be_user = 0`) behave as before.
- **The OAuth consent screen now applies TYPO3's mandatory-MFA setup gate.** The `requireMfa` policy (`BE/requireMfa`, or user TSconfig `auth.mfa.required`) is enforced by core only in the backend middleware stack: a user who has passed the password but never set a provider up is redirected to the setup screen on every backend route. `/mcp/oauth/authorize` runs in the frontend stack, bootstrapped the backend user with a bare `start()` and treated any uid as authenticated — so such a user (or whoever held their password) could open the authorize URL directly, click Authorize and hold a full-rights token for months while the backend itself refused them every module. `resolveAuthenticatedBackendUserUid()` now mirrors core's check (`isMfaSetupRequired()`, honouring an already-passed `mfa` session flag and switch-user mode) and treats the user as not authenticated: the GET redirects to the backend login, which routes them into MFA setup and, via the continuation cookie, back to the consent screen once it is done; the POST answers `401 login_required`; the post-login bounce does not fire.
- **The consent screen now says where the authorization goes and whether anyone vetted the client.** RFC 7591 registration is unauthenticated by design, so anyone could register a client named `Claude Desktop` with an HTTPS redirect URI on their own host, send a backend user the authorize link, and receive a full-rights code from a consent screen that showed nothing but that name. The screen now names the redirect target (`client.example:8443`, or the whole URI for a private-use scheme) and, for a client that registered itself rather than being created in the backend module, carries a warning that no administrator has verified it. Client names are normalised at registration — control and format characters stripped (a bidi override reverses the displayed name, zero-width joiners hide in it), whitespace collapsed, capped at 255 — instead of merely truncated.
- **Dynamic client registration can be switched off.** New setting `dynamicClientRegistrationEnabled` (default `1`, so nothing changes on upgrade). With `0`, `/mcp/oauth/register` answers `403 access_denied` and the RFC 8414 metadata omits `registration_endpoint`, so an installation that provisions every client in the backend module no longer exposes the endpoint at all. `OAuthMiddleware` takes a new `DynamicRegistrationPolicy` constructor argument; flush the TYPO3 caches after deploying.

### Fixed
- **A backend session with its MFA challenge still open no longer crashes the authorize endpoint.** `BackendUserAuthentication::start()` throws `MfaRequiredException` for that state; the middleware did not catch it, so the request died with an uncaught exception (a 500 — fail-closed, but no way forward). The exception is now caught, the half-authenticated object is not left in `$GLOBALS['BE_USER']`, and the user is sent through the backend login, which takes them to the MFA form.
- **Static analysis never ran against TYPO3 v13.** The `phpstan` CI job matrixed on PHP version only and ran a plain `composer install`, which always resolves to the highest allowed TYPO3 — so half of the supported matrix (v13.4.34+) was unanalysed, while the `tests` job had been covering both branches all along. The job now mirrors the test matrix, and the ten errors that had accumulated behind the gap are fixed: `BackendLayoutView::getBackendLayoutForPage()` returns `?BackendLayout` on v13 and a null would have been dereferenced into a fatal, so `BackendLayoutResource` now reports "No backend layout could be resolved for page N." instead; `DataHandler::$errorLog` is typed `list<non-empty-string>` on v14 but untyped on v13, so its entries are normalized before being relayed. `PasswordHasBeenResetEvent` genuinely does not exist on v13 (the listener is documented as v14-only and is never dispatched there), which `phpstan.neon` now states in two `ignoreErrors` entries scoped to that one file.

## [1.3.1] - 2026-09-08

**Upgrading from 1.3.0.** No database changes and no new settings. `DataHandlerService` takes a third constructor argument (`Psr\Log\LoggerInterface`), so flush the TYPO3 caches after deploying (the DI container is cached). Two behaviours are visible to a client: a `search` condition of an unrecognised shape is now an error instead of a match-everything filter, and a refused or failed write reports DataHandler's message instead of "An internal error occurred".

### Fixed
- **`record_search` / `record_count` matched every row for an operator-keyed condition.** `{"TSconfig":{"like":"msasl"}}` — the shape a client reaches for first — was not the documented `{"op":"like","value":"msasl"}` long form, and `SearchConditionParser` degraded any unrecognised object into `LIKE '%%'`, which matches every non-NULL value. On asl-brno the call returned all 24 pages with any TSconfig, before and after the term had been removed from every one of them, with nothing in the response saying the condition had been dropped. The operator-keyed shorthand is now accepted (`{"like": …}`, `{"gt": …}`, `{"in": [1,2]}` …), as are a list (IN), `true`/`false` (= 1 / = 0) and `null` (IS NULL); anything else is rejected with an error naming the field and the accepted shapes. The integration suite, which itself used the shorthand and so had been passing vacuously, now asserts that a LIKE on `pages.TSconfig` returns only matching pages and `total: 0` when nothing matches.
- **`pages_update` with a new slug over HTTP reported an internal error after the write had succeeded.** TYPO3's redirects extension reacts to a slug change from `processDatamap_afterDatabaseOperations` — after the row is written — and ends in `BackendUtility::setUpdateSignal()`, which hashes the backend user's session id. Core skips that on CLI only; the backend user the extension bootstraps for the HTTP endpoint had no session, so the hook died with "Call to a member function getIdentifier() on null". Title, slug and hidden were stored, the client was told the tool had failed. `BackendUserBootstrap` now gives the user an anonymous, never-persisted session (`initializeSession()`). The stdio transport was not affected.
- **Write failures are no longer a generic "An internal error occurred".** `DataHandlerService` relays DataHandler's `errorLog` — TYPO3's own editor-facing refusals such as "Attempt to modify record … without permission" — as the tool error. When a DataHandler hook throws, the tool reports the exception class and code, what was being done (`updating pages:68`) and that the change **may already have been applied**, so a client knows to read the record back; the raw message goes to the TYPO3 log only, since it can embed SQL or file paths.
- **`record_search` / `record_count` rejected a plain-text `search` on tables other than pages and content.** `search: "Brio"` on a dynamic table answered "search must be a JSON object, but is not valid JSON: Syntax error", although `pages_search` and `content_search` accept a bare term. Both tools now LIKE-match a plain-text term against the table's label field (TCA `ctrl.label`, e.g. `title`); a table that declares none rejects the term with the JSON shape to use instead (`{"code":{"like":"Brio"}}`), and both tool descriptions say so.

### Changed
- README: the `search` parameter's accepted shapes are documented in one table for `record_search` and `record_count`, tool errors from DataHandler are described under Tools Reference, and the AI Client Configuration section notes that clients cache the tool list and must be restarted after an upgrade or after enabling a table.

## [1.3.0] - 2026-09-07

**Upgrading from 1.2.0.** No database changes and no new settings. Two things are visible to a client: `select` / `group` fields with an `MM` table now appear in `table_schema`, `*_get`, `*_list` (via `selectFields`) and `record_search` as lists of related UIDs, and the write tools accept them instead of reporting them in `ignoredFields`. A `record_search` / `record_count` that filtered or ordered on such a field was matching against the relation count before; it now returns an error.

For PHP integrations extending the extension: `RecordService` takes a fourth constructor argument (`MmRelationResolver`) and `DataHandlerService` a second (`MmFieldNormalizer`); `TableToolConfig` gained an optional `mmFields` parameter.

### Added
- **Many-to-many relation fields are first-class.** A `select` or `group` column with an `MM` table (e.g. `tx_msdarts_domain_model_team.groups`, a `selectCheckBox` relating teams to groups) was treated as neither readable nor writable: missing from `table_schema`, from every `*_get` / `*_list`, and silently dropped into `ignoredFields` by `*_create`, `*_update`, `*_update_batch` and `record_update_batch` — so a team could not be assigned to a group through MCP at all. Such fields now appear in the schema with `"relation": "mm"`, `"mm": "<mm table>"`, `foreignTable` / `allowed` and `minitems` / `maxitems`; are returned by the read tools and `record_search` as lists of related UIDs (`"groups": [20, 21]`, resolved through core's `RelationHandler` so `MM_opposite_field`, `MM_match_fields` and the workspace overlay behave as in the backend, reading under the version's uid in a workspace); and are accepted by every writer as a JSON array or comma-separated string, with an empty list clearing the relation and a non-integer entry rejected with an error naming the field. A `group` field allowing several tables uses the `table_uid` form in both directions. Only fields that were actually selected are resolved, and the default list fields never include one, so a plain `*_list` stays a single query. `record_search` / `record_count` reject a condition on an MM field, and the search tools reject an `orderBy` on one, instead of matching or sorting against the relation count its column stores. A dry run of `record_update_batch` / `<prefix>_update_batch` validates MM values the same way the real write does, so a preview cannot report a rejected value as valid. The generated tool descriptions mark these fields as `groups (uid list)`. `inline`, `file`, `category` and select/group fields without MM are unchanged.

### Changed
- **The integration suite installs a fixture extension.** `Tests/Integration/Fixtures/mcp_mm_fixture` (a team table with a select MM and a group MM column) is added as a path repository by `setup-typo3.sh` and registered via `EXTCONF`, so the MM round-trip through DataHandler is tested against TCA the repository controls.

## [1.2.0] - 2026-09-01

**Upgrading from 1.1.0.** No database changes. Three behaviours differ from 1.1.0 — none require action, but each is visible to a client or an extending integration:

1. **Successful reads are no longer written to `sys_log`.** The new `auditLogLevel` setting defaults to `mutations`. Writes and *all* failures are still recorded. Set `auditLogLevel = all` in the extension configuration to keep 1.1.0's behaviour.
2. **In a non-live workspace, `pages_list` / `content_list` / `record_search` and the generated `<prefix>_list` return `hasMore` instead of `total`,** and `record_count` reports `{count, exact}`. The live workspace is unchanged. A client that reads `total` unconditionally needs to handle its absence outside live — it was over-reporting there before, so the value it read was wrong anyway.
3. **`record_search` and `record_count` report a malformed `search` or an unknown `orderBy` as a tool error** rather than a `200` carrying `{"error": ...}`. `pages_search` and `content_search`, which previously degraded silently, now report the same way.

For PHP integrations extending the extension: `RecordService::count()` returns `array{count: int, exact: bool}` instead of `int`, and `findByPid()` / `search()` omit `total` outside the live workspace.

### Security
- **Raised the TYPO3 requirement past TYPO3-CORE-SA-2026-021.** `typo3/cms-*` was constrained to `^13.4.24 || ^14.3.0`, both of which permit versions affected by CVE-2026-19418 (Broken Access Control in Backend and Install Tool, fixed in 13.4.34 / 14.3.6) — so a consumer's fresh `composer install` could land on a vulnerable core. The floor is now `^13.4.34 || ^14.3.6`, and the CI matrix legs are pinned to the same versions so the supported floor is what actually gets tested.
- **Guzzle updated past five advisories** (`7.14.2` → `7.15.5`), the worst high severity: noncanonical host bypassing host-based checks (CVE-2026-69246), noncanonical cookie domain keeping subdomain scope (CVE-2026-69245), URI fragments disclosed in redirect `Referer` headers (CVE-2026-67354), host-only cookie scope not preserved (CVE-2026-67355), and unbounded response cookies risking denial of service (CVE-2026-67353). Guzzle is a transitive dependency of `typo3/cms-core`; **this extension does not use it anywhere**. `file_upload_from_url` — the only code here that fetches a remote URL — uses ext-curl directly with `CURLOPT_FOLLOWLOCATION` off, a manual redirect loop that re-resolves and re-validates every hop, and no cookie jar, so none of the five were reachable through it.
- **PHP_CodeSniffer updated past CVE-2026-67434** (OS command injection, `4.0.1` → `4.0.4`). Development-only, but it runs in CI.

`composer audit` is now clean.

### Fixed
- **OAuth consent was broken on plain-HTTP installs.** The `mcp_csrf` cookie hardcoded `Secure`, so the browser silently discarded it and every consent submission was rejected with `403 CSRF validation failed` — the Authorize button appeared dead and the message named the wrong cause. The flag is now derived from the request scheme, as `OAuthContinuationCookie` already did for the sibling cookie in the same flow.
- **`tx_news_domain_model_news` is no longer registered out of the box.** `ext_localconf.php` put it in `EXTCONF` on every installation, exposing nine CRUD and batch tools for it without the administrator opting in — bypassing the extension-table discovery module, burning the `news` prefix globally, and relying on the EXTCONF path that deliberately skips discovery's table/prefix/label validation. The registration moves into the README as a worked example.
- **Tool parameters taking a JSON object are validated instead of asserted.** All 12 `fields` sites decoded under a `@var array<string, mixed>` annotation; `JSON_THROW_ON_ERROR` guarantees valid JSON, not a JSON *object*, so `fields: "5"` reached `array_intersect_key()` and raised a `TypeError` reported as the opaque "An internal error occurred". The new `JsonObjectParser` names the parameter and what arrived. The dynamic `*_create` tools additionally decoded *outside* `RegistrarToolRunner`, so a malformed `fields` produced no `sys_log` entry and no error sanitisation.
- **`pages_search` / `content_search` no longer degrade silently.** A near-miss like `{"title":"Home"` (missing brace) became a LIKE on the raw literal and matched nothing, and an unknown `orderBy` fell back to the default `uid` sort — both without a signal. Parameter handling for all four search tools now lives in one `SearchParamResolver`. Note that `record_search` / `record_count` report a malformed `search` or an unknown `orderBy` as a `ToolCallException` rather than a 200 carrying `{"error": ...}`, matching what `SearchConditionParser` already did for an unsupported operator inside the same tools.
- **`file_search` escapes LIKE wildcards in `namePattern`.** `%` and `_` acted as wildcards, so `report_2024` also matched `reportX2024` and `%` returned the whole (mount-scoped) storage.
- **A backend user with no workspace access is treated as live.** Core parks a non-admin who can reach neither the live workspace nor any custom one at `workspace_id = -99`; `isLive()` read every non-zero id as a workspace, so such an editor took the workspace-overlay path for no reason. The `WorkspaceRestriction` on the query still uses the raw id, so this affects the overlay alone.
- **Workspace reads paginate and count over the overlay.** `findByPid()` / `search()` ran a separate COUNT for `total` and applied `setMaxResults()` before `overlayMany()` dropped rows hidden in the workspace, so `total` over-reported, pages came back short while later records still existed, a client walking `offset += limit` silently skipped records, and `record_count` disagreed with `record_search` for the same query. Outside the live workspace these tools now fetch, overlay, then slice, returning `hasMore` in place of `total`; `count()` walks the overlaid set and returns `{count, exact}`. **API change:** `RecordService::count()` returns `array{count: int, exact: bool}` instead of `int`, and `findByPid()`/`search()` omit `total` in a non-live workspace. The live path is unchanged.

### Added
- **Configurable audit log level (`auditLogLevel`).** `all` / `mutations` / `errors` / `off`. **The default is `mutations`, which changes existing behaviour**: successful reads are no longer written to `sys_log`. They were the unbounded part — an agent session doing a few thousand `pages_list` / `record_search` / `content_get` calls wrote a few thousand rows, each an `INSERT` in the hot path of the tool call, into a table shared with TYPO3 core's own logging that `mcp:cleanup` does not prune. Every failure is still logged at `mutations`, failed reads included. Set `auditLogLevel = all` to restore the previous behaviour. Read/write classification is fail-closed: the read shapes are enumerated and anything unrecognised counts as a write, so a tool added later under an unfamiliar name lands in the trail rather than falling out of it.
- **Dry-run mode on the destructive tools.** `record_delete_batch`, `record_update_batch`, `record_move_batch`, `pages_delete`, `content_delete` and the generated `<prefix>_delete` / `<prefix>_delete_batch` / `<prefix>_update_batch` / `<prefix>_move_batch` take `dryRun: true` and return exactly what would change — affected UIDs, skipped UIDs, and for updates the fields that would be written and ignored — without touching the database. Responses carry `"dryRun": true`, and single-record deletes report `"deleted": false`, so a preview cannot be read as a completed change. A dry run on a single delete also verifies the record is readable, so it agrees with what the real call would do rather than optimistically reporting "would delete".

### Changed
- **Table CRUD tools are generated from one place.** `DynamicToolRegistrar` was 778 lines of nine near-identical `register*Tool()` methods, each a static closure wrapping another static closure with 8-12 variables threaded through two `use (...)` lists, and the same four-line array-shape docblock pasted nine times. Tools are now invokable handler objects built from a `TableToolConfig` by a `TableToolFactory`, registered through the SDK's `[$instance, '__invoke']` handler form; the registrar is down to 187 lines and only decides which tables get tools. The redirect and scheduler registrars take their get/update/delete from the same factory instead of hand-rolling them, which is where TMS-31's bug came from. No change to any tool's name, parameters or return type; `redirect_update` and `scheduler_update` pick up the dynamic tools' slightly fuller description wording.
- **mcp/sdk bumped to ^0.8.** v0.8.0 adds MCP spec revision `2026-07-28`: `StreamableHttpTransport` now classifies every request and routes it to either the handshake-era or the modern (stateless) dispatcher, so the same `/mcp` endpoint serves both client generations. `McpServerMiddleware` no longer passes `ProtocolVersionMiddleware` in its custom middleware list — since 0.8 that middleware belongs to the handshake leg only (`StreamableHttpTransport::handshakeMiddleware()`, applied by the transport itself), and running it at the edge would reject every modern-era request. The `DnsRebindingProtectionMiddleware` opt-out is unchanged. Every other SDK API the extension consumes (`Server::builder`, the `Builder` fluent methods, `SessionStoreInterface`, `StdioTransport`, `Server::run`, and the `ToolCallException`/`ResourceReadException`/`PromptGetException` exceptions) is unchanged; both eras share one registry, container and session manager, so `ErrorHandlingContainer`, `DatabaseSessionStore` and the audit log apply to modern-era traffic as well. Note that 0.8 answers a not-found tool/prompt/resource with JSON-RPC `-32602` instead of `-32002`.

## [1.1.0] - 2026-07-28

### Security
- **File operations now really honour a non-admin's file mounts** ([#8](https://github.com/marekskopal/typo3-mcp-server/issues/8)). Filemounts, `evaluatePermissions` and the user's `file_permissions` are attached to a `ResourceStorage` by core's `StoragePermissionsAspect`, which is gated on `ApplicationType::fromRequest(...)->isBackend()`. The MCP endpoint runs in the *frontend* middleware stack and `mcp:server` runs in CLI, so that listener never fired and storages were handed out with their constructor defaults. Because `isWithinFileMountBoundaries()` and `checkUserActionPermission()` short-circuit to `true` while `evaluatePermissions` is off, an editor mounted only on `/user_upload/` could read, write, move, rename and delete anywhere in a storage they held any mount in — an upload addressed to `/examples/` silently landed in `fileadmin/examples/` — and their `file_permissions` (addFile/deleteFile/…) were ignored entirely. A new `StoragePermissionService` applies the same restrictions core does, so mount confinement, read-only mounts and file-operation rights are enforced on every file tool. Administrators keep unrestricted access, as in core. Affects 0.12.1 through 1.0.0.
- **`file_search` mount confinement is no longer dead code.** The identifier filter added in 1.0.0 branches on `$storage->getEvaluatePermissions()`, which was always `false` on the MCP paths for the reason above, so non-admin searches still enumerated whole storages. It now takes effect. Its unit tests stubbed the flag to `true` and therefore passed against behaviour production never exhibited; the integration suite now covers the real path with a mounted editor.

### Added
- **`file_storage_list` tool** reporting the storages the current user may access, each with its file mounts (`path`, `title`, `readOnly`) and a `fullAccess` flag for unrestricted (admin) storages. Enforcement alone left an AI client blind — no tool exposed the valid roots, so it would keep addressing paths relative to the storage root and collecting permission errors.
- **`file_list` on `/` returns the user's mount folders** when the storage root lies outside them, mirroring the backend file list, instead of failing with a permission error and leaving the client with no way to discover where it may work. Storages whose root is itself a mount, and unrestricted storages, list normally; a restricted storage with no usable mount still surfaces core's permission error rather than a misleading empty listing.
- File tool descriptions now point at `file_storage_list` for resolving valid directory paths.

### Changed
- **mcp/sdk bumped to ^0.7.** No code changes were required: every SDK API the extension consumes (`Server::builder`, the `Builder` fluent methods, `SessionStoreInterface`, `StreamableHttpTransport`/`StdioTransport` constructors, `Server::run`, and the `ToolCallException`/`ResourceReadException`/`PromptGetException` exceptions) is unchanged in v0.7.0. The release adds an opt-in `Builder::setLazyLoading()`, hardens JSON-RPC input parsing, and now rejects malformed `Mcp-Session-Id` headers itself — the latter overlaps with, but does not conflict with, the existing 400 guard in `McpServerMiddleware`.

## [1.0.0] - 2026-07-03

First stable release. **Run `vendor/bin/typo3 database:updateschema` after upgrading** — this release adds a `dynamically_registered` column to `tx_msmcpserver_oauth_client`.

### Fixed
- **Root-level records were invisible to non-admins.** The page-permission read constraint introduced in 0.12.4 restricted non-`pages` tables to `pid IN (accessible pages)` — a set that can never contain `0` — so every record stored at pid 0 disappeared for non-admin users. `sys_redirect` is a rootLevel table, so `redirect_list` returned nothing and `redirect_get` reported "not found" for editors. Root-level records are now readable again under the table-level `tables_select` grant.
- **`record_count` now honours page-level read permissions.** `count()` was the one read path left out of the 0.12.4 page-permission fix, so counts still leaked for pages outside a non-admin's ACLs and disagreed with `record_search` totals.
- **`mcp:cleanup` no longer deletes admin-created OAuth clients.** The unused-client purge applied to *all* clients without authorizations after 30 days — including clients created manually in the backend module, whose random `client_id` is unrecoverable once deleted. Clients now carry a `dynamically_registered` flag set only by the unauthenticated registration endpoint, and the purge is scoped to it.
- **Invalid dynamic-tool prefixes are rejected when saved.** The extension-table module accepted any non-empty prefix (e.g. `News` or the reserved `record`), which tool registration then silently dropped. Validation is now shared between the module and the registrar, and the save fails with a message naming the problem.
- **Unknown search operators produce a client-visible error.** A typo'd operator (or a non-string `op`) surfaced as a generic "internal error"; the MCP client now receives a message naming the offending operator and listing the supported ones.

### Security
- **Non-admin reads are confined to the user's webmounts.** Page ACLs alone did not fully mirror the backend: a page whose `perms_*` grant SHOW was still returned even when it lay outside the user's mounted page trees. Reads now additionally require the page to be inside the webmounts (expanded to descendants with SHOW, cached per request).
- **Password resets via TYPO3's PasswordReset service revoke MCP tokens (TYPO3 v14+).** The 0.12.4 DataHandler hook did not fire for the "forgot password" email flow or `backend:resetpassword`, which write to `be_users` directly; a listener for `PasswordHasBeenResetEvent` now covers them. TYPO3 v13 dispatches no event for this flow — there, additionally disable the user or revoke their tokens in the backend module after an email reset.
- **`file_search` is confined to the user's filemounts.** The storage-access gate from 0.12.4 still allowed enumerating an entire accessible storage; non-admin results are now restricted to identifiers under the user's filemount folders (none → empty result).
- **UID probing, translations and file references honour page permissions.** `findExistingUids`/`findTranslations` now apply the page-level read constraint (closing a per-page existence oracle through batch-tool "skipped" responses), and `file_reference_list` verifies the parent record is visible before returning reference metadata.
- **Audit log records the target of registrar tool calls.** Dynamic/redirect/scheduler/workspace tools logged an empty argument list and never populated `sys_log.tablename`/`recuid`; all 26 call sites now record redacted arguments plus the affected table and record uid.
- **`workspace` is a reserved dynamic-tool prefix**, so a discovered table can no longer shadow the built-in workspace tools.

### Changed
- Extension state is now **stable**; the README beta notice is gone.
- `ext_emconf.php` now requires TYPO3 13.4.24+ / 14.3+, matching composer.json.
- Added `SECURITY.md` (private vulnerability reporting via GitHub Security Advisories or email).
- composer.json gained support links, author email and discoverability keywords; `LICENCE` was renamed to `LICENSE` for automatic license detection.
- README documents the `refreshTokenMaxLifetime` and `sessionLifetime` settings and the unused-client purge.
- The integration suite gained a non-admin editor scenario covering root-level record reads, webmount containment, count/search consistency and table-grant enforcement.

## [0.12.4] - 2026-07-02

Security-hardening release addressing the findings of a full audit (OAuth layer, request/session path, data access, file operations, permissions). **Run `vendor/bin/typo3 database:updateschema` after upgrading** — this release adds a `family_expires` column to `tx_msmcpserver_oauth_authorization`. Existing rows default to `0` (uncapped) and keep working.

### Security
- **Record reads now enforce page-level permissions for non-admins.** Read paths (`findByUid`/`findByPid`/`search`/`count`) only checked the table-wide `tables_select` grant, so an editor could read pages and content across the entire installation regardless of the per-page `perms_*` ACLs the backend enforces. A `PagePermissionRestriction` (PAGE_SHOW) is now applied for non-admins — directly on `pages`, and via a page (`pid`) subquery for other page-bound tables. Admins keep unrestricted access.
- **Deleting an OAuth client now revokes its tokens.** Deletion only soft-deleted the client row, so its access tokens kept working until expiry and its refresh grant could be rotated indefinitely. Deletion now revokes every authorization for the client, and `refreshToken()` additionally verifies the client still exists (covering hidden/disabled clients).
- **`file_search` now enforces storage access.** It queried `sys_file` directly with all restrictions removed, filtered only by storage uid, letting any user enumerate file metadata of any storage. It now resolves the storage through the backend user's accessible storages first.
- **Atomic single-use consumption of authorization codes and refresh tokens.** Both did a non-atomic check-then-update, so two concurrent token requests could both succeed. Consumption is now a conditional `UPDATE … WHERE revoked = 0` with an affected-row check; a refresh token that loses the race is treated as reuse and revokes the family (OAuth 2.1 §6.1).
- **Refresh grants now have an absolute lifetime.** Rotation reset the refresh-token expiry each time, so a grant could be kept alive forever. A `family_expires` cap is recorded at grant creation, carried through rotations, and enforced. Configurable via the `refreshTokenMaxLifetime` setting (default 90 days).
- **Backend-user password changes revoke MCP tokens.** Token validation does not re-check the password, so tokens issued before a credential reset kept working. A DataHandler hook now revokes a user's authorizations when their `be_users.password` changes.
- **`cache_clear` "all" scope is admin-only.** Flushing every cache (including system caches) is now restricted to administrators, matching core; page-scoped flushes remain available to editors.
- **Read helpers gated and unknown search operators rejected.** `findExistingUids`/`findFileReferences`/`findTranslations` now apply the same read-access check as other reads (closing a UID/metadata oracle via the batch tools), and unknown search operators are rejected instead of silently degrading to a broad substring `LIKE`.
- **MCP session writes enforce ownership.** `DatabaseSessionStore::write()` now refuses to overwrite a session owned by a different backend user, mirroring `read`/`destroy`.
- **Dynamic-tool registration validates discovered-table rows.** Prefix/label/table-name values from the DB are validated (format, reserved/collision, exclusion list, control-character stripping) before being turned into tool names and descriptions.
- **Prompt handlers now go through centralized error handling and audit logging**, so prompt invocations are audited and their exceptions sanitized rather than relayed verbatim.
- **OAuth client registration input hardened.** A malformed JSON body now returns `400` instead of an uncaught 500, and `client_name` is capped to the column length.

### Changed
- **`mcp:cleanup` purges unused OAuth clients.** Dynamically registered clients older than 30 days with no authorizations are now deleted, bounding growth of the unauthenticated-writable client table.
- **Audit log is more complete.** A size-capped, scalar-only subset of tool arguments (uid/pid/table — never field payloads) is now recorded, and swallowed log-write failures are reported to the PSR logger instead of vanishing silently.

## [0.12.3] - 2026-06-17

### Fixed
- **Incompatible with a language prefix on the default language.** On installations where every language — including the default — carries a URL prefix (e.g. `/de/`), `typo3/cms-frontend/base-redirect-resolver` 404'd the prefix-less `/mcp` endpoint and the `/.well-known/...` discovery paths before the MCP middlewares ran. Both frontend middlewares now run *before* `typo3/cms-frontend/site` (and therefore before the base-redirect resolver), short-circuiting their own paths ahead of site/language resolution and passing every other request straight through. The bogus `after: typo3/cms-frontend/normalize-params` dependency (a non-existent identifier that was silently ignored) is corrected to `typo3/cms-core/normalized-params-attribute`. Thanks to @koehnlein for the report (#3).

## [0.12.2] - 2026-06-12

Re-release of 0.12.1. **Use 0.12.2, not 0.12.1** — the 0.12.1 tag was first pushed at a commit whose integration tests failed; the fix below moved the tag, but Packagist pins a tag to its original commit and won't pick up a moved tag, so this is published as a new patch. 0.12.2 contains everything in 0.12.1 (see below) plus the fixes here. The `database:updateschema` note from 0.12.1 still applies.

### Fixed
- **Record search tools** (`record_search`, `pages_search`, `content_search`, `backend_user_list`, `backend_group_list`) failed against a real database. TYPO3's `ExpressionBuilder` already quotes field identifiers, so the defense-in-depth `quoteIdentifier()` call added in 0.12.1 double-quoted them and produced invalid SQL. Reverted — the field names were already safe. (LIKE wildcard escaping of the *value* is unaffected and retained.)
- **File and directory tools** were denied for every user, including admins. 0.12.1 forced `evaluatePermissions` on a storage resolved via `StorageRepository`, which has no filemounts attached, so all actions fell outside the (empty) filemount boundaries. Storages are now resolved through `BackendUserAuthentication::getFileStorages()`, which returns only the user's accessible storages already configured with their filemounts and permission evaluation (admins get every storage with full access) — preserving the filemount enforcement intended in 0.12.1 without breaking access.

## [0.12.1] - 2026-06-12

Security-hardening release from a full audit of the OAuth layer, MCP request path, tools/services, and file operations. **Run `vendor/bin/typo3 database:updateschema` after upgrading** — this release adds a `be_user` column to `tx_msmcpserver_mcp_session` and a `token_family` column to `tx_msmcpserver_oauth_authorization`.

### Security
- **Record reads now enforce `tables_select`.** `RecordService` read methods (`findByUid`, `findByPid`, `search`, `count`) removed all query restrictions, so any authenticated MCP user could read every TCA table via `record_search`/`record_count`/`table_schema` and the generic get/list tools — including `be_users` and `fe_users` — bypassing the admin gate on the dedicated backend-user tools. All read paths and `table_schema` now check the backend user's `tables_select` grant (admins pass automatically).
- **File operations now enforce filemount permissions.** `FileService::getStorage()` returned a `ResourceStorage` with `evaluatePermissions = false`, so a restricted editor could list/read/upload/move/rename/copy/delete files in any storage and path. `setEvaluatePermissions(true)` is now set so FAL honours the user's filemounts and file-operation rights.
- **MCP sessions are bound to the authenticated user.** The session table gained a `be_user` column; `exists`/`read`/`destroy` now refuse a session owned by a different backend user, closing cross-user session-state tampering / DoS via a leaked session id.
- **Refresh-token reuse revokes the whole token family.** Token pairs are tagged with a `token_family` inherited across rotations; replaying an already-revoked refresh token now revokes every token in that family (OAuth 2.1 §6.1).
- **PKCE is validated on the authorize POST**, not just the GET — a crafted POST could previously mint an authorization code bound to an empty or non-S256 challenge.
- **Dynamic client registration validates `redirect_uris`** (RFC 8252: https / http-loopback / reverse-domain private scheme only; count and length capped) instead of storing arbitrary values.
- **Consent screen hardened** with `X-Frame-Options: DENY`, CSP `frame-ancestors 'none'`, `Cache-Control: no-store`, and `X-Content-Type-Options: nosniff` (anti-clickjacking / no-cache).
- **`be_users` `starttime`/`endtime` enforced** when bootstrapping a backend user from a token, so a token for a time-limited account stops working outside its validity window.
- **Registrar-based tools** (dynamic table CRUD, redirects, scheduler, workspaces) are now audit-logged like attribute tools, and no longer relay raw exception messages to the client.
- **Raw exception messages are no longer leaked** to MCP clients (`ErrorHandlingProxy` returns a generic message; full detail is logged server-side).
- **Token endpoint returns a generic `invalid_grant`** instead of distinct per-step error strings (enumeration oracle); the specific reason is logged server-side.
- **`WWW-Authenticate` metadata URL is derived from the trustedHostsPattern-validated host** rather than the raw `Host` header.
- **Audit-log writes hardened**: the error message is kept out of the `details` format string and stripped of control characters, and failures are logged at level `error`.
- **Rate limiting no longer fails open** when the client IP is unresolved (such requests are bucketed under a shared key), and **LIKE search wildcards are escaped**.
- **Defense-in-depth**: loopback redirect URIs must match the query string (only the port may vary); batch UID lists are capped (500) and negative pagination offsets clamped.

### Fixed
- A malformed `Mcp-Session-Id` header returned HTTP 500 (uncaught `Uuid::fromString` exception); it now returns a clean 400.

### Documentation
- README Tools Reference now documents the Permissions (`permission_check_*`), Redirects (`redirect_*`), and Scheduler (`scheduler_*`) tools, and corrects the dynamic extension tools from 6 to 9 per table (the `*_delete_batch` / `*_update_batch` / `*_move_batch` variants).

### Internal
- **Tests grew from 637 to 660.** PHPStan max + PHPCS green. Shared helpers extracted for registrar tool execution (`RegistrarToolRunner`) and batch UID parsing (`UidListParser`).

## [0.12.0] - 2026-06-02

### Changed
- **OAuth login delegated to the real TYPO3 backend login form.** The `/mcp/oauth/authorize` endpoint no longer ships its own username/password form. Unauthenticated authorize requests now set a short-lived HMAC-signed `mcp_oauth_continuation` cookie (sha256 over the relative URL + 600s expiry, keyed off `$GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey']`) and 302 to `/typo3/login`. A sibling backend-stack middleware intercepts `/typo3/main` post-login, verifies the cookie + `BE_USER`, and issues a top-level 302 back to `/mcp/oauth/authorize` — so the consent screen (single "Authorize Access" / "Cancel" button per RFC 6749 §4.1.2.1) renders outside the backend shell and the desktop-OAuth localhost callback redirect is not subject to the backend's `form-action 'self'` CSP. The bounce path-validates the cookie payload against `<basePath>/oauth/authorize?` before honouring it. MFA, `starttime`/`endtime`, per-user lockout, and `sys_log` failed-login entries come along for free (closes TMS-4).

### Removed
- **Custom credential flow.** `OAuthMiddleware::authenticateBackendUser`, `renderAuthorizeForm`, the inline `mcp_csrf`-only username/password form, and the `PasswordHashFactory` / `ConnectionPool` dependencies in `OAuthMiddleware` are gone. Existing `tx_msmcpserver_oauth_client` registrations keep working — only the *user-facing* auth UI changed.

### Internal
- **mcp/sdk bumped to ^0.6.** The v0.6.0 default `StreamableHttpTransport` middleware stack added `DnsRebindingProtectionMiddleware`, which only allows `localhost`/`127.0.0.1`/`[::1]` for `Host`/`Origin` and would 403 every real TYPO3 deployment. `McpServerMiddleware` now passes an explicit middleware list (`[CorsMiddleware, ProtocolVersionMiddleware]`) — bearer-token auth above is the actual protection here. Also adapted `Builder::addResource`/`addResourceTemplate` calls to the new `$title` parameter via named arguments.
- **Tests grew from 613 to 637** (+ `AuthorizeParamsValidatorTest`, `OAuthContinuationCookieTest`, refreshed `OAuthMiddlewareTest` covering unauth → backend-login redirect with continuation cookie, authed → consent form rendered, POST → auth-code created, POST without BE session → 401, `/typo3/main` bounce success / tampered cookie / unauthenticated / foreign URL paths). PHPStan max + PHPCS green.

## [0.11.0] - 2026-05-24

### Added
- **Configurable MCP base path:** new `mcpBasePath` extension setting (default `/mcp`) lets the MCP endpoint and OAuth sub-paths live under a different prefix when `/mcp` is already taken by another handler. OAuth endpoints follow the prefix (e.g. `/typo3-mcp/oauth/authorize`); the OAuth metadata advertises the configured path. Discovery documents follow RFC 8414 §3.1 / RFC 9728 §3 path-insert — for `mcpBasePath = /typo3-mcp` they live at `/.well-known/oauth-authorization-server/typo3-mcp` and `/.well-known/oauth-protected-resource/typo3-mcp`, with `issuer` / `resource` set to the full `https://host<mcpBasePath>` URL. Default `/mcp` now serves at `/.well-known/oauth-authorization-server/mcp` (previously `/.well-known/oauth-authorization-server`); spec-compliant clients rediscover the URL automatically via the WWW-Authenticate `resource_metadata=` hint.
- **`pages_move` tool:** moves a page (with its subpages) to a new position. Takes exactly one of `targetPid` (move as first child of that parent) or `afterUid` (move as next sibling after that page). Mirrors `content_move`; shares the `MoveTarget` helper. Closes the gap where single-page moves required falling back to the generic `record_move_batch`.

### Security
- **`file_upload_from_url` hardened against DNS rebinding and redirect-based SSRF.** Previously the host's IP was validated once via `gethostbyname`, then `fopen($url, ...)` re-resolved DNS at read time — a short-TTL rebind could flip to a private IP between the two calls. `follow_location: 1` also let a public URL 302 to a cloud metadata endpoint (e.g. `169.254.169.254`) without re-validation. The downloader now uses cURL with `CURLOPT_RESOLVE` pinning the validated IP for the entire connection, `CURLOPT_FOLLOWLOCATION` disabled, and a manual redirect loop (max 5 hops) that re-runs scheme + host + IP checks at every hop. `CURLOPT_XFERINFOFUNCTION` enforces the 100 MB cap. `ext-curl` is now an explicit composer requirement.

### Fixed
- **Race-safe upsert in `McpSessionRepository` and `DiscoveredTableRepository`.** Both repositories switched from SELECT-then-INSERT/UPDATE to INSERT-first + catch `UniqueConstraintViolationException` (the pattern already used by `RateLimitService`). Closes a narrow Postgres race window between SELECT and INSERT, and also resolves the original MariaDB "0 affected rows on identical-payload UPDATE" quirk that motivated v0.10.0's d165022 — the UPDATE no longer relies on row-count semantics.

### Internal
- **CI test matrix aligned with `composer.json`:** TYPO3 v14 row was pinned to `^14.1` but `composer.json` requires `^14.3.0`. Matrix now tests `^14.3`.
- **Code coverage reporting in CI:** new `coverage` workflow job runs PHPUnit with pcov and writes a Classes / Methods / Lines summary into the GitHub Actions step summary so coverage trends are visible on each PR.
- **README:** added concrete TYPO3 Scheduler UI steps and a cron example for `mcp:cleanup`. Refreshed the "48+ tools" / "545 tests" claims that had drifted.

## [0.10.0] - 2026-05-21

### Added
- **Persistent MCP sessions:** Session state moves from the SDK's `FileSessionStore` (`var/mcp-sessions/`, wiped on container restart) to a new `tx_msmcpserver_mcp_session` table via `DatabaseSessionStore`. Containers can restart without invalidating active clients; the `Mcp-Session-Id` header keeps working across deploys.
- **Sliding session TTL:** Every read and existence check on a session bumps `last_activity`, so idle TTL only triggers when truly idle. Configurable via the new `sessionLifetime` extension setting (default 86400 seconds / 1 day).

### Changed
- **`mcp:cleanup`** prunes expired DB sessions via `McpSessionRepository::deleteExpired` (TTL-aware cutoff) instead of scanning `var/mcp-sessions/`. The old directory becomes vestigial after upgrade.

### Fixed
- **`404 + JSON-RPC -32600 "Session not found"` rewritten to `401 + WWW-Authenticate`** by `McpServerMiddleware`. MCP clients that auto-retry on 401 transparently re-run OAuth + handshake instead of surfacing the error to the user.
- `McpSessionRepository::upsert` uses a SELECT-then-INSERT/UPDATE pattern (matching `DiscoveredTableRepository::insertIfNew`) to avoid duplicate-key errors when MariaDB's update returns 0 affected rows for identical-payload writes in the same second.

### Upgrade notes
Run `vendor/bin/typo3 database:updateschema` after upgrading to create the new `tx_msmcpserver_mcp_session` table. In-flight sessions on existing installs will be lost once on first deploy; clients will re-handshake on the next request.

## [0.9.3] - 2026-05-21

### Fixed
- **`passthrough` TCA columns stripped from create/update payloads:** Columns with `type: passthrough` (most commonly inline parent FKs like `tx_mspricing_domain_model_planfeature.plan`) were dropped before reaching DataHandler, so child records created via `<prefix>_create` ended up with their parent FK at `0` and never appeared under the parent. `_update` rejected the same field with "No valid fields provided". `passthrough` is now allowlisted in `TcaSchemaService`; DataHandler writes the scalar value directly, and system fields stay excluded via `getSystemFields()`.
- **Scheduler tools failed on TYPO3 v13** with `Unknown column 'pid'`. `SchedulerToolRegistrar` now introspects `tx_scheduler_task` at registration time via `AbstractSchemaManager::introspectTableByUnquotedName()` and exposes only the columns that exist. The `tasktype` / `task_group` / `disable` filter parameters are dropped from queries when their column is missing, so the tool degrades gracefully on schemas without TCA-defined columns. (The bug was latent before v0.9.2 — the default 50-tool pagination hid `scheduler_list` from the test client.)

## [0.9.2] - 2026-05-21

### Fixed
- **Tools missing for clients without pagination support:** The MCP SDK's default `paginationLimit` of 50 truncated `tools/list` responses, hiding dynamic CRUD tools past the first page for clients that don't follow `nextCursor`. `McpServerFactory` now sets the limit to 500 so practical installs fit in a single page.
- **`pi_flexform` (and any `flex` TCA column) stripped from create/update payloads:** `TcaSchemaService` excluded the `flex` type from readable/writable fields, so `content_create`, `content_update`, `record_update_batch`, and every dynamic `<prefix>_create` / `<prefix>_update` tool silently dropped the field with "No valid writable fields provided". `flex` is now allowlisted; DataHandler accepts the raw XML string.
- **`record_search` rejected empty input:** Passing `""` produced "Invalid JSON" and `"{}"` produced "No valid search fields provided", so listing everything in a `pid` required inventing a bogus `field=value`. Empty input is now treated as "no field filter"; inputs containing only unknown fields still error so typos remain visible.

## [0.9.1] - 2026-05-20

### Fixed
- **Soft-deleted records leaking into read tools:** `RecordService` applied `removeAll()` on restrictions but never re-added `DeletedRestriction`, so `content_list`, `record_search`, `pages_search`, `content_search`, and `record_count` returned rows with `deleted=1`. Tools like `content_delete` and `record_delete_batch` worked, but the deleted rows were still visible afterwards. `WorkspaceContextService::applyRestriction()` now always adds `DeletedRestriction` (no-op for tables without soft-delete) alongside `WorkspaceRestriction`. `RecordService::findExistingUids()` and `RecordService::count()` now also apply restrictions.

### Changed
- **`*_move` / `*_copy` tools — explicit `targetPid` / `afterUid` parameters:** `content_move`, `content_copy`, `pages_copy`, `record_move_batch`, and the dynamic `<prefix>_move` / `<prefix>_move_batch` tools no longer take a sign-overloaded `target` parameter. They now take two named parameters and require exactly one:
  - `targetPid` (>= 0): destination page id, places the record at the top of that page
  - `afterUid` (> 0): sibling record uid, places after that sibling on the same page/column
  - Returns an `ErrorResult` when neither or both are provided. Shared resolution logic lives in `Tool/Helper/MoveTarget`.
- **`TcaSchemaService::getReadFields()`** now includes the table's `sortby` field (e.g. `tt_content.sorting`) so the `sorting` value is exposed in list/search responses and can be used as `orderBy`. It remains excluded from `getWritableFields()` because DataHandler is the source of truth — use `*_move` with `afterUid` to reorder.

## [0.9.0] - 2026-04-30

### Added
- **Backend user & group tools (admin-gated):**
  - `backend_user_list` — list `be_users` with `search` / `activeOnly` / `adminOnly` filters
  - `backend_user_get` — fetch a single backend user by uid
  - `backend_group_list` — list `be_groups` with optional title search
  - `backend_group_get` — fetch a single backend group by uid
  - All four restricted to admin backend users via the new `PermissionService::isAdmin()` helper. Sensitive `be_users` columns (`password`, `mfa`) are never selected; soft-deleted records are always excluded.
  - Added `Tool/Helper/RowField` for type-safe extraction of mixed DB-row values.
- **Workspace support (gated on `typo3/cms-workspaces`):**
  - New `WorkspaceContextService` consulted by `RecordService` so reads (`findByUid`, `findByPid`, `search`, `findFileReferences`, `findTranslations`) apply `WorkspaceRestriction` and `BackendUtility::workspaceOL()` for workspace-aware tables. Live workspace and tables without `versioningWS` behave unchanged.
  - `BackendUserBootstrap` now calls `BackendUserAuthentication::setWorkspace()` from the persisted `be_users.workspace_id` when the workspaces extension is loaded, so DataHandler operations write into the active workspace as drafts.
  - **New tools:** `workspace_list`, `workspace_get`, `workspace_switch`, `workspace_changes_list`, `workspace_publish`, `workspace_discard`, `workspace_stage_set` — registered via `WorkspaceToolRegistrar` only when `typo3/cms-workspaces` is installed.
  - `DataHandlerService::processCommand()` for raw cmdmap dispatch (used by publish/discard).
  - **Integration tests:** end-to-end coverage of the workspace lifecycle (switch → modify → overlay-verify → discard → publish → stage_set) added to `Tests/Integration/run-tests.mjs`. `typo3/cms-workspaces` is now installed by the integration test setup. Backend user/group tool coverage added alongside.

## [0.8.0] - 2026-04-27

### Added
- **Scheduler task tools:** `scheduler_task_list`, `scheduler_task_get`, `scheduler_task_update`, `scheduler_task_delete` — conditionally registered when `typo3/cms-scheduler` is installed
- **Redirect management tools:** `redirect_list`, `redirect_get`, `redirect_create`, `redirect_update`, `redirect_delete` — conditionally registered when `typo3/cms-redirects` is installed
- **Permission checking tools:** Pre-flight access verification for table read/write access, page-level permissions, and full permission summary
- **Batch tools for dynamic tables:** Batch delete, update, and move operations now available for dynamically registered extension tables

### Fixed
- Rate-limit `hit_count` increment failing with `Incorrect integer value` — removed redundant `expr()->literal()` wrapping on raw SQL expression
- UID existence validation added before processing in batch tools
- PHPUnit notices resolved by using `createStub()` instead of `createMock()` where no expectations were configured

## [0.7.1] - 2026-04-26

### Changed
- **Upgraded MCP SDK to v0.5.0** — removed `InitializedSession` and `InitializedSessionFactory` workarounds (SDK's `Session::readData()` bug is fixed upstream). `SessionFactoryInterface` replaced by `SessionManagerInterface`.

### Fixed
- Missing `uid`/`pid` columns in `tx_msmcpserver_discovered_table` and `tx_msmcpserver_rate_limit` — tables without TCA need explicit column definitions
- `SearchConditionParser` incorrectly tagged as `mcp.tool` causing runtime crash — excluded from auto-discovery in `Services.yaml`
- Added test to catch future Tool classes missing `#[McpTool]` attribute

## [0.7.0] - 2026-04-26

### Added
- **Extension auto-discovery:** Backend module UI to discover installed TYPO3 extensions with TCA tables, enable/disable them for MCP tool generation, and customize label/prefix — no code changes required. EXTCONF-configured tables remain always-on.
- **`record_count` tool:** Count records in any table without fetching them, with optional pid and search condition filtering
- **`file_search` tool:** Search files by name pattern and/or extension across storage via `sys_file` table
- **Rate limiting:** IP-based rate limiting on all OAuth endpoints with configurable per-endpoint limits and fixed-window counters. Returns 429 Too Many Requests with Retry-After header. Expired entries cleaned up via `mcp:cleanup`.
- Backend module fully translated (English, German, Czech) using `f:translate` ViewHelper
- Extension table management UI: discover, enable/disable, edit label/prefix
- `RecordService::count()` method for lightweight record counting

### Fixed
- **SSRF prevention:** `file_upload_from_url` now rejects URLs resolving to private/reserved IP ranges
- **DoS prevention:** File downloads now stream with size check instead of loading entirely into memory
- **PKCE hardening:** Code verifier validated for length (43-128 chars) and format per RFC 7636
- **Open redirect prevention:** Redirect URI re-validated in authorize POST against registered client URIs
- **Auth bypass prevention:** Soft-deleted backend users now rejected during token validation
- **Info disclosure prevention:** Error messages no longer leak backend user UIDs; generic "Authentication failed" returned
- **Security headers:** Added `Cache-Control: no-store` and `X-Content-Type-Options: nosniff` to OAuth and MCP responses

## [0.6.0] - 2026-04-25

### Added
- **Audit logging:** All tool and resource invocations are logged to TYPO3's `sys_log` table with backend user ID, tool name, execution time, and success/failure status. Visible in TYPO3 backend log module.
- **Batch operations:** `record_delete_batch`, `record_update_batch`, `record_move_batch` — process multiple records atomically in a single DataHandler cycle
- **New tools:** `file_copy`, `pages_search`, `content_search`
- **New prompts:**
  - `check_translation_status` — scan page subtree, report missing translations per language
  - `audit_content_structure` — find content in non-existent backend layout columns
  - `migrate_content` — move all content between pages with layout compatibility check
- `pages_search` and `content_search` accept plain text for LIKE matching or JSON for advanced conditions
- Shared `SearchConditionParser` extracted from `RecordSearchTool` for reuse

### Fixed
- Tool auto-discovery: SDK's `ArrayLoader` was falling back to method name `execute` instead of reading `#[McpTool]` attribute names. All tools now pass names explicitly.

## [0.5.0] - 2026-04-24

### Added
- **New tools:** `file_move`, `file_rename`, `directory_move`, `directory_rename` for file/directory management
- **Search sorting:** `record_search` now supports `orderBy` and `orderDirection` parameters
- **Operator support:** `record_search` supports `eq`, `neq`, `like`, `gt`, `gte`, `lt`, `lte`, `in`, `null`, `notNull` operators
- **OAuthClientController tests** — 14 unit tests for the backend module controller
- `pages_copy` now supports `includeSubpages` parameter for recursive page tree copy
- `content_copy` tool for duplicating content elements
- `file_reference_list` and `file_reference_remove` tools for managing file references
- Added `dg/bypass-finals` dev dependency for mocking TYPO3 final classes in tests

### Changed
- **Auto-discovery:** Tools, resources, and prompts are now auto-discovered via DI tags (`!tagged_iterator`) instead of hardcoded arrays in `McpServerFactory`. Adding a new tool no longer requires modifying the factory.
- **Centralized error handling:** Removed try/catch boilerplate from all 33 tool classes and 6 resource classes. Error handling is now centralized in `ErrorHandlingProxy`, which wraps instances at the container level and converts exceptions to `ToolCallException`/`ResourceReadException`.
- `LoggerInterface` removed from tool and resource constructors — logging is handled by the proxy
- `McpServerFactory` reduced from 147 lines to ~100 lines
- Net reduction of ~350 lines of identical error handling code

## [0.4.0] - 2026-04-23

### Added
- **MCP Resources** for read-only TYPO3 instance discovery:
  - `typo3://system/info` — TYPO3 version, PHP version, and environment context
  - `typo3://sites` — All configured sites with root pages, base URLs, and languages
  - `typo3://schema/tables` — List of all available TCA database tables
  - `typo3://user/me` — Current authenticated backend user information
  - `typo3://schema/tables/{tableName}` — Full TCA field schema for a specific table
  - `typo3://pages/{pageId}/backend-layout` — Backend layout for a page including available column positions (colPos) and grid structure
- **MCP Prompts** for guided multi-step workflows:
  - `translate_page_content` — Translate a page and all its content elements to a target language
  - `audit_page_seo` — Audit SEO metadata for a page and suggest fixes
  - `summarize_page` — Generate a content inventory and summary of a page
- **Cache tool:** `cache_clear` for flushing TYPO3 caches (all, pages, or specific groups)
- `file_upload` now supports plain text content in addition to base64-encoded content

### Changed
- Tool return values refactored from arrays to typed Result DTOs
- Result DTOs excluded from DI container registration

### Fixed
- Fixed link in readme

## [0.3.0] - 2026-04-20

### Added
- **Search tool:** `record_search` for searching records in any table by field values (LIKE match) with optional pid filtering
- `RecordService::search()` method for flexible record queries
- Unit tests for `InitializedSession`, `InitializedSessionFactory`, and `OAuthMiddleware` (26 new tests)
- `McpServerFactory::VERSION` constant as single source of truth for version string

### Fixed
- CORS headers missing on authenticated MCP responses — browser-based MCP clients now work correctly
- OAuth client `crdate` always showing 1970-01-01 — both `ClientRepository` and `OAuthClientController` now set `crdate`/`tstamp` on insert
- PHPUnit notices caused by using `createMock()` instead of `createStub()` where no expectations were configured
- `pages_update` ignoring `hidden`, `starttime`, `endtime`, and `fe_group` fields — enablecolumns are no longer treated as system fields
- Translated pages invisible to `pages_get`, `pages_list`, and other read operations — query restrictions now removed for backend-context queries
- `sys_language_uid` treated as system field — update tools can now modify the language field
- `record_translate` creating broken translations from records with `sys_language_uid = -1` — now validates that the source record is in the default language before localizing


## [0.2.0] - 2026-04-19

### Changed
- Page and content tools now load fields dynamically from TCA instead of static field lists, matching the dynamic tool pattern
- Create tools (`pages_create`, `content_create`) now accept a JSON `fields` parameter instead of explicit typed parameters, consistent with dynamic tools and update tools
- Translation field names (`sys_language_uid`, `l10n_parent`, `l18n_parent`) are resolved dynamically from TCA ctrl configuration
- Removed `final` modifier from all classes — this is a library meant to be extended by other TYPO3 extensions

### Fixed
- Fixed locallang translation files
- Fixed extension icon

## [0.1.0] - 2026-04-18

### Added
- MCP server endpoint at `/mcp` with Streamable HTTP transport
- **stdio transport** via `mcp:server` CLI command for local AI tools (Claude Desktop, Cursor)
- OAuth 2.1 authentication with PKCE (S256) for backend users
- Dynamic client registration (RFC 7591)
- Token revocation (RFC 7009)
- Protected resource metadata (RFC 9728)
- Authorization server metadata (`.well-known/oauth-authorization-server`)
- Configurable token lifetimes via extension settings
- CORS headers for cross-origin MCP clients
- Backend module for OAuth client management with token overview and revocation
- **Page tools:** `pages_list`, `pages_get`, `pages_create`, `pages_update`, `pages_delete`, `pages_tree`
- **Content tools:** `content_list`, `content_get`, `content_create`, `content_update`, `content_delete`
- **File tools:** `file_list`, `file_get_info`, `file_upload`, `file_upload_from_url`, `file_delete`, `directory_create`, `directory_delete`, `file_reference_add`
- **Schema tool:** `table_schema` for TCA field introspection
- **Translation tools:** `site_languages`, `record_translate`
- Dynamic CRUD tool registration for custom tables via `EXTCONF`
- News table pre-configured as dynamic tools (`news_list`, `news_get`, `news_create`, `news_update`, `news_delete`)
- `mcp:cleanup` CLI command for expired token and session garbage collection
- Pagination capped at 500 records per request
- 182 unit tests with PHPStan max-level static analysis
- GitHub Actions CI on PHP 8.3/8.4 with TYPO3 v13/v14 matrix
