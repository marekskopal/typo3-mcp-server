# Tools

Which tools a client sees depends on the installation: the tools for redirects, the Scheduler and workspaces need the respective TYPO3 extension, and [extension tables](ExtensionTables.md) have to be enabled first.

## General rules

**Results and errors.** A tool returns JSON. If it cannot do what was asked, for example because of a missing permission or an unknown field, the call fails with an error that names the reason. Reading a record that does not exist is not an error: the tool returns `{"found": false}`.

**Writing fields.** Tools that write take `fields` as a JSON object. Fields the user may not write are skipped and listed in `ignoredFields`. `table_schema` shows the fields of a table.

**Position.** New pages, content elements and other sortable records go to the end of the page. `position: "top"` puts them first, and `afterUid` after a given record. The move and copy tools take either `targetPid`, for the top of a page, or `afterUid`.

**Preview.** The delete tools for records and all batch tools accept `dryRun: true`. They then return the records that would be affected and change nothing.

**Paging.** Lists and searches return at most 500 records per call, and the total number of matches. Counting is slow in large tables; with `includeTotal: false` the tools for pages, content and records return `hasMore` instead. In a workspace they always return `hasMore`.

## Pages

| Tool | Description |
|------|-------------|
| `pages_list` | List the child pages of a page in page tree order. |
| `pages_get` | Get a page with all readable fields. |
| `pages_resolve_url` | Find the page behind a frontend URL. Returns its UID, site, language and route arguments. A path without a domain is looked up in every site. |
| `pages_create` | Create a page. `sysLanguageUid` sets the language. |
| `pages_update` | Change the fields of a page. |
| `pages_delete` | Delete a page. |
| `pages_copy` | Copy a page, with its subpages if `includeSubpages` is set. |
| `pages_move` | Move a page and its subpages. |
| `pages_tree` | Get the page tree up to a depth of 1 to 10 (default 3). |
| `pages_search` | Search pages by title or with [conditions](#search-conditions). |

## Content elements

| Tool | Description |
|------|-------------|
| `content_list` | List the content elements of a page in sorting order, optionally for one language. |
| `content_get` | Get a content element with all readable fields. FlexForm fields such as `pi_flexform` are returned as an object, `{"<sheet>": {"<field>": value}}`. |
| `content_create` | Create a content element. `sysLanguageUid` sets the language. |
| `content_update` | Change the fields of a content element. FlexForm fields take an object; only the fields it names are changed. |
| `content_delete` | Delete a content element. |
| `content_move` | Move a content element. |
| `content_copy` | Copy a content element. |
| `content_search` | Search content elements by header or with [conditions](#search-conditions). |

## Search-and-replace edits

`pages_update`, `content_update` and the update tools of extension tables can change part of a text. Pass a list of edits as the value of the field:

```json
{
  "bodytext": [
    {"search": "Helo", "replace": "Hello"},
    {"search": "2025", "replace": "2026", "replaceAll": true}
  ]
}
```

The edits run in order. Each search text has to match exactly, including case and HTML, and only once unless `replaceAll` is set. If one edit does not match, nothing is written.

## Files

| Tool | Description |
|------|-------------|
| `file_storage_list` | List the file storages and the user's file mounts. |
| `file_list` | List the files and folders in a folder. |
| `file_search` | Search files by name or extension. |
| `file_get_info` | Get the UID, name, size, MIME type and public URL of a file. |
| `file_upload` | Upload a file as text or Base64 data. |
| `file_upload_from_url` | Download a file of up to 100 MB from a URL into a storage. |
| `file_copy` | Copy a file to another folder. |
| `file_delete` | Delete a file. |
| `file_move` | Move a file to another folder. |
| `file_rename` | Rename a file. |
| `directory_create` | Create a folder. |
| `directory_delete` | Delete a folder. A folder with content needs `recursive: true`. |
| `directory_move` | Move a folder. |
| `directory_rename` | Rename a folder. |

All file tools accept `storageUid` (default `1`). Users who are not administrators work within their file mounts, as in the backend. For them, `file_list` on `/` returns the mounts.

`file_upload_from_url` refuses internal addresses. If the server uses a proxy (`http_proxy`, `https_proxy` or `ALL_PROXY`), the proxy resolves the host name and has to block internal addresses itself.

## File references

| Tool | Description |
|------|-------------|
| `file_reference_add` | Attach files to a field of a record. `metadata` sets values such as `alternative`, `title` or `crop`, for all files or per file. |
| `file_reference_list` | List the files attached to a field, with their metadata. |
| `file_reference_remove` | Detach files from a record. The files are not deleted. |

## Records in any table

| Tool | Description |
|------|-------------|
| `table_schema` | Get the fields of a table from TCA, with their types and options. |
| `record_search` | Search the records of a table with [conditions](#search-conditions) and sorting. |
| `record_count` | Count the records of a table. |
| `record_create` | Create a record, for example a `sys_category`. |
| `record_delete_batch` | Delete several records. |
| `record_update_batch` | Set the same values in several records. |
| `record_move_batch` | Move several records, keeping the given order. |

TYPO3 decides whether the user may read or write the table.

## Search conditions

`search` is either a text, which is looked up in the label field of the table (usually `title`), or a JSON object with conditions:

| Condition | Meaning |
|-----------|---------|
| `{"title": "hello"}` | contains `hello` |
| `{"title": {"eq": "Home"}}` | operator with a value |
| `{"uid": {"op": "gt", "value": "10"}}` | the same in the long form |
| `{"uid": [1, 2]}` | one of the values |
| `{"hidden": true}` | is `1` |
| `{"l10n_source": null}` | is `NULL` |

The operators are `eq`, `neq`, `like`, `gt`, `gte`, `lt`, `lte`, `in`, `null` and `notNull`. Several conditions are combined with AND. [Many-to-many fields](ExtensionTables.md#many-to-many-fields) cannot be searched.

## Translation

| Tool | Description |
|------|-------------|
| `site_languages` | List the languages of the site a page belongs to. |
| `record_translate` | Translate a record in connected mode. `fields` sets the translated values. |

`record_translate` also translates the inline records and file references of a record. A record without them can be created directly in the target language with `sysLanguageUid` and the field that points to the original (`l18n_parent` in `tt_content`, `l10n_parent` in most other tables).

## Workspaces

Require `typo3/cms-workspaces`. After `workspace_switch`, all tools work in the chosen workspace. The choice is stored for the user and also applies in the backend.

| Tool | Description |
|------|-------------|
| `workspace_list` | List the workspaces the user may work in. |
| `workspace_get` | Get a workspace with its stages and the user's access level. |
| `workspace_switch` | Switch to a workspace; `0` is the live workspace. |
| `workspace_changes_list` | List the changed records of the current workspace. |
| `workspace_publish` | Publish a changed record. |
| `workspace_discard` | Discard the changes of a record. |
| `workspace_stage_set` | Move a changed record to another stage. Members can send it to the next stage or back, owners and administrators to any stage. |

## TypoScript

For administrators only.

| Tool | Description |
|------|-------------|
| `typoscript_list` | List TypoScript records, without their source. |
| `typoscript_get` | Get a TypoScript record with its constants and setup. |
| `typoscript_create` | Create a TypoScript record. |
| `typoscript_update` | Change a TypoScript record. |
| `typoscript_delete` | Delete a TypoScript record. |
| `typoscript_rootline` | Show which sites, sets and TypoScript records apply to a page, in their order. |
| `typoscript_active` | Get the compiled TypoScript of a page. |

`clear` controls which inherited TypoScript a template discards: `0` nothing, `1` constants, `2` setup, `3` both.

`typoscript_active` corresponds to **Active TypoScript** in the backend. It returns the setup by default; `type` can be `setup`, `constants` or `both`, and `path` limits the result to one object path. At most 2000 entries are returned; a longer result is marked with `"truncated": true`. Conditions that depend on the HTTP request are evaluated without one.

## Redirects

Require `typo3/cms-redirects`.

| Tool | Description |
|------|-------------|
| `redirect_list` | List redirects, filtered by host, path, target or status. |
| `redirect_get` | Get a redirect. |
| `redirect_create` | Create a redirect from `sourceHost` and `sourcePath` to `target`. |
| `redirect_update` | Change a redirect. |
| `redirect_delete` | Delete a redirect. |

## Scheduler

Require `typo3/cms-scheduler`.

| Tool | Description |
|------|-------------|
| `scheduler_list` | List tasks, filtered by type, group or status. |
| `scheduler_get` | Get a task. |
| `scheduler_update` | Change the description, group or status of a task. |
| `scheduler_delete` | Delete a task. |

## Cache

| Tool | Description |
|------|-------------|
| `cache_clear` | Clear all caches, the page caches (default) or the cache of one page. |

## Permissions

| Tool | Description |
|------|-------------|
| `permission_check_table` | Check whether the user may read and write a table. |
| `permission_check_page` | Check what the user may do on a page. |
| `permission_check_summary` | Get an overview of the user's permissions, languages and mounts. |

## Backend users and groups

For administrators only. Passwords and MFA data are never returned.

| Tool | Description |
|------|-------------|
| `backend_user_list` | List backend users, optionally only active ones or administrators. |
| `backend_user_get` | Get a backend user with groups, mounts and TSconfig. |
| `backend_group_list` | List backend user groups. |
| `backend_group_get` | Get a backend user group with its permissions and mounts. |

## Backend log

For administrators only.

| Tool | Description |
|------|-------------|
| `log_list` | List the entries of the backend log, newest first. |

`log_list` accepts these filters:

| Filter | Description |
|--------|-------------|
| `userId` | UID of the backend user |
| `type` | `database`, `file`, `cache`, `extension`, `error`, `site`, `setting`, `login` or `logger` |
| `errorsOnly` | errors, and messages of the level `warning` or higher |
| `level`, `channel` | log level and channel |
| `tableName`, `recordUid` | the affected record |
| `since`, `until` | Unix timestamps |
| `search` | text in the message or its data |

## Resources

| URI | Content |
|-----|---------|
| `typo3://system/info` | TYPO3 and PHP version, operating system; for administrators also the application context and project path |
| `typo3://user/me` | the current user |
| `typo3://sites` | sites with their root page, base URL and languages |
| `typo3://schema/tables` | tables the user may read |
| `typo3://schema/tables/{tableName}` | fields of a table |
| `typo3://pages/{pageId}/backend-layout` | backend layout of a page with its columns |

## Prompts

Prompts are instructions for tasks with several steps.

| Prompt | Task |
|--------|------|
| `translate_page_content` | translate a page and its content into one or all languages |
| `audit_page_seo` | check the titles, descriptions and alternative texts of a page |
| `summarize_page` | summarize the content of a page and its translations |
| `check_translation_status` | find missing translations in a page tree |
| `audit_content_structure` | find content in columns that the backend layout does not have |
| `migrate_content` | move all content from one page to another |
