# Development

## Setup

```bash
composer install

vendor/bin/phpunit
vendor/bin/phpstan analyse
vendor/bin/phpcs
```

`vendor/bin/phpcbf` fixes most code style errors.

`composer install` uses the latest supported TYPO3 version. To test with TYPO3 v13:

```bash
composer require --no-update typo3/cms-core:^13.4.42 && composer update
vendor/bin/phpstan analyse && vendor/bin/phpunit

git checkout composer.json && composer update
```

The integration tests in `Tests/Integration` run the tools against a TYPO3 installation with a database. GitHub Actions runs all checks on PHP 8.3 to 8.5 with TYPO3 v13 and v14.

## Architecture

A request to `/mcp` is handled by a PSR-15 middleware, which checks the token, initializes the backend user and passes the request to the [MCP PHP SDK](https://github.com/modelcontextprotocol/php-sdk). The command `mcp:server` does the same for a local connection. Records are written with TYPO3's DataHandler, and files with its file abstraction layer.

## Adding a tool

A tool is a class in `Classes/Tool/` with the `#[McpTool]` attribute. It is registered automatically.

```php
readonly class PageTitleGetTool
{
    public function __construct(private RecordService $recordService)
    {
    }

    #[McpTool(
        name: 'page_title_get',
        description: 'Get the title of a page.',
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

- Return an object from `Classes/Tool/Result/`.
- Throw a `ToolCallException` if the tool cannot do what was asked. Its message is shown to the client. Other exceptions are logged, and the client gets a general error message.
- Add a unit test in `Tests/Unit/Tool/`.

Read tools have to be added to `Classes/Logging/MutationClassifier.php` unless their class name ends like the existing ones, for example with `GetTool` or `ListTool`. Any other tool is logged as a write.
