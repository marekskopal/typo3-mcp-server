<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Service;

use Mcp\Exception\ToolCallException;

/**
 * Search-and-replace edits: on update, the value of a text field may be a list of
 * `{"search", "replace", "replaceAll"}` operations instead of the whole new text.
 *
 * Only columns that hold plain text are looked at. An array has no other meaning there, while it is
 * a normal value for an MM relation, a FlexForm or a JSON column. Every operation is applied in
 * memory first, so a search text that does not match leaves the record untouched.
 */
readonly class TextEditService
{
    /** Tool-description text for the update tools. */
    public const string HINT = ' To change part of a text field without resending it, pass a list of edits as its value:'
        . ' [{"search": "old", "replace": "new"}]. They run in order; each search text must match the stored value exactly'
        . ' and only once, unless "replaceAll": true is set.';

    private const array TEXT_TYPES = ['input', 'text', 'email', 'link', 'slug'];

    private const string EXAMPLE = '[{"search": "old", "replace": "new", "replaceAll": false}]';

    public function __construct(private RecordService $recordService, private TcaSchemaService $tcaSchemaService)
    {
    }

    /**
     * The fields with every list of edits replaced by the resulting text.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public function apply(string $table, int $uid, array $fields): array
    {
        $edits = $this->editedFields($table, $fields);
        if ($edits === []) {
            return $fields;
        }

        // An error message tells whether a text occurs in the field, so it has to be readable.
        foreach (array_keys($edits) as $field) {
            if (!$this->tcaSchemaService->isFieldAccessible($table, $field)) {
                throw new ToolCallException(
                    sprintf('Field "%s" cannot be edited by search and replace, because it is not readable.', $field),
                    1766600001,
                );
            }
        }

        // Core's overlay of a moved record reads the pid.
        $record = $this->recordService->findByUid($table, $uid, ['uid', 'pid', ...array_keys($edits)]);
        if ($record === null) {
            throw new ToolCallException(sprintf('Record %s:%d not found, nothing was changed.', $table, $uid), 1766600002);
        }

        foreach ($edits as $field => $operations) {
            $current = $record[$field] ?? '';
            $fields[$field] = $this->applyOperations($field, is_scalar($current) ? (string) $current : '', $operations);
        }

        return $fields;
    }

    /**
     * For writes without one stored text to edit: a new record, or a batch of records.
     *
     * @param array<string, mixed> $fields
     */
    public function refuse(string $table, array $fields): void
    {
        $field = array_key_first($this->editedFields($table, $fields));
        if ($field !== null) {
            throw new ToolCallException(
                sprintf(
                    'Field "%s" takes a text here. A list of search-and-replace edits works only when updating a single record.',
                    $field,
                ),
                1766600003,
            );
        }
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, array<mixed>>
     */
    private function editedFields(string $table, array $fields): array
    {
        $edits = [];
        foreach ($fields as $field => $value) {
            if (!is_array($value)) {
                continue;
            }

            $type = $this->tcaSchemaService->getFieldConfig($table, $field)['type'] ?? null;
            if (in_array($type, self::TEXT_TYPES, true)) {
                $edits[$field] = $value;
            } elseif ($type === 'json' && $this->looksLikeEdits($value)) {
                // DataHandler would store the list of edits in place of the data.
                throw new ToolCallException(
                    sprintf('Field "%s" holds JSON, which cannot be edited by search and replace. Pass its whole new value.', $field),
                    1766600007,
                );
            }
        }

        return $edits;
    }

    /** @param array<mixed> $value */
    private function looksLikeEdits(array $value): bool
    {
        $edits = array_filter(
            $value,
            static fn (mixed $entry): bool => is_array($entry) && isset($entry['search'], $entry['replace'])
                && array_diff(array_keys($entry), ['search', 'replace', 'replaceAll']) === [],
        );

        return $value !== [] && array_is_list($value) && count($edits) === count($value);
    }

    /** @param array<mixed> $operations */
    private function applyOperations(string $field, string $text, array $operations): string
    {
        if ($operations === [] || !array_is_list($operations)) {
            throw $this->invalid($field, 'expected a text or a non-empty list of edits');
        }

        foreach ($operations as $index => $operation) {
            $text = $this->applyOperation($field, $index + 1, $text, $operation);
        }

        return $text;
    }

    private function applyOperation(string $field, int $number, string $text, mixed $operation): string
    {
        if (!is_array($operation)) {
            throw $this->invalid($field, sprintf('edit %d is not an object', $number));
        }

        $unknown = array_diff(array_keys($operation), ['search', 'replace', 'replaceAll']);
        if ($unknown !== []) {
            throw $this->invalid($field, sprintf('edit %d has an unknown key "%s"', $number, reset($unknown)));
        }

        $search = $operation['search'] ?? null;
        $replace = $operation['replace'] ?? null;
        $replaceAll = $operation['replaceAll'] ?? false;
        if (!is_string($search) || $search === '') {
            throw $this->invalid($field, sprintf('edit %d needs a non-empty text in "search"', $number));
        }
        if (!is_string($replace)) {
            throw $this->invalid($field, sprintf('edit %d needs a text in "replace" (empty to remove the match)', $number));
        }
        if (!is_bool($replaceAll)) {
            throw $this->invalid($field, sprintf('"replaceAll" of edit %d must be true or false', $number));
        }

        $position = strpos($text, $search);
        if ($position === false) {
            throw new ToolCallException(
                sprintf(
                    'Field "%s": the search text of edit %d was not found, nothing was changed. It must match the stored value'
                    . ' exactly, including case, HTML, whitespace and line breaks%s. Read the record to see the current value.',
                    $field,
                    $number,
                    $number > 1 ? ', after the edits before it' : '',
                ),
                1766600005,
            );
        }

        if ($replaceAll) {
            return str_replace($search, $replace, $text);
        }

        // From the next byte on, so that overlapping matches count as ambiguous too.
        if (strpos($text, $search, $position + 1) !== false) {
            throw new ToolCallException(
                sprintf(
                    'Field "%s": the search text of edit %d matches more than once, nothing was changed.'
                    . ' Add surrounding text to make it unique, or set "replaceAll": true.',
                    $field,
                    $number,
                ),
                1766600006,
            );
        }

        return substr_replace($text, $replace, $position, strlen($search));
    }

    private function invalid(string $field, string $detail): ToolCallException
    {
        return new ToolCallException(
            sprintf('Invalid value for field "%s": %s. Edits look like %s. Nothing was changed.', $field, $detail, self::EXAMPLE),
            1766600004,
        );
    }
}
