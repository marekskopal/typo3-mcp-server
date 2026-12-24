<?php

declare(strict_types=1);

namespace MarekSkopal\MsMcpServer\Tool\Pages;

use MarekSkopal\MsMcpServer\Service\RecordService;
use MarekSkopal\MsMcpServer\Service\TcaSchemaService;
use MarekSkopal\MsMcpServer\Tool\Result\PageTreeResult;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;

readonly class PageTreeTool
{
    private const int MAX_DEPTH = 10;

    private const int MAX_NODES = 500;

    public function __construct(private RecordService $recordService, private TcaSchemaService $tcaSchemaService,)
    {
    }

    #[McpTool(
        name: 'pages_tree',
        description: 'Get the page tree hierarchy starting from a given page ID. Returns nested structure with children. Use depth to control how deep to traverse (max 10).',
        annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false),
    )]
    public function execute(int $pid = 0, int $depth = 3): PageTreeResult
    {
        $depth = min(max($depth, 1), self::MAX_DEPTH);

        $translationConfig = $this->tcaSchemaService->getTranslationConfig('pages');
        $fields = $this->tcaSchemaService->getListFields('pages');

        $languageField = $translationConfig['languageField'];
        if ($languageField !== null && !in_array($languageField, $fields, true)) {
            $fields[] = $languageField;
        }

        $transOrigPointerField = $translationConfig['transOrigPointerField'];
        if ($transOrigPointerField !== null && !in_array($transOrigPointerField, $fields, true)) {
            $fields[] = $transOrigPointerField;
        }

        $children = $this->loadChildren($pid, $depth, $fields);
        $nodeCount = 0;
        $tree = $this->buildTree($pid, $depth, $nodeCount, $children);

        return new PageTreeResult($tree, $nodeCount);
    }

    /**
     * The pages below $pid by the page they are on, loaded with one query per level.
     *
     * @param list<string> $fields
     * @return array<int, list<array<string, mixed>>>
     */
    private function loadChildren(int $pid, int $depth, array $fields): array
    {
        $children = [];
        $parents = [$pid];

        while ($parents !== []) {
            $children += array_fill_keys($parents, []);
            // The pages come in the order buildTree() visits their parents, so those past the limit
            // would come after MAX_NODES others there too.
            foreach ($this->recordService->findByPids('pages', $parents, self::MAX_NODES, $fields) as $page) {
                /** @var int $parent */
                $parent = $page['pid'];
                $children[$parent][] = $page;
            }

            $parents = [];
            $nodeCount = 0;
            $this->collectUnloaded($pid, $depth, $nodeCount, $children, $parents);
        }

        return $children;
    }

    /**
     * Walks the pages known so far like buildTree() does and notes those whose subpages it will need.
     *
     * @param array<int, list<array<string, mixed>>> $children
     * @param list<int> $unloaded
     */
    private function collectUnloaded(int $pid, int $remainingDepth, int &$nodeCount, array $children, array &$unloaded): void
    {
        foreach ($children[$pid] as $page) {
            $nodeCount++;
            if ($nodeCount >= self::MAX_NODES) {
                return;
            }

            if ($remainingDepth <= 1) {
                continue;
            }

            /** @var int $uid */
            $uid = $page['uid'];
            if (isset($children[$uid])) {
                $this->collectUnloaded($uid, $remainingDepth - 1, $nodeCount, $children, $unloaded);
            } elseif (!in_array($uid, $unloaded, true)) {
                $unloaded[] = $uid;
            }
        }
    }

    /**
     * @param array<int, list<array<string, mixed>>> $children
     * @return list<array<string, mixed>>
     */
    private function buildTree(int $pid, int $remainingDepth, int &$nodeCount, array $children): array
    {
        if ($remainingDepth <= 0 || $nodeCount >= self::MAX_NODES) {
            return [];
        }

        $tree = [];
        foreach ($children[$pid] ?? [] as $page) {
            if ($nodeCount >= self::MAX_NODES) {
                break;
            }

            $nodeCount++;

            /** @var int $uid */
            $uid = $page['uid'];
            $page['children'] = $this->buildTree($uid, $remainingDepth - 1, $nodeCount, $children);
            $tree[] = $page;
        }

        return $tree;
    }
}
