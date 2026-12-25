<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tool\Result;

use JsonSerializable;

/**
 * One workspace's metadata plus the caller's access level. The record's own fields stay at the top
 * level with `access` appended, which is the shape `workspace_get` has always returned.
 */
readonly class WorkspaceResult implements JsonSerializable
{
    /**
     * @param array<string, mixed> $record
     * @param list<array{uid: int, title: string}>|null $stages in the order of the workflow; null for the live workspace
     */
    public function __construct(public array $record, public string $access, public ?array $stages = null)
    {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $result = [...$this->record, 'access' => $this->access];
        if ($this->stages !== null) {
            $result['stages'] = $this->stages;
        }

        return $result;
    }
}
