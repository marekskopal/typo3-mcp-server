# Extension tables

The extension can generate tools for the tables of other extensions. No such table is available by default; an administrator has to enable each one.

After a change, restart the connected clients so that they load the new tools.

## Enabling a table in the backend

1. Open the module **MCP Server** and choose **Manage Extension Tables**.
2. Click **Discover Extension Tables**. The extension reads the TCA of the installed extensions.
3. Enable the tables you need, and adjust their label and prefix if necessary.

## Registering a table in code

Add the table to the `ext_localconf.php` of your site package:

```php
$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['ms_mcp_server']['tables']['tx_news_domain_model_news'] = [
    'label' => 'News',
    'prefix' => 'news',
];
```

The fields are taken from TCA. You can limit them:

```php
$GLOBALS['TYPO3_CONF_VARS']['EXTCONF']['ms_mcp_server']['tables']['tx_news_domain_model_news'] = [
    'label' => 'News',
    'prefix' => 'news',
    'listFields' => ['uid', 'pid', 'title', 'datetime'],
    'readFields' => ['title', 'datetime', 'bodytext'],
    'writableFields' => ['title', 'datetime', 'bodytext'],
];
```

`listFields` are returned by the list tool, `readFields` by the get tool, and `writableFields` are accepted by the create and update tools.

Entries in `EXTCONF` do not go through the checks of the backend module, so register only tables you know.

## Generated tools

Each table gets nine tools. For the prefix `news`:

| Tool | Description |
|------|-------------|
| `news_list` | List the records of a page |
| `news_get` | Get a record, with the UIDs of its inline child records |
| `news_create` | Create a record |
| `news_update` | Change a record |
| `news_delete` | Delete a record |
| `news_move` | Move a record |
| `news_delete_batch` | Delete several records |
| `news_update_batch` | Set the same values in several records |
| `news_move_batch` | Move several records, keeping the given order |

They work like the tools for [content elements](Tools.md#content-elements).

## Many-to-many fields

A `select` or `group` field with an `MM` table is read and written as a list of UIDs. This applies to the generated tools and to `record_search`, `record_create` and `record_update_batch`.

- **Reading:** the field contains the related UIDs in their sorting order, for example `"groups": [20, 21]`. The list tool returns the field only if it is named in `selectFields`.
- **Writing:** pass a list (`[20, 21]`) or a string (`"20,21"`). An empty value removes all relations.
- **Several tables:** a `group` field that allows more than one table uses strings such as `"tt_content_12"`.
- **Searching:** these fields cannot be used as search conditions, because the column itself holds only the number of relations.

Fields without an `MM` table keep the value stored in the database. Inline (IRRE) fields are read-only: the get tool returns the UIDs of the child records.
