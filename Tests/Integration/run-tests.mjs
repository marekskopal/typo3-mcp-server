#!/usr/bin/env node

/**
 * TYPO3 MCP Server Integration Tests
 *
 * Connects to the TYPO3 MCP server via stdio transport and tests every registered tool.
 * Test data is created and cleaned up dynamically through MCP tool calls.
 *
 * Usage:
 *   TYPO3_PATH=/tmp/typo3-project node run-tests.mjs
 */

import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { StdioClientTransport } from '@modelcontextprotocol/sdk/client/stdio.js';

const TYPO3_PATH = process.env.TYPO3_PATH || '/tmp/typo3-project';
const TOOL_TIMEOUT_MS = 30_000;

// --- Terminal output helpers ---

const isCI = !!process.env.CI;
const c = {
    green: '\x1b[32m',
    red: '\x1b[31m',
    yellow: '\x1b[33m',
    cyan: '\x1b[36m',
    bold: '\x1b[1m',
    reset: '\x1b[0m',
};

function log(msg) { console.log(msg); }
function pass(tool) { log(`  ${c.green}\u2713${c.reset} ${tool}`); }
function fail(tool, err) { log(`  ${c.red}\u2717${c.reset} ${tool}: ${err}`); }
function skip(tool, reason) { log(`  ${c.yellow}\u25CB${c.reset} ${tool}: ${reason}`); }
function section(title) { log(`\n${c.bold}--- ${title} ---${c.reset}`); }

// --- Test runner ---

class IntegrationTestRunner {
    constructor(user = 'admin') {
        this.user = user;
        this.client = null;
        this.transport = null;
        this.passed = [];
        this.failed = [];
        this.skipped = [];
        this.availableTools = new Set();
    }

    // ---- MCP connection ----

    async connect() {
        log('Connecting to MCP server via stdio...');
        log(`  command: php vendor/bin/typo3 mcp:server --user ${this.user}`);
        log(`  cwd:     ${TYPO3_PATH}`);

        this.transport = new StdioClientTransport({
            command: 'php',
            args: [
                '-d', 'display_errors=stderr',
                '-d', 'log_errors=1',
                '-d', 'memory_limit=512M',
                'vendor/bin/typo3', 'mcp:server', '--user', this.user,
            ],
            cwd: TYPO3_PATH,
        });

        this.client = new Client(
            { name: 'typo3-mcp-integration-test', version: '1.0.0' },
            { capabilities: {} },
        );

        await this.client.connect(this.transport);
        log(`${c.green}Connected.${c.reset}`);
    }

    async disconnect() {
        try {
            await this.client?.close();
        } catch { /* ignore close errors */ }
    }

    // ---- Tool helpers ----

    /** Call a tool and return the parsed JSON result. Throws on error. */
    async callTool(name, args = {}) {
        const result = await Promise.race([
            this.client.callTool({ name, arguments: args }),
            new Promise((_, reject) =>
                setTimeout(() => reject(new Error(`Timeout after ${TOOL_TIMEOUT_MS / 1000}s`)), TOOL_TIMEOUT_MS),
            ),
        ]);

        if (result.isError) {
            const text = result.content?.[0]?.text || 'Unknown error';
            throw new Error(text);
        }

        const text = result.content?.[0]?.text ?? '';
        try {
            return JSON.parse(text);
        } catch {
            return { _raw: text };
        }
    }

    /** Read a resource and return its parsed JSON. Throws on error. */
    async readResource(uri) {
        const result = await this.client.readResource({ uri });
        return JSON.parse(result.contents[0].text);
    }

    /** The message of the error `action` throws with the uid replaced, or null when it succeeds. */
    async refusalOf(action, uid) {
        try {
            await action();
            return null;
        } catch (e) {
            return e.message.replaceAll(String(uid), 'UID');
        }
    }

    /** Call a tool, record pass/fail, return result or null. */
    async testTool(name, args = {}) {
        if (!this.availableTools.has(name)) {
            this.skipped.push({ tool: name, reason: 'not registered' });
            skip(name, 'not registered');
            return null;
        }

        try {
            const result = await this.callTool(name, args);
            this.passed.push({ tool: name });
            pass(name);
            return result;
        } catch (e) {
            this.failed.push({ tool: name, error: e.message });
            fail(name, e.message);
            return null;
        }
    }

    /** Call a tool silently (for setup/teardown). Returns result or null. */
    async callToolSafe(name, args = {}) {
        try {
            return await this.callTool(name, args);
        } catch {
            return null;
        }
    }

    // ---- Test phases ----

    async discoverCapabilities() {
        section('Discovery');

        const { tools } = await this.client.listTools();
        for (const t of tools) this.availableTools.add(t.name);
        log(`  Tools: ${tools.length}`);

        const unannotated = tools.filter((t) => typeof t.annotations?.readOnlyHint !== 'boolean').map((t) => t.name);
        this.check('tools/list: every tool states readOnlyHint', unannotated.length === 0, `missing on ${unannotated.join(', ')}`);

        try {
            const r = await this.client.listResources();
            log(`  Resources: ${r.resources?.length ?? 0}`);
        } catch { /* optional */ }

        try {
            const rt = await this.client.listResourceTemplates();
            log(`  Resource templates: ${rt.resourceTemplates?.length ?? 0}`);
        } catch { /* optional */ }

        try {
            const p = await this.client.listPrompts();
            log(`  Prompts: ${p.prompts?.length ?? 0}`);
        } catch { /* optional */ }

        return tools;
    }

    async testSchemaAndPermissions() {
        section('Schema & Permissions');
        await this.testTool('table_schema', { tableName: 'pages' });
        await this.testTool('table_schema', { tableName: 'tt_content' });
        await this.testTool('permission_check_table', { tableName: 'pages' });
        await this.testTool('permission_check_page', { pageId: 1 });
        const summary = await this.testTool('permission_check_summary', {});
        // #41: an admin's empty group grants used to come back as empty lists, which read as "no access".
        if (summary?.isAdmin) {
            this.check('permission_check_summary: admin gets "*" for tables and languages',
                JSON.stringify(summary.tablesSelect) === '["*"]' && JSON.stringify(summary.tablesModify) === '["*"]'
                    && JSON.stringify(summary.allowedLanguages) === '["*"]',
                `got ${JSON.stringify(summary)}`);
        }
    }

    async testPageOperations() {
        section('Page Operations');

        // Create
        const page = await this.testTool('pages_create', {
            pid: 1,
            fields: JSON.stringify({ title: 'Integration Test Page', doktype: 1 }),
        });
        const pageUid = page?.uid;

        const child = await this.testTool('pages_create', {
            pid: pageUid ?? 1,
            fields: JSON.stringify({ title: 'Child Test Page', doktype: 1 }),
        });
        const childUid = child?.uid;

        // Read
        await this.testTool('pages_get', { uid: pageUid ?? 1 });
        await this.testTool('pages_list', { pid: 1 });
        await this.testTool('pages_search', { search: 'Integration Test' });
        await this.testTool('pages_tree', { pid: 0, depth: 2 });

        // Update
        if (pageUid) {
            await this.testTool('pages_update', {
                uid: pageUid,
                fields: JSON.stringify({ title: 'Updated Integration Test Page' }),
            });
        }

        // Copy & Move
        if (childUid && pageUid) {
            const copied = await this.testTool('pages_copy', { uid: childUid, targetPid: pageUid });
            const copiedUid = copied?.newUid ?? copied?.uid;
            if (copiedUid) {
                // Title, slug and hidden together on a page copied moments before: a copy is created
                // hidden with a "(copy N)" title and a "-N" slug, so this is the natural next call —
                // and the slug change fires EXT:redirects' DataHandler hook after the row was written.
                // Over HTTP that hook needs the backend user's session (see BackendUserBootstrap).
                const renamed = { title: 'Výsledky 2025/2026', slug: '/o-lize/vysledky-2025/2026', hidden: 0 };
                const updated = await this.testTool('pages_update', { uid: copiedUid, fields: JSON.stringify(renamed) });
                this.check('pages_update: title+slug+hidden on a fresh copy reports all three as updated',
                    JSON.stringify(updated?.updated) === JSON.stringify(['title', 'slug', 'hidden']), `got ${JSON.stringify(updated)}`);
                const reread = await this.callToolSafe('pages_get', { uid: copiedUid });
                this.check('pages_update: title+slug+hidden on a fresh copy are stored',
                    reread?.title === renamed.title && reread?.slug === renamed.slug && Number(reread?.hidden) === 0,
                    `got ${JSON.stringify({ title: reread?.title, slug: reread?.slug, hidden: reread?.hidden })}`);

                await this.testTool('pages_move', { uid: copiedUid, afterUid: childUid });
                // Clean up copy
                await this.callToolSafe('pages_delete', { uid: copiedUid });
            }
        }

        return { pageUid, childUid };
    }

    async testContentOperations(pageUid) {
        section('Content Operations');
        const pid = pageUid ?? 1;

        // Create
        const content = await this.testTool('content_create', {
            pid,
            fields: JSON.stringify({ CType: 'text', header: 'Integration Test Content', bodytext: 'Hello from integration tests.' }),
        });
        const contentUid = content?.uid;

        // Read
        await this.testTool('content_get', { uid: contentUid ?? 1 });
        await this.testTool('content_list', { pid });
        await this.testTool('content_search', { pageId: pid, search: 'Integration' });

        // Update
        if (contentUid) {
            await this.testTool('content_update', {
                uid: contentUid,
                fields: JSON.stringify({ header: 'Updated Integration Content' }),
            });
        }

        // Copy & Move
        if (contentUid) {
            const copied = await this.testTool('content_copy', { uid: contentUid, targetPid: pid });
            const copiedUid = copied?.newUid ?? copied?.uid;
            if (copiedUid) {
                await this.testTool('content_move', { uid: copiedUid, targetPid: pid });
                // Clean up copy
                await this.callToolSafe('content_delete', { uid: copiedUid });
            }
        }

        await this.testCreatePositions(pid);

        return { contentUid };
    }

    /**
     * #38: create tools append by default, honour position "top" and afterUid, and content_list
     * returns the page-module order (TCA sortby), not uid order.
     */
    async testCreatePositions(pid) {
        const tool = 'content_create (position) + content_list (sorting)';
        const create = async (header, extra = {}) => (await this.callToolSafe('content_create', {
            pid,
            fields: JSON.stringify({ CType: 'text', header }),
            ...extra,
        }))?.uid;

        const a = await create('Position A');
        const b = await create('Position B');
        const c = await create('Position C', { position: 'top' });
        const d = a ? await create('Position D', { afterUid: a }) : undefined;
        const created = [a, b, c, d];

        if (created.some((uid) => !uid)) {
            this.failed.push({ tool, error: `could not create the records: ${JSON.stringify(created)}` });
            fail(tool, 'could not create the records');
        } else {
            const list = await this.callToolSafe('content_list', { pid, limit: 500 });
            const order = (list?.records ?? []).map((r) => Number(r.uid)).filter((uid) => created.includes(uid));
            const expected = [c, a, d, b];
            if (JSON.stringify(order) === JSON.stringify(expected)) {
                this.passed.push({ tool });
                pass(`${tool}: top, appended and afterUid records listed in page order`);
            } else {
                const why = `expected ${JSON.stringify(expected)} (C, A, D, B), got ${JSON.stringify(order)}`;
                this.failed.push({ tool, error: why });
                fail(tool, why);
            }
        }

        for (const uid of created.filter(Boolean)) {
            await this.callToolSafe('content_delete', { uid });
        }
    }

    async testSearchOperations(pageUid) {
        section('Search Operations');
        await this.testTool('record_search', {
            tableName: 'pages',
            search: JSON.stringify({ title: { like: 'Integration' } }),
        });
        await this.testTool('record_count', { tableName: 'pages' });

        // A LIKE condition on a text column must match the substring — and nothing else. The
        // operator-keyed shorthand used to degrade into LIKE '%%' and return every page whose
        // TSconfig was non-NULL (asl-brno, 2026-09-07).
        if (pageUid) {
            const marker = 'mcpIntegrationTsMarker';
            await this.callToolSafe('pages_update', { uid: pageUid, fields: JSON.stringify({ TSconfig: `${marker}.enabled = 1` }) });
            await this.callToolSafe('pages_update', { uid: 1, fields: JSON.stringify({ TSconfig: 'TCEMAIN.clearCacheCmd = all' }) });

            const hit = await this.testTool('record_search', {
                tableName: 'pages', search: JSON.stringify({ TSconfig: { like: marker } }), limit: 100,
            });
            this.check('record_search: like on TSconfig returns only pages containing the term',
                hit?.total === 1 && hit?.records?.length === 1 && hit.records[0].uid === pageUid
                    && String(hit.records[0].TSconfig).includes(marker),
                `got total=${hit?.total} uids=${JSON.stringify(hit?.records?.map(r => r.uid))}`);

            const miss = await this.testTool('record_search', {
                tableName: 'pages', search: JSON.stringify({ TSconfig: { like: 'zzz-no-page-has-this' } }), limit: 100,
            });
            this.check('record_search: like on TSconfig with no match returns total 0',
                miss?.total === 0 && miss?.records?.length === 0, `got total=${miss?.total}`);

            const count = await this.testTool('record_count', {
                tableName: 'pages', search: JSON.stringify({ TSconfig: { like: 'zzz-no-page-has-this' } }),
            });
            this.check('record_count: like on TSconfig with no match counts 0', count?.count === 0, `got ${JSON.stringify(count)}`);

            try {
                await this.callTool('record_search', { tableName: 'pages', search: JSON.stringify({ TSconfig: { contains: marker } }) });
                this.check('record_search: unrecognised condition shape is rejected', false, 'no error was raised');
            } catch (e) {
                this.check('record_search: unrecognised condition shape is rejected',
                    /unrecognised shape/.test(e.message), e.message);
            }

            await this.callToolSafe('pages_update', { uid: 1, fields: JSON.stringify({ TSconfig: '' }) });
        }

        // Plain text searches the table's label field, as pages_search / content_search do.
        // The total is optional, and skipping the count must not change which records come back.
        for (const [tool, args] of [
            ['pages_search', { search: '{"uid":{"gt":"0"}}' }],
            ['record_search', { tableName: 'pages', search: '' }],
            ['pages_list', { pid: 0 }],
        ]) {
            const all = await this.callToolSafe(tool, { ...args, limit: 500 });
            const full = await this.callToolSafe(tool, { ...args, limit: 1 });
            const untotalled = await this.callToolSafe(tool, { ...args, limit: 1, includeTotal: false });
            this.check(`${tool}: total is the same whether counted or known from the page`,
                all?.total === all?.records?.length && full?.total === all?.total, `got ${all?.total} and ${full?.total}`);
            this.check(`${tool}: includeTotal=false returns hasMore instead of total`,
                untotalled && !('total' in untotalled) && untotalled.hasMore === all?.total > 1
                    && JSON.stringify(untotalled.records) === JSON.stringify(full?.records),
                `got ${JSON.stringify(untotalled)}`);
        }

        const plain = await this.testTool('record_search', { tableName: 'pages', search: 'Integration Test' });
        this.check('record_search: plain-text term matches the label field',
            (plain?.total ?? 0) >= 1 && plain.records.every(r => String(r.title).includes('Integration Test')),
            `got ${JSON.stringify(plain?.records?.map(r => r.title))}`);
        // LIKE reads a backslash as its escape character, so a namespace never matched.
        const namespaced = await this.callToolSafe('content_create', {
            pid: pageUid ?? 1, fields: JSON.stringify({ header: 'Vendor\\Package\\Thing', CType: 'text' }),
        });
        const found = await this.callToolSafe('content_search', { search: 'Vendor\\Package' });
        this.check('content_search: a term with a backslash matches', found?.records?.map(r => r.uid).join() === String(namespaced?.uid),
            `expected ${namespaced?.uid}, got ${JSON.stringify(found)?.slice(0, 200)}`);
        await this.callToolSafe('content_delete', { uid: namespaced?.uid });
        // Equal values have no order of their own; paging must neither skip nor repeat a record.
        const ties = [];
        for (let i = 0; i < 7; i++) {
            const args = { pid: pageUid ?? 1, fields: JSON.stringify({ header: 'Paging Tie', CType: 'text' }) };
            ties.push((await this.callToolSafe('content_create', args))?.uid);
        }
        const paged = [];
        for (let offset = 0; offset < 8; offset += 2) {
            const page = await this.callToolSafe('content_search', {
                search: 'Paging Tie', orderBy: 'header', orderDirection: 'DESC', limit: 2, offset,
            });
            paged.push(...(page?.records ?? []).map(r => r.uid));
        }
        const newestFirst = [...ties].sort((x, y) => y - x);
        this.check('content_search: paging over equal values returns every record once, by uid',
            paged.join() === newestFirst.join(), `expected ${newestFirst}, got ${paged}`);
        await this.callToolSafe('record_delete_batch', { tableName: 'tt_content', uids: ties.join() });

        await this.testTool('pages_search', { search: 'Root' });
        await this.testTool('content_search', { pageId: pageUid ?? 1, search: 'Integration' });
    }

    async testFileOperations() {
        section('File Operations');

        // Storage discovery. An admin is not mount-confined, so every path from '/' down is valid.
        const storages = await this.testTool('file_storage_list', {});
        this.check(
            'file_storage_list reports full access for an admin',
            (storages?.storages ?? []).some(s => s.uid === 1 && s.fullAccess === true),
            `storage 1 not reported with fullAccess: ${JSON.stringify(storages?.storages)}`,
        );

        // List root
        await this.testTool('file_list', { directoryPath: '/' });

        // Planted for the editor's filemount checks: one file inside the editor's mount and one
        // outside it, both indexed in sys_file. The editor must see the first and never the second.
        // Deleted first so repeated runs don't accumulate RENAME-suffixed copies.
        for (const [directoryPath, fileName] of [['/user_upload', 'reachable.txt'], ['/outside-mount', 'unreachable.txt']]) {
            await this.callToolSafe('file_delete', { fileIdentifier: `${directoryPath}/${fileName}` });
            await this.testTool('file_upload', {
                fileName,
                content: `planted in ${directoryPath}`,
                directoryPath,
            });
        }

        // Directory create
        await this.testTool('directory_create', { directoryName: 'mcp-int-test' });

        // Upload
        const base64 = Buffer.from('Integration test file content').toString('base64');
        await this.testTool('file_upload', {
            fileName: 'test-file.txt',
            base64Content: base64,
            directoryPath: '/mcp-int-test',
        });

        // Upload from URL
        await this.testTool('file_upload_from_url', {
            url: 'https://raw.githubusercontent.com/typo3/typo3/main/LICENSE.txt',
            directoryPath: '/mcp-int-test',
            fileName: 'from-url.txt',
        });
        await this.callToolSafe('file_delete', { fileIdentifier: '/mcp-int-test/from-url.txt' });

        // File info & search
        await this.testTool('file_get_info', { fileIdentifier: '/mcp-int-test/test-file.txt' });
        await this.testTool('file_search', { namePattern: 'test-file' });
        const first = (await this.callToolSafe('file_list', { directoryPath: '/', limit: 1 }));
        const negative = (await this.callToolSafe('file_list', { directoryPath: '/', limit: 1, offset: -1 }));
        this.check('file_list: a negative offset starts at the beginning',
            first?.directories?.length === 1 && negative?.directories?.[0]?.identifier === first.directories[0].identifier,
            `got ${JSON.stringify(negative?.directories)}`);
        const negativeSearch = await this.callToolSafe('file_search', { namePattern: 'test-file', offset: -1 });
        this.check('file_search: a negative offset starts at the beginning', negativeSearch?.files?.length > 0, `got ${JSON.stringify(negativeSearch)}`);

        // Copy (to a subdirectory so name doesn't conflict)
        await this.testTool('directory_create', { directoryName: 'sub', parentPath: '/mcp-int-test' });
        await this.testTool('file_copy', {
            fileIdentifier: '/mcp-int-test/test-file.txt',
            targetDirectory: '/mcp-int-test/sub',
        });

        // Rename the copy
        await this.testTool('file_rename', {
            fileIdentifier: '/mcp-int-test/sub/test-file.txt',
            newName: 'renamed.txt',
        });

        // Move the renamed file back
        await this.testTool('file_move', {
            fileIdentifier: '/mcp-int-test/sub/renamed.txt',
            targetDirectory: '/mcp-int-test',
        });

        // Delete files
        await this.testTool('file_delete', { fileIdentifier: '/mcp-int-test/renamed.txt' });
        await this.testTool('file_delete', { fileIdentifier: '/mcp-int-test/test-file.txt' });

        // Directory rename
        await this.testTool('directory_rename', { directoryIdentifier: '/mcp-int-test/sub', newName: 'renamed-sub' });
        await this.testTool('directory_delete', { directoryIdentifier: '/mcp-int-test/renamed-sub' });

        // Directory move
        await this.testTool('directory_create', { directoryName: 'move-src' });
        await this.testTool('directory_move', {
            directoryIdentifier: '/move-src',
            targetDirectory: '/mcp-int-test',
        });

        // Clean up
        await this.testTool('directory_delete', { directoryIdentifier: '/mcp-int-test', recursive: true });
    }

    async testFileReferences(contentUid) {
        section('File Reference Operations');

        if (!contentUid) {
            for (const t of ['file_reference_add', 'file_reference_list', 'file_reference_remove']) {
                skip(t, 'no content record available');
                this.skipped.push({ tool: t, reason: 'no content record' });
            }
            return;
        }

        // Upload the files for referencing: an image for tt_content.image, and a text file it must refuse.
        // A 1x1 PNG, because the upload's consistency check compares the content with the extension.
        const png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==';
        await this.callToolSafe('directory_create', { directoryName: 'mcp-ref-test' });
        await this.callToolSafe('file_upload', { fileName: 'ref-file.png', base64Content: png, directoryPath: '/mcp-ref-test' });
        await this.callToolSafe('file_upload', {
            fileName: 'ref-file.txt',
            base64Content: Buffer.from('File for reference test').toString('base64'),
            directoryPath: '/mcp-ref-test',
        });

        const findFileUid = async (name) => {
            try {
                const search = await this.callTool('record_search', {
                    tableName: 'sys_file',
                    search: JSON.stringify({ name: { eq: name } }),
                    limit: 1,
                });
                return search?.records?.[0]?.uid ?? null;
            } catch {
                return null; // sys_file might not be searchable
            }
        };
        const fileUid = await findFileUid('ref-file.png');
        const textFileUid = await findFileUid('ref-file.txt');

        if (!fileUid) {
            for (const t of ['file_reference_add', 'file_reference_list', 'file_reference_remove']) {
                skip(t, 'could not resolve sys_file UID');
                this.skipped.push({ tool: t, reason: 'sys_file UID not found' });
            }
        } else {
            // #39: the reference's own values are written with it, no update per reference afterwards.
            const added = await this.testTool('file_reference_add', {
                table: 'tt_content',
                uid: contentUid,
                fileUids: '',
                fieldName: 'image',
                metadata: JSON.stringify([{ uid: fileUid, alternative: 'MCP alt text', title: 'MCP title' }]),
            });

            // #51: a second, separate call. Its reference has to come after the first one, and both have to be
            // stored on the content element's page — they used to land on pid 0 with sorting_foreign 1 each,
            // because the NEW ids ("NEW_ref_…") fell out of DataHandler's remap stack and with them the
            // sorting and the parent's count, which core writes in the same step.
            const second = await this.testTool('file_reference_add', {
                table: 'tt_content',
                uid: contentUid,
                fileUids: String(fileUid),
                fieldName: 'image',
            });

            const listed = await this.testTool('file_reference_list', {
                table: 'tt_content',
                uid: contentUid,
                fieldName: 'image',
            });

            const tool = 'file_reference_add (metadata)';
            const reference = (listed?.references ?? []).find((r) => Number(r.uid) === added?.referenceUids?.[0]);
            if (reference?.alternative === 'MCP alt text' && reference?.title === 'MCP title') {
                this.passed.push({ tool });
                pass(`${tool}: alternative and title set with the reference`);
            } else {
                const why = reference
                    ? `alternative="${reference.alternative}" title="${reference.title}"`
                    : 'created reference not found in file_reference_list';
                this.failed.push({ tool, error: why });
                fail(tool, why);
            }

            const refUids = [added?.referenceUids?.[0], second?.referenceUids?.[0]].filter(Boolean).map(Number);
            const sorting = refUids.map((refUid) => {
                const ref = (listed?.references ?? []).find((r) => Number(r.uid) === refUid);
                return ref ? Number(ref.sorting_foreign) : null;
            });
            this.check(
                'file_reference_add (sorting across calls)',
                refUids.length === 2 && sorting[0] === 1 && sorting[1] === 2,
                `expected sorting_foreign 1, 2 for references ${refUids.join(', ')}, got ${sorting.join(', ')}`,
            );

            const parent = await this.callToolSafe('content_get', { uid: contentUid });
            const stored = await this.callToolSafe('record_search', {
                tableName: 'sys_file_reference',
                search: JSON.stringify({ uid: refUids }),
            });
            const pids = (stored?.records ?? []).map((r) => Number(r.pid));
            this.check(
                'file_reference_add (stored on the parent\'s page)',
                parent?.pid !== undefined && pids.length === 2 && pids.every((pid) => pid === Number(parent.pid)),
                `expected pid ${parent?.pid} for references ${refUids.join(', ')}, got ${pids.join(', ')}`,
            );

            // #51: DataHandler discards a reference whose file type the field does not allow, without an error
            // of its own. Before the fix the reference escaped that check; now the tool has to say so.
            if (textFileUid) {
                let refusal = null;
                try {
                    await this.callTool('file_reference_add', {
                        table: 'tt_content',
                        uid: contentUid,
                        fileUids: String(textFileUid),
                        fieldName: 'image',
                    });
                } catch (e) {
                    refusal = e.message;
                }
                this.check(
                    'file_reference_add (file type the field refuses)',
                    refusal?.includes('does not accept the file type') ?? false,
                    refusal ?? 'a .txt file was reported as attached to tt_content.image',
                );
            }

            if (refUids.length > 0) {
                await this.testTool('file_reference_remove', { referenceUids: refUids.join(',') });
            } else {
                skip('file_reference_remove', 'no reference UID returned');
                this.skipped.push({ tool: 'file_reference_remove', reason: 'no ref UID' });
            }
        }

        // Clean up
        await this.callToolSafe('file_delete', { fileIdentifier: '/mcp-ref-test/ref-file.png' });
        await this.callToolSafe('file_delete', { fileIdentifier: '/mcp-ref-test/ref-file.txt' });
        await this.callToolSafe('directory_delete', { directoryIdentifier: '/mcp-ref-test' });
    }

    async testTranslation(pageUid) {
        section('Translation');
        await this.testTool('site_languages', { pageId: pageUid ?? 1 });

        if (pageUid) {
            // #37: the translated values go into the record localize creates, so the slug is built from
            // the translated title, not from "[Translate to German:] …", and needs no follow-up update.
            const translated = await this.testTool('record_translate', {
                table: 'pages',
                uid: pageUid,
                targetLanguageId: 1,
                fields: JSON.stringify({ title: 'MCP Uebersetzte Seite', hidden: 0 }),
            });
            if (translated?.uid) {
                const { slug } = await this.callTool('pages_get', { uid: translated.uid });
                const { pages } = await this.testTool('pages_resolve_url', { url: `http://localhost/de${slug}` });
                this.check('pages_resolve_url: a translated URL gives the default-language page and the language',
                    pages?.length === 1 && pages[0].uid === pageUid && pages[0].languageId === 1, `got ${JSON.stringify(pages)} for ${slug}`);
            }

            const page = translated?.uid ? await this.callToolSafe('pages_get', { uid: translated.uid }) : null;
            const tool = 'record_translate (fields in the same run)';
            if (page?.title === undefined) {
                this.failed.push({ tool, error: 'could not read the translated page back' });
                fail(tool, 'could not read the translated page back');
            } else {
                const problems = [];
                if (page.title !== 'MCP Uebersetzte Seite') {
                    problems.push(`title is "${page.title}"`);
                }
                if (page.slug !== undefined && !String(page.slug).includes('mcp-uebersetzte-seite')) {
                    problems.push(`slug "${page.slug}" was not built from the translated title`);
                }
                if (translated.updated?.includes('hidden') && Number(page.hidden) !== 0) {
                    problems.push('page came out hidden');
                }
                if (problems.length === 0) {
                    this.passed.push({ tool });
                    pass(`${tool}: title${page.slug !== undefined ? `, slug ${page.slug}` : ''} set at creation`);
                } else {
                    this.failed.push({ tool, error: problems.join('; ') });
                    fail(tool, problems.join('; '));
                }
            }
        }
    }

    async testBatchOperations(pageUid) {
        section('Batch Operations');
        const pid = pageUid ?? 1;

        // Create records for batch testing
        const b1 = await this.callToolSafe('content_create', {
            pid,
            fields: JSON.stringify({ CType: 'text', header: 'Batch Test 1' }),
        });
        const b2 = await this.callToolSafe('content_create', {
            pid,
            fields: JSON.stringify({ CType: 'text', header: 'Batch Test 2' }),
        });

        const uid1 = b1?.uid;
        const uid2 = b2?.uid;

        if (uid1 && uid2) {
            const uids = `${uid1},${uid2}`;

            await this.testTool('record_update_batch', {
                tableName: 'tt_content',
                uids,
                fields: JSON.stringify({ header: 'Batch Updated' }),
            });

            await this.testTool('record_move_batch', {
                tableName: 'tt_content',
                uids,
                targetPid: pid,
            });

            const orderPage = await this.callToolSafe('pages_create', {
                pid, fields: JSON.stringify({ title: 'Batch Move Order', doktype: 1 }),
            });
            await this.testBatchMoveOrder('live', orderPage?.uid);
            await this.callToolSafe('pages_delete', { uid: orderPage?.uid });

            // ---- dryRun must report exactly what a real call would touch, and touch nothing.
            //      Verified against the database by reading the records back afterwards. ----
            const preview = await this.callToolSafe('record_delete_batch', {
                tableName: 'tt_content',
                uids,
                dryRun: true,
            });

            const survived = await this.callToolSafe('content_get', { uid: uid1 });
            if (preview?.dryRun === true && preview?.count === 2 && survived?.uid === uid1) {
                this.passed.push({ tool: 'record_delete_batch (dryRun)' });
                pass('record_delete_batch dryRun previewed 2 records and deleted nothing');
            } else {
                const why = survived?.uid !== uid1
                    ? 'dryRun actually deleted the record'
                    : `expected dryRun:true and count:2, got dryRun=${preview?.dryRun} count=${preview?.count}`;
                this.failed.push({ tool: 'record_delete_batch (dryRun)', error: why });
                fail('record_delete_batch (dryRun)', why);
            }

            await this.testTool('record_delete_batch', {
                tableName: 'tt_content',
                uids,
            });
        } else {
            for (const t of ['record_update_batch', 'record_move_batch', 'record_delete_batch']) {
                skip(t, 'could not create batch test records');
                this.skipped.push({ tool: t, reason: 'setup failed' });
            }
        }
    }

    // DataHandler puts each record directly at the target, so a batch used to come out reversed.
    async testBatchMoveOrder(label, pid, afterCreate = async () => {}) {
        try {
            const uids = [];
            for (const header of ['a', 'b', 'c', 'd']) {
                const args = { pid, fields: JSON.stringify({ header, CType: 'text' }) };
                uids.push((await this.callTool('content_create', args)).uid);
            }
            const many = { targetPid: [], afterUid: [] };
            for (const [target, headers] of [['targetPid', 'LKJIHGFEDCBA'], ['afterUid', 'WVUTSRQPONMX']]) {
                for (const header of headers) {
                    const args = { pid, fields: JSON.stringify({ header, CType: 'text' }) };
                    many[target].unshift({ header, uid: (await this.callTool('content_create', args)).uid });
                }
            }
            many.anchor = uids[0];
            await afterCreate();
            const [a, b, c, d] = uids;
            const order = async () =>
                (await this.callTool('content_list', { pid, limit: 100 })).records.map(r => r.header).join('');
            const move = async (args) => await this.callTool('record_move_batch', { tableName: 'tt_content', ...args });

            await move({ uids: `${d},${b},${c}`, targetPid: pid });
            const top = (await order()).slice(0, 4);
            this.check(`record_move_batch (${label}): targetPid keeps the given order`, top === 'dbca', `expected dbca, got ${top}`);

            await move({ uids: `${c},${d}`, afterUid: a });
            const after = (await order()).slice(0, 4);
            this.check(`record_move_batch (${label}): afterUid keeps the given order`, after === 'bacd', `expected bacd, got ${after}`);

            // More records than fit into one sorting gap (256, halved by every move).
            for (const [target, args] of [['targetPid', { targetPid: pid }], ['afterUid', { afterUid: many.anchor }]]) {
                await move({ uids: many[target].map(r => r.uid).join(','), ...args });
                const expected = many[target].map(r => r.header).join('');
                const got = [...await order()].filter(h => expected.includes(h)).join('');
                this.check(`record_move_batch (${label}): ${target} keeps the order of 12 records`, got === expected, `expected ${expected}, got ${got}`);
            }
        } catch (e) {
            this.failed.push({ tool: `record_move_batch order (${label})`, error: e.message });
            fail(`record_move_batch order (${label})`, e.message);
        }
    }

    async testCache() {
        section('Cache');
        await this.testTool('cache_clear', { cacheGroup: 'all' });
    }

    async testBackendUserAndGroupOperations() {
        section('Backend User & Group Operations');

        // ---- backend_user_list (admin connection — gating succeeds) ----
        const users = await this.testTool('backend_user_list', {});
        const adminUser = Array.isArray(users?.records)
            ? users.records.find(u => u.username === 'admin')
            : null;

        // Filtered list
        await this.testTool('backend_user_list', { search: 'admin', activeOnly: true, adminOnly: true });

        // ---- backend_user_get ----
        if (adminUser?.uid) {
            const detail = await this.testTool('backend_user_get', { uid: adminUser.uid });
            if (detail && detail.username !== 'admin') {
                this.failed.push({
                    tool: 'backend_user_get (verify)',
                    error: `expected username 'admin', got '${detail.username}'`,
                });
                fail('backend_user_get (verify)', `expected 'admin', got '${detail?.username}'`);
            }
        } else {
            skip('backend_user_get', 'admin user uid not found in list');
            this.skipped.push({ tool: 'backend_user_get', reason: 'no admin uid' });
        }

        // A read that matched nothing is data, not an error: a successful call carrying found:false.
        const missing = await this.testTool('backend_user_get', { uid: 999_999 });
        this.check(
            'backend_user_get (missing uid) reports found:false',
            missing?.found === false && missing?.table === 'be_users',
            `expected a not-found result, got ${JSON.stringify(missing)}`,
        );

        // ---- backend_group_list / backend_group_get ----
        const groups = await this.testTool('backend_group_list', {});
        const groupUid = Array.isArray(groups?.records) ? groups.records[0]?.uid : null;

        if (groupUid) {
            await this.testTool('backend_group_get', { uid: groupUid });
        } else {
            skip('backend_group_get', 'no be_groups records exist');
            this.skipped.push({ tool: 'backend_group_get', reason: 'no groups' });
        }
    }

    async testLogOperations(pageUid) {
        section('Backend Log');

        const all = await this.testTool('log_list', { limit: 20 });
        const allRows = Array.isArray(all?.records) ? all.records : [];
        this.check(
            'log_list returns entries newest first',
            allRows.length > 0 && allRows.every((r, i) => i === 0 || allRows[i - 1].tstamp >= r.tstamp),
            `expected sys_log rows in descending tstamp order, got ${JSON.stringify(allRows.map(r => r.tstamp))}`,
        );

        // The MCP audit trail is written under type "extension" (4), with the tool name in data.tool.
        const audit = await this.testTool('log_list', { type: 'extension', limit: 100 });
        const auditRows = Array.isArray(audit?.records) ? audit.records : [];
        this.check(
            'log_list type filter returns only that type',
            auditRows.every(r => r.type === 4 && r.typeName === 'extension'),
            `foreign types in result: ${JSON.stringify([...new Set(auditRows.map(r => r.type))])}`,
        );
        this.check(
            'log_list surfaces the MCP audit trail',
            auditRows.some(r => typeof r.data?.tool === 'string' && r.username === 'admin'),
            'no audit entry with data.tool written by admin',
        );

        if (pageUid) {
            const pageLog = await this.testTool('log_list', { tableName: 'pages', recordUid: pageUid });
            const pageRows = Array.isArray(pageLog?.records) ? pageLog.records : [];
            this.check(
                'log_list record filter',
                pageRows.length > 0 && pageRows.every(r => r.tableName === 'pages' && r.recordUid === pageUid),
                `expected entries for pages:${pageUid} only, got ${JSON.stringify(pageRows.map(r => `${r.tableName}:${r.recordUid}`))}`,
            );
        }

        // The new SQL shapes against a real database: errorsOnly is error > 0 OR a warning+ level,
        // search covers details/message/log_data/data plus the json_encode()d form of the term.
        const errors = await this.testTool('log_list', { errorsOnly: true, limit: 100 });
        const errorRows = Array.isArray(errors?.records) ? errors.records : [];
        this.check(
            'log_list errorsOnly returns only errors and warnings',
            errorRows.every(r => r.error > 0 || ['emergency', 'alert', 'critical', 'error', 'warning'].includes(r.level)),
            `non-error rows: ${JSON.stringify(errorRows.filter(r => r.error === 0).map(r => r.level))}`,
        );

        // Search for a tool name read back from the trail (class tools log their short class name,
        // registrar tools their MCP name), so the term is known to be in some row's data.
        const term = auditRows.find(r => typeof r.data?.tool === 'string')?.data.tool;
        if (term) {
            const searched = await this.testTool('log_list', { search: term, type: 'extension', limit: 100 });
            const searchedRows = Array.isArray(searched?.records) ? searched.records : [];
            this.check(
                'log_list search matches the audit data',
                searchedRows.length > 0 && searchedRows.every(r => JSON.stringify(r).toLowerCase().includes(term.toLowerCase())),
                `search '${term}' got ${searchedRows.length} rows`,
            );
        }

        await this.testTool('log_list', { type: 'logger', search: 'Ü/ä\\%_', limit: 5 });

        const badType = await this.callToolSafe('log_list', { type: 'no-such-type' });
        this.check('log_list rejects an unknown type', badType === null, `got ${JSON.stringify(badType)}`);
    }

    async testConditionalTools() {
        section('Conditional Tools');

        // --- Redirects (require typo3/cms-redirects) ---
        if (this.availableTools.has('redirect_list')) {
            await this.testTool('redirect_list', {});

            const redirect = await this.testTool('redirect_create', {
                sourceHost: '*',
                sourcePath: '/mcp-test-redirect',
                target: 'https://example.com',
            });
            const rUid = redirect?.uid;

            if (rUid) {
                await this.testTool('redirect_get', { uid: rUid });
                await this.testTool('redirect_update', {
                    uid: rUid,
                    fields: JSON.stringify({ target: 'https://example.org' }),
                });
                await this.testTool('redirect_delete', { uid: rUid });
            }
        } else {
            const tools = ['redirect_list', 'redirect_get', 'redirect_create', 'redirect_update', 'redirect_delete'];
            for (const t of tools) {
                skip(t, 'typo3/cms-redirects not installed');
                this.skipped.push({ tool: t, reason: 'extension not installed' });
            }
        }

        // --- Scheduler (require typo3/cms-scheduler) ---
        if (this.availableTools.has('scheduler_list')) {
            const tasks = await this.testTool('scheduler_list', {});

            // scheduler_get/update/delete require an existing task — skip if none
            const taskUid = tasks?.records?.[0]?.uid;
            if (taskUid) {
                await this.testTool('scheduler_get', { uid: taskUid });
                await this.testTool('scheduler_update', {
                    uid: taskUid,
                    fields: JSON.stringify({ description: 'Updated by integration test' }),
                });
                // Don't delete the only task — just verify the tool is callable
            } else {
                for (const t of ['scheduler_get', 'scheduler_update', 'scheduler_delete']) {
                    skip(t, 'no scheduler tasks exist');
                    this.skipped.push({ tool: t, reason: 'no tasks' });
                }
            }
        } else {
            for (const t of ['scheduler_list', 'scheduler_get', 'scheduler_update', 'scheduler_delete']) {
                skip(t, 'typo3/cms-scheduler not installed');
                this.skipped.push({ tool: t, reason: 'extension not installed' });
            }
        }
    }

    async testTypoScriptOperations(pageUid) {
        section('TypoScript');

        await this.testTool('typoscript_list', {});

        // The rootline view must see the site the fixture page belongs to, not just sys_template rows:
        // since v13.1 a site and its sets contribute TypoScript before any record does.
        const rootline = await this.testTool('typoscript_rootline', { pageId: pageUid });
        this.check('typoscript_rootline reports the page rootline',
            Array.isArray(rootline?.rootline) && rootline.rootline.length > 0,
            `got ${JSON.stringify(rootline?.rootline)}`);
        this.check('typoscript_rootline summarises source instead of returning it',
            !rootline?.templates?.some(t => 'constants' in t || 'config' in t),
            'a template carried its full TypoScript source');

        const marker = 'mcpIntegration';
        const template = await this.testTool('typoscript_create', {
            pid: pageUid,
            title: 'MCP integration template',
            root: 1,
            clear: 3,
            constants: `${marker} = one`,
            config: `page = PAGE\npage.10 = TEXT\npage.10.value = {$${marker}}`,
        });
        const tsUid = template?.uid;

        if (!tsUid) {
            this.check('typoscript_create returns a uid', false, 'no uid returned');
            return;
        }

        // A root template with clear=3 replaces the whole subtree's TypoScript, so it must go even
        // when a check in between fails — otherwise every later suite runs against it.
        try {
            await this.exerciseTypoScriptTemplate(pageUid, tsUid, marker);
        } finally {
            await this.callToolSafe('typoscript_delete', { uid: tsUid });
        }
    }

    async exerciseTypoScriptTemplate(pageUid, tsUid, marker) {
        const read = await this.testTool('typoscript_get', { uid: tsUid });
        this.check('typoscript_get returns the TypoScript source',
            read?.config?.includes('page = PAGE'), `got ${JSON.stringify(read?.config)}`);

        // The whole point of the compiled view: a constant defined here must already be substituted
        // into setup, which only a real compile can do.
        const active = await this.testTool('typoscript_active', { pageId: pageUid, type: 'both' });
        this.check('typoscript_active substitutes constants into setup',
            active?.setup?.['page.10.value'] === 'one',
            `got ${JSON.stringify(active?.setup?.['page.10.value'])}`);
        this.check('typoscript_active reports the constant itself',
            active?.constants?.[marker] === 'one', `got ${JSON.stringify(active?.constants?.[marker])}`);

        const scoped = await this.testTool('typoscript_active', { pageId: pageUid, type: 'setup', path: 'page.10' });
        this.check('typoscript_active path filter keeps only the subtree',
            Object.keys(scoped?.setup ?? {}).every(k => k === 'page.10' || k.startsWith('page.10.')),
            `got ${JSON.stringify(Object.keys(scoped?.setup ?? {}))}`);

        // A write must be visible to the next compile — the TypoScript cache is passed to the
        // factory, so this is the check that DataHandler's cache clearing actually reaches it.
        await this.testTool('typoscript_update', {
            uid: tsUid,
            fields: JSON.stringify({ constants: `${marker} = two` }),
        });
        const recompiled = await this.callToolSafe('typoscript_active', { pageId: pageUid, type: 'setup' });
        this.check('typoscript_active reflects an updated constant',
            recompiled?.setup?.['page.10.value'] === 'two',
            `got ${JSON.stringify(recompiled?.setup?.['page.10.value'])}`);

        await this.testTool('typoscript_delete', { uid: tsUid });
    }

    /**
     * DataHandler::deleteAction() discards a delete placeholder or a move pointer instead of deleting
     * (TMS-77), so a delete that follows another change in the workspace must be checked by its effect.
     */
    async testWorkspaceDeletes() {
        section('Workspace Deletes');

        const list = this.availableTools.has('workspace_list') ? await this.callToolSafe('workspace_list', {}) : null;
        const workspace = Array.isArray(list) ? list.find(w => w.uid !== 0) : null;
        if (!workspace) {
            skip('workspace deletes', 'no test workspace');
            return;
        }

        const createPage = async (title, pid = 1) =>
            (await this.callTool('pages_create', { pid, fields: JSON.stringify({ title, doktype: 1, hidden: 0 }) })).uid;
        const createContent = async (pid, header) =>
            (await this.callTool('content_create', { pid, fields: JSON.stringify({ header, CType: 'text' }) })).uid;
        const createContentInLive = async (header) => {
            await this.callTool('workspace_switch', { workspaceId: 0 });
            const uid = await createContent(pages[0], header);
            await this.callTool('workspace_switch', { workspaceId: workspace.uid });
            return uid;
        };
        const states = async (table) => {
            const changes = await this.callTool('workspace_changes_list', { table, limit: 500 });
            return Object.fromEntries((changes?.tables?.[table] ?? []).map(c => [c.liveUid || c.uid, c.state]));
        };
        const refusal = async (name, args) => {
            try {
                await this.callTool(name, args);
                return null;
            } catch (e) {
                return e.message;
            }
        };

        const pages = [];
        try {
            const source = await createPage('WS Delete Source');
            pages.push(source);
            const target = await createPage('WS Delete Target');
            pages.push(target);
            const translatedPage = await this.callTool('record_translate', { table: 'pages', uid: source, targetLanguageId: 1 });
            const [twice, moved, batchA, batchB, parent, edited] = [
                await createContent(source, 'twice'),
                await createContent(source, 'moved'),
                await createContent(source, 'batch a'),
                await createContent(source, 'batch b'),
                await createContent(source, 'parent'),
                await createContent(source, 'edited'),
            ];
            const { uid: translation } = await this.callTool('record_translate', {
                table: 'tt_content', uid: parent, targetLanguageId: 1,
            });

            await this.callTool('workspace_switch', { workspaceId: workspace.uid });

            await this.testWorkspaceTranslationLists(workspace.uid, source, target, createContentInLive);

            await this.callTool('workspace_switch', { workspaceId: 0 });
            const orderPage = await createPage('WS Move Order');
            pages.push(orderPage);
            await this.callTool('workspace_switch', { workspaceId: workspace.uid });
            await this.testBatchMoveOrder('new in workspace', orderPage);

            await this.callTool('workspace_switch', { workspaceId: 0 });
            const livePage = await createPage('WS Move Order Live');
            pages.push(livePage);
            await this.testBatchMoveOrder('live record in workspace', livePage,
                async () => await this.callTool('workspace_switch', { workspaceId: workspace.uid }));

            await this.callTool('pages_update', { uid: livePage, fields: JSON.stringify({ slug: '/only-in-this-workspace' }) });
            const draft = (await this.callTool('pages_resolve_url', { url: '/only-in-this-workspace' })).pages;
            const { uid: newPage } = await this.callTool('pages_create', {
                pid: livePage, fields: JSON.stringify({ title: 'WS Draft', slug: '/draft-of-this-workspace', doktype: 1 }),
            });
            const found = (await this.callTool('pages_resolve_url', { url: 'http://localhost/draft-of-this-workspace' })).pages;
            this.check('pages_resolve_url: a page created in the workspace is found',
                found.length === 1 && found[0].uid === newPage, `got ${JSON.stringify(found)}, created ${newPage}`);
            await this.callTool('workspace_switch', { workspaceId: 0 });
            const live = (await this.callTool('pages_resolve_url', { url: '/only-in-this-workspace' })).pages;
            this.check('pages_resolve_url: a slug changed in a workspace is found only there',
                draft.length === 1 && draft[0].uid === livePage && live.length === 0, `got ${JSON.stringify(draft)} / ${JSON.stringify(live)}`);

            await this.callTool('workspace_switch', { workspaceId: 0 });
            const movedRoot = await createPage('WS Moved Records');
            pages.push(movedRoot);
            await this.testWorkspaceMovedRecords(workspace.uid, movedRoot, createPage, createContent);

            // Core keeps a translated page at its default-language page, so the next page must not follow it.
            await this.callTool('workspace_switch', { workspaceId: 0 });
            const [from, to] = [await createPage('WS Move From'), await createPage('WS Move To')];
            pages.push(from, to);
            const [first, second, third] = [await createPage('p1', from), await createPage('p2', from), await createPage('p3', from)];
            const { uid: firstTranslated } = await this.callTool('record_translate', { table: 'pages', uid: first, targetLanguageId: 1 });
            await this.callTool('workspace_switch', { workspaceId: workspace.uid });
            await this.callTool('record_move_batch', {
                tableName: 'pages', uids: `${firstTranslated},${second},${third}`, targetPid: to,
            });
            const arrived = (await this.callTool('pages_list', { pid: to })).records.map(r => r.title).join(',');
            this.check('record_move_batch (workspace): pages after a page translation reach the target', arrived === 'p2,p3', `got ${arrived}`);

            await this.callTool('content_delete', { uid: twice });
            const twiceError = await refusal('content_delete', { uid: twice });
            this.check('workspace delete: a second delete does not restore the record',
                (await states('tt_content'))[twice] === 'deletePlaceholder', `state is ${(await states('tt_content'))[twice]}`);
            this.check('workspace delete: a second delete is refused', twiceError?.includes('not found') === true, `got ${twiceError}`);

            // Reads have to agree: workspaceOL() hands a delete placeholder back instead of dropping it.
            const gone = await this.callTool('content_get', { uid: twice });
            this.check('workspace delete: content_get no longer finds the record', gone.found === false, `got ${JSON.stringify(gone).slice(0, 200)}`);
            const listed = await this.callTool('content_list', { pid: source, limit: 100 });
            this.check('workspace delete: content_list omits the record and keeps the others',
                !listed.records.some(r => r.uid === twice) && listed.records.some(r => r.uid === batchB),
                `got uids ${listed.records.map(r => r.uid).join(', ')}`);
            const preview = await refusal('content_delete', { uid: twice, dryRun: true });
            this.check('workspace delete: dryRun refuses a deleted record too', preview !== null, 'the preview said it would be deleted');

            await this.callTool('content_move', { uid: moved, targetPid: target });
            await this.callTool('content_delete', { uid: moved });
            this.check('workspace delete: a moved record is deleted, not moved back',
                (await states('tt_content'))[moved] === 'deletePlaceholder', `state is ${(await states('tt_content'))[moved]}`);

            // The target page lists a moved record under the uid of its version, so that uid has to work.
            const movedByVersion = await createContentInLive('moved by version uid');
            await this.callTool('content_move', { uid: movedByVersion, targetPid: target });
            const onTarget = (await this.callTool('content_list', { pid: target, limit: 100 })).records
                .filter(r => r.header === 'moved by version uid').map(r => r.uid);
            this.check('workspace delete: the target page lists the moved record', onTarget.length === 1, `got ${JSON.stringify(onTarget)}`);
            const versionPreview = await refusal('record_delete_batch', { tableName: 'tt_content', uids: String(onTarget[0]), dryRun: true });
            const versionDelete = await refusal('content_delete', { uid: onTarget[0] });
            this.check('workspace delete: a moved record can be deleted by the uid the list returns',
                versionPreview === null && versionDelete === null && (await states('tt_content'))[movedByVersion] === 'deletePlaceholder',
                `preview ${versionPreview}, delete ${versionDelete}, state ${(await states('tt_content'))[movedByVersion]}`);

            await this.callTool('content_update', { uid: edited, fields: JSON.stringify({ header: 'edited in ws' }) });
            // The edits have to work on the text of the version, not on the live one.
            await this.testTextEdits('content', edited, 'header');
            await this.callTool('content_delete', { uid: edited });
            this.check('workspace delete: an edited record is deleted',
                (await states('tt_content'))[edited] === 'deletePlaceholder', `state is ${(await states('tt_content'))[edited]}`);

            await this.callTool('content_delete', { uid: batchA });
            const batch = await this.callTool('record_delete_batch', { tableName: 'tt_content', uids: `${batchA},${batchB}` });
            const batchStates = await states('tt_content');
            this.check('workspace batch delete: an already deleted record stays deleted',
                batchStates[batchA] === 'deletePlaceholder' && batchStates[batchB] === 'deletePlaceholder',
                `states are ${batchStates[batchA]} / ${batchStates[batchB]}`);
            this.check('workspace batch delete: an already deleted record is reported as skipped',
                JSON.stringify(batch.skippedUids) === JSON.stringify([batchA]), `got ${JSON.stringify(batch)}`);

            // Deleting the parent marks its translation as deleted too, before the batch reaches it.
            await this.callTool('record_delete_batch', { tableName: 'tt_content', uids: `${parent},${translation}` });
            const cascade = await states('tt_content');
            this.check('workspace batch delete: a record with its own translation deletes both',
                cascade[parent] === 'deletePlaceholder' && cascade[translation] === 'deletePlaceholder',
                `states are ${cascade[parent]} / ${cascade[translation]}`);

            const fresh = await createContent(source, 'new in ws');
            await this.callTool('content_delete', { uid: fresh });
            this.check('workspace delete: a record created in the workspace is removed',
                (await states('tt_content'))[fresh] === undefined, `state is ${(await states('tt_content'))[fresh]}`);

            await this.callTool('pages_update', { uid: target, fields: JSON.stringify({ title: 'WS edited' }) });
            const pageChanges = await this.callTool('workspace_changes_list', { table: 'pages', limit: 500 });
            const version = pageChanges.tables.pages.find(c => c.liveUid === target);
            const versionError = await refusal('pages_delete', { uid: version.uid });
            this.check('workspace delete: a version uid is refused instead of discarding the change',
                versionError !== null && (await states('pages'))[target] === 'default',
                `error ${versionError}, state ${(await states('pages'))[target]}`);

            await this.callTool('pages_move', { uid: source, targetPid: target });
            await this.callTool('pages_delete', { uid: source });
            this.check('workspace delete: a moved page is deleted with its translation',
                (await states('pages'))[source] === 'deletePlaceholder' && (await states('pages'))[translatedPage.uid] === 'deletePlaceholder',
                `states are ${(await states('pages'))[source]} / ${(await states('pages'))[translatedPage.uid]}`);
        } catch (e) {
            this.failed.push({ tool: 'workspace deletes', error: e.message });
            fail('workspace deletes', e.message);
        } finally {
            // Leave the workspace empty for a rerun, then drop the live fixtures.
            await this.callToolSafe('workspace_switch', { workspaceId: workspace.uid });
            for (const table of ['tt_content', 'pages']) {
                const changes = await this.callToolSafe('workspace_changes_list', { table, limit: 500 });
                for (const change of changes?.tables?.[table] ?? []) {
                    await this.callToolSafe('workspace_discard', { table, workspaceVersionUid: change.uid });
                }
            }
            await this.callToolSafe('workspace_switch', { workspaceId: 0 });
            for (const uid of pages) {
                await this.callToolSafe('pages_delete', { uid });
            }
        }
    }

    // The live row of a moved record is still at the old place: no list may show it, nothing may be placed after it.
    async testWorkspaceMovedRecords(workspaceId, root, createPage, createContent) {
        const expect = (label, actual, expected) => this.check(`workspace moves: ${label}`,
            JSON.stringify(actual) === JSON.stringify(expected), `expected ${JSON.stringify(expected)}, got ${JSON.stringify(actual)}`);
        const [from, to] = [await createPage('from', root), await createPage('to', root)];
        const child = await createPage('child', from);
        const [x, y, z] = [await createContent(from, 'x'), await createContent(from, 'y'), await createContent(from, 'z moved')];

        const png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==';
        await this.callToolSafe('file_upload', { fileName: 'ws-moved.png', base64Content: png, directoryPath: '/' });
        const { uid: fileUid } = await this.callTool('file_get_info', { fileIdentifier: '/ws-moved.png' });
        await this.callTool('file_reference_add', { table: 'tt_content', uid: z, fieldName: 'image', fileUids: String(fileUid) });

        await this.callTool('workspace_switch', { workspaceId });
        const uids = async (pid) => (await this.callTool('content_list', { pid })).records.map(r => r.uid);

        await this.callTool('content_move', { uid: z, targetPid: to });
        expect('a record is gone from its old page', await uids(from), [x, y]);
        expect('a record is on its new page under its live uid', await uids(to), [z]);
        expect('content_search finds it once',
            (await this.callTool('content_search', { search: 'z moved', pageId: to })).records.map(r => r.uid), [z]);
        const byUid = async (uid) => (await this.callTool('record_search', {
            tableName: 'tt_content', search: JSON.stringify({ uid }),
        })).records.map(r => r.uid);
        expect('record_search by uid finds it', await byUid([x, z]), [x, z]);
        expect('record_search by uid can exclude it', await byUid({ in: `${x},${y}` }), [x, y]);
        const byUidOrder = async (orderBy) => (await this.callTool('record_search', {
            tableName: 'tt_content', search: JSON.stringify({ uid: [x, y, z, probe] }), orderBy,
        })).records.map(r => r.uid);
        const probe = await createContent(to, 'created after the move');
        expect('orderBy uid sorts it by its live uid', await byUidOrder('uid'), [x, y, z, probe]);
        await this.callTool('content_delete', { uid: probe });
        expect('record_count by uid', (await this.callTool('record_count', {
            tableName: 'tt_content', search: JSON.stringify({ uid: { eq: String(z) } }),
        })).count, 1);
        expect('record_count on the old page', (await this.callTool('record_count', { tableName: 'tt_content', pid: from })).count, 2);
        expect('record_count on the new page', (await this.callTool('record_count', { tableName: 'tt_content', pid: to })).count, 1);
        expect('its file reference is listed once',
            (await this.callTool('file_reference_list', { table: 'tt_content', uid: z, fieldName: 'image' })).references.length, 1);

        const added = await createContent(from, 'added');
        expect('a new record stays on the page whose last record was moved away', await uids(from), [x, y, added]);

        await this.callTool('content_move', { uid: y, targetPid: from });
        const last = await createContent(from, 'last');
        expect('a record moved on the same page is listed once', await uids(from), [y, x, added, last]);

        await this.callTool('pages_move', { uid: from, targetPid: to });
        const shape = (nodes) => nodes.map(n => [n.uid, shape(n.children)]);
        const tree = await this.callTool('pages_tree', { pid: root, depth: 4 });
        expect('pages_tree shows a moved page once, with its subpages', shape(Object.values(tree).find(Array.isArray)), [[to, [[from, [[child, []]]]]]]);

        // An edited page whose live record is moved afterwards: the version keeps the old pid.
        await this.callTool('workspace_switch', { workspaceId: 0 });
        const [oldParent, newParent] = [await createPage('old parent', root), await createPage('new parent', root)];
        const edited = await createPage('edited', oldParent);
        const sibling = await createPage('sibling', oldParent);
        await this.callTool('workspace_switch', { workspaceId });
        await this.callTool('pages_update', { uid: edited, fields: JSON.stringify({ title: 'edited in ws' }) });
        await this.callTool('workspace_switch', { workspaceId: 0 });
        await this.callTool('pages_move', { uid: edited, targetPid: newParent });
        await this.callTool('workspace_switch', { workspaceId });
        const treeOf = async (pid) => shape(Object.values(await this.callTool('pages_tree', { pid, depth: 2 })).find(Array.isArray));
        expect('pages_tree shows an edited page where its live record was moved', await treeOf(newParent), [[edited, []]]);
        expect('and no longer on the old page', await treeOf(oldParent), [[sibling, []]]);

        await this.callToolSafe('file_delete', { fileIdentifier: '/ws-moved.png' });
    }

    // The translation list of the get tools has to show what the current workspace shows.
    async testWorkspaceTranslationLists(workspaceId, source, target, createContentInLive) {
        const translate = async (table, uid) =>
            (await this.callTool('record_translate', { table, uid, targetLanguageId: 1 })).uid;
        const translationsOf = async (tool, uid) =>
            ((await this.callTool(tool, { uid })).translations ?? []).map(t => `${t.uid}:${t.sys_language_uid}`).join(',');
        const inLive = async (callback) => {
            await this.callTool('workspace_switch', { workspaceId: 0 });
            const result = await callback();
            await this.callTool('workspace_switch', { workspaceId });
            return result;
        };
        const expect = (label, actual, expected) =>
            this.check(`workspace translations: ${label}`, actual === expected, `expected "${expected}", got "${actual}"`);

        const deleted = await createContentInLive('translation deleted in ws');
        const moved = await createContentInLive('translation moved in ws');
        const [deletedTranslation, movedTranslation] = await inLive(async () =>
            [await translate('tt_content', deleted), await translate('tt_content', moved)]);

        expect('an unchanged translation is listed', await translationsOf('content_get', deleted), `${deletedTranslation}:1`);

        await this.callTool('content_update', { uid: deletedTranslation, fields: JSON.stringify({ header: 'edited in ws' }) });
        expect('an edited translation keeps its live uid', await translationsOf('content_get', deleted), `${deletedTranslation}:1`);

        await this.callTool('content_delete', { uid: deletedTranslation });
        expect('content_get omits a translation deleted in the workspace', await translationsOf('content_get', deleted), '');

        // Another record: TYPO3 v13 refuses to translate again what was deleted in the workspace only.
        const untranslated = await createContentInLive('translated in ws');
        const fresh = await translate('tt_content', untranslated);
        expect('a translation created in the workspace is listed', await translationsOf('content_get', untranslated), `${fresh}:1`);

        const stays = await createContentInLive('only the translation moves');
        const movedAlone = await inLive(() => translate('tt_content', stays));
        await this.callTool('content_move', { uid: movedAlone, targetPid: target });
        expect('a translation moved on its own is listed once', await translationsOf('content_get', stays), `${movedAlone}:1`);

        await this.callTool('content_move', { uid: moved, targetPid: target });
        expect('a moved translation is listed once', await translationsOf('content_get', moved), `${movedTranslation}:1`);
        const versionUid = (await this.callTool('content_list', { pid: target, limit: 100 })).records
            .find(r => r.header === 'translation moved in ws')?.uid;
        expect('the uid the list returns for a moved record finds its translation',
            await translationsOf('content_get', versionUid), `${movedTranslation}:1`);

        const page = (await this.callTool('pages_create', {
            pid: source, fields: JSON.stringify({ title: 'WS translated page', doktype: 1, hidden: 0 }),
        })).uid;
        const pageTranslation = await translate('pages', page);
        expect('pages_get lists a page translation', await translationsOf('pages_get', page), `${pageTranslation}:1`);

        // Its translation in live, so that deleting it leaves a delete placeholder.
        const livePageTranslation = (await this.callTool('pages_get', { uid: source })).translations[0].uid;
        await this.callTool('pages_delete', { uid: livePageTranslation });
        expect('pages_get omits a translation deleted in the workspace', await translationsOf('pages_get', source), '');
        const changes = await this.callTool('workspace_changes_list', { table: 'pages', limit: 500 });
        const placeholder = changes.tables.pages.find(c => c.liveUid === livePageTranslation);
        if (placeholder) {
            await this.callTool('workspace_discard', { table: 'pages', workspaceVersionUid: placeholder.uid });
        }
        expect('discarding the deletion lists the translation again',
            await translationsOf('pages_get', source), `${livePageTranslation}:1`);
        expect('the live workspace still lists the deleted translation',
            await inLive(() => translationsOf('content_get', deleted)), `${deletedTranslation}:1`);
    }

    async testWorkspaceOperations(pageUid) {
        section('Workspace Operations');

        const workspaceTools = [
            'workspace_list',
            'workspace_get',
            'workspace_switch',
            'workspace_changes_list',
            'workspace_publish',
            'workspace_discard',
            'workspace_stage_set',
        ];

        if (!this.availableTools.has('workspace_list')) {
            for (const t of workspaceTools) {
                skip(t, 'typo3/cms-workspaces not installed');
                this.skipped.push({ tool: t, reason: 'extension not installed' });
            }
            return;
        }

        // ---- workspace_list: should include live (uid 0) and the seeded test workspace (uid 1) ----
        const list = await this.testTool('workspace_list', {});
        const hasLive = Array.isArray(list) && list.some(w => w.uid === 0);
        const testWorkspace = Array.isArray(list) ? list.find(w => w.uid !== 0) : null;
        if (!hasLive) {
            this.failed.push({ tool: 'workspace_list', error: 'live workspace not in list' });
            fail('workspace_list (live missing)', 'live workspace (uid 0) not returned');
        }
        if (!testWorkspace) {
            // No custom workspace seeded — skip the rest of the lifecycle but the tool itself worked.
            for (const t of ['workspace_switch', 'workspace_changes_list', 'workspace_publish', 'workspace_discard', 'workspace_stage_set']) {
                skip(t, 'no custom sys_workspace record (run database:updateschema?)');
                this.skipped.push({ tool: t, reason: 'no test workspace' });
            }
            // Still smoke-test workspace_get on live
            await this.testTool('workspace_get', { workspaceId: 0 });
            return;
        }

        const wsId = testWorkspace.uid;

        // ---- workspace_get: live + custom ----
        await this.testTool('workspace_get', { workspaceId: 0 });
        await this.testTool('workspace_get', { workspaceId: wsId });

        // ---- Create a dedicated test page in live so we can compare live vs. workspace overlay ----
        const liveTitle = 'Workspace Live Title';
        const created = await this.callToolSafe('pages_create', {
            pid: pageUid ?? 1,
            fields: JSON.stringify({ title: liveTitle, doktype: 1 }),
        });
        const wsPageUid = created?.uid;
        if (!wsPageUid) {
            for (const t of ['workspace_switch', 'workspace_changes_list', 'workspace_publish', 'workspace_discard', 'workspace_stage_set']) {
                skip(t, 'could not create test page in live');
                this.skipped.push({ tool: t, reason: 'setup failed' });
            }
            return;
        }

        try {
            // ---- workspace_switch into the test workspace ----
            await this.testTool('workspace_switch', { workspaceId: wsId });

            // ---- pages_update under workspace context — should produce a workspace draft, not modify live ----
            const draftTitle = 'Workspace Draft Title';
            await this.callToolSafe('pages_update', {
                uid: wsPageUid,
                fields: JSON.stringify({ title: draftTitle }),
            });

            // ---- pages_get with workspace overlay — should reflect the draft ----
            const overlaid = await this.callToolSafe('pages_get', { uid: wsPageUid });
            if (overlaid?.title === draftTitle) {
                this.passed.push({ tool: 'workspace overlay (pages_get)' });
                pass('workspace overlay (pages_get returned draft title)');
            } else {
                this.failed.push({ tool: 'workspace overlay (pages_get)', error: `expected '${draftTitle}', got '${overlaid?.title}'` });
                fail('workspace overlay (pages_get)', `expected '${draftTitle}', got '${overlaid?.title}'`);
            }

            // ---- workspace_changes_list — should show the modified page ----
            const changes1 = await this.testTool('workspace_changes_list', {});
            const pagesChanges = changes1?.tables?.pages ?? [];
            const wsVersion = pagesChanges.find(c => c.liveUid === wsPageUid);
            if (!wsVersion) {
                this.failed.push({ tool: 'workspace_changes_list', error: 'modified page not in changes list' });
                fail('workspace_changes_list (verify content)', 'modified page not in changes list');
            }

            // ---- workspace_discard the change, verify live data is restored on re-read ----
            if (wsVersion) {
                await this.testTool('workspace_discard', { table: 'pages', workspaceVersionUid: wsVersion.uid });
                const afterDiscard = await this.callToolSafe('pages_get', { uid: wsPageUid });
                if (afterDiscard?.title === liveTitle) {
                    this.passed.push({ tool: 'workspace_discard (verify)' });
                    pass('workspace_discard (live title restored)');
                } else {
                    this.failed.push({ tool: 'workspace_discard (verify)', error: `expected live title after discard, got '${afterDiscard?.title}'` });
                    fail('workspace_discard (verify)', `expected '${liveTitle}', got '${afterDiscard?.title}'`);
                }
            }

            // ---- Overlay-aware pagination: a page deleted in the workspace must disappear from
            //      search results and from the count, and search must report hasMore, not a total
            //      (a SQL COUNT cannot be overlaid, so it would over-report). ----
            const placeholderTitle = `WS Placeholder ${Date.now()}`;
            const placeholder = await this.callToolSafe('pages_create', {
                pid: pageUid ?? 1,
                fields: JSON.stringify({ title: placeholderTitle, doktype: 1 }),
            });

            if (placeholder?.uid) {
                // Deleting inside a workspace writes a DELETE_PLACEHOLDER rather than removing the row,
                // so the record is still returned by the query and only the overlay drops it.
                await this.callToolSafe('pages_delete', { uid: placeholder.uid });

                const wsSearch = await this.callToolSafe('pages_search', { search: placeholderTitle });
                const stillVisible = (wsSearch?.records ?? []).some(r => r.uid === placeholder.uid);
                if (!stillVisible && wsSearch?.total === undefined && wsSearch?.hasMore !== undefined) {
                    this.passed.push({ tool: 'workspace overlay (pages_search paging)' });
                    pass('workspace overlay (deleted page absent, hasMore instead of total)');
                } else {
                    const why = stillVisible
                        ? 'deleted page still returned by pages_search'
                        : `expected hasMore and no total, got total=${wsSearch?.total} hasMore=${wsSearch?.hasMore}`;
                    this.failed.push({ tool: 'workspace overlay (pages_search paging)', error: why });
                    fail('workspace overlay (pages_search paging)', why);
                }

                const wsCount = await this.callToolSafe('record_count', {
                    tableName: 'pages',
                    search: JSON.stringify({ title: placeholderTitle }),
                });
                if (wsCount?.count === 0) {
                    this.passed.push({ tool: 'workspace overlay (record_count)' });
                    pass('workspace overlay (record_count excludes the deleted page)');
                } else {
                    const why = `expected count 0 for a page deleted in the workspace, got ${wsCount?.count}`;
                    this.failed.push({ tool: 'workspace overlay (record_count)', error: why });
                    fail('workspace overlay (record_count)', why);
                }
            } else {
                skip('workspace overlay (paging)', 'could not create the placeholder page');
            }

            // ---- Make a fresh change, exercise stage_set, then publish ----
            const publishedTitle = 'Workspace Published Title';
            await this.callToolSafe('pages_update', {
                uid: wsPageUid,
                fields: JSON.stringify({ title: publishedTitle }),
            });
            const changes2 = await this.callToolSafe('workspace_changes_list', {});
            const newVersion = changes2?.tables?.pages?.find(c => c.liveUid === wsPageUid);

            if (newVersion) {
                // workspace_stage_set: editing -> ready to publish (-10)
                await this.testTool('workspace_stage_set', {
                    table: 'pages',
                    workspaceVersionUid: newVersion.uid,
                    stage: -10,
                });
                // Read back: the tool once reported success without changing the stage.
                const stageOf = async () => (await this.callToolSafe('workspace_changes_list', { table: 'pages' }))
                    ?.tables?.pages?.find(c => c.uid === newVersion.uid)?.stage;
                const readyStage = await stageOf();
                this.check('workspace_stage_set moves the version to "ready to publish"', readyStage === -10, `stage is ${readyStage}`);

                await this.callToolSafe('workspace_stage_set', { table: 'pages', workspaceVersionUid: newVersion.uid, stage: 0 });
                const editingStage = await stageOf();
                this.check('workspace_stage_set moves the version back to editing', editingStage === 0, `stage is ${editingStage}`);

                // workspace_publish: swap with live
                await this.testTool('workspace_publish', { table: 'pages', workspaceVersionUid: newVersion.uid });
            } else {
                for (const t of ['workspace_stage_set', 'workspace_publish']) {
                    skip(t, 'no workspace version to act on after second update');
                    this.skipped.push({ tool: t, reason: 'no version' });
                }
            }

            // ---- Switch back to live to verify the publish landed ----
            await this.callToolSafe('workspace_switch', { workspaceId: 0 });
            const liveAfter = await this.callToolSafe('pages_get', { uid: wsPageUid });
            if (liveAfter?.title === publishedTitle) {
                this.passed.push({ tool: 'workspace_publish (verify)' });
                pass('workspace_publish (live updated after switch back)');
            } else {
                this.failed.push({ tool: 'workspace_publish (verify)', error: `expected live to reflect '${publishedTitle}', got '${liveAfter?.title}'` });
                fail('workspace_publish (verify)', `expected '${publishedTitle}', got '${liveAfter?.title}'`);
            }
        } finally {
            // Always switch back to live and remove the test page, regardless of test outcome
            await this.callToolSafe('workspace_switch', { workspaceId: 0 });
            if (wsPageUid) {
                await this.callToolSafe('pages_delete', { uid: wsPageUid });
            }
        }
    }

    async testDynamicTools(pageUid) {
        section('Dynamic Tools (news)');

        if (!this.availableTools.has('news_list')) {
            const tools = ['news_list', 'news_get', 'news_create', 'news_update', 'news_delete', 'news_move'];
            for (const t of tools) {
                skip(t, 'news extension not installed or tools not registered');
                this.skipped.push({ tool: t, reason: 'not available' });
            }
            return;
        }

        const pid = pageUid ?? 1;

        // Create
        const news = await this.testTool('news_create', {
            pid,
            fields: JSON.stringify({ title: 'Integration Test News' }),
        });
        const newsUid = news?.uid;

        // List
        await this.testTool('news_list', { pid });

        // Get
        if (newsUid) {
            await this.testTool('news_get', { uid: newsUid });

            // Update
            await this.testTool('news_update', {
                uid: newsUid,
                fields: JSON.stringify({ title: 'Updated Integration Test News' }),
            });

            // Move
            await this.testTool('news_move', { uid: newsUid, targetPid: pid });

            // Delete
            await this.testTool('news_delete', { uid: newsUid });
        }
    }

    /**
     * Many-to-many relation fields on the fixture tables registered by setup-typo3.sh
     * (Tests/Integration/Fixtures/mcp_mm_fixture): tx_mcpmmfixture_team.groups is a select MM to
     * tx_mcpmmfixture_group, tx_mcpmmfixture_team.partners a group MM back to the team table.
     * The physical column only stores a count; the tools must read and write UID lists.
     */
    async testMMRelationFields(pageUid) {
        section('MM Relation Fields (fixture)');

        const tools = ['mm_team_create', 'mm_team_get', 'mm_team_list', 'mm_team_update', 'mm_team_update_batch',
            'mm_team_delete', 'mm_group_create', 'mm_group_delete'];
        if (!this.availableTools.has('mm_team_create')) {
            for (const t of tools) {
                skip(t, 'MM fixture extension not installed or tools not registered');
                this.skipped.push({ tool: t, reason: 'not available' });
            }
            return;
        }

        const pid = pageUid ?? 1;
        const isSameList = (a, b) => Array.isArray(a) && a.length === b.length && a.every((v, i) => v === b[i]);

        // Schema: the MM field is present and marked as a relation.
        const schema = await this.testTool('table_schema', { tableName: 'tx_mcpmmfixture_team' });
        const groupsField = schema?.fields?.find(f => f.name === 'groups');
        const partnersField = schema?.fields?.find(f => f.name === 'partners');
        this.check('table_schema: select MM field marked relation=mm',
            groupsField?.relation === 'mm' && groupsField?.mm === 'tx_mcpmmfixture_team_group_mm'
                && groupsField?.foreignTable === 'tx_mcpmmfixture_group' && groupsField?.maxitems === 10,
            `got ${JSON.stringify(groupsField)}`);
        this.check('table_schema: group MM field marked relation=mm with allowed',
            partnersField?.relation === 'mm' && partnersField?.mm === 'tx_mcpmmfixture_team_partner_mm'
                && isSameList(partnersField?.allowed, ['tx_mcpmmfixture_team']),
            `got ${JSON.stringify(partnersField)}`);

        // The generated tools advertise the MM fields as uid lists.
        const { tools: toolList } = await this.client.listTools();
        const updateTool = toolList.find(t => t.name === 'mm_team_update');
        this.check('mm_team_update: description lists groups (uid list)',
            (updateTool?.description ?? '').includes('groups (uid list)'),
            `got "${updateTool?.description}"`);

        // Two groups to relate to.
        const groupA = await this.testTool('mm_group_create', { pid, fields: JSON.stringify({ title: 'MM Group A' }) });
        const groupB = await this.testTool('mm_group_create', { pid, fields: JSON.stringify({ title: 'MM Group B' }) });
        const gA = groupA?.uid;
        const gB = groupB?.uid;
        if (!gA || !gB) {
            fail('mm relation setup', 'could not create fixture groups');
            return;
        }

        // Create with a JSON array of UIDs, read back as a UID list.
        const team = await this.testTool('mm_team_create', {
            pid,
            fields: JSON.stringify({ title: 'MM Team', groups: [gA, gB] }),
        });
        const teamUid = team?.uid;
        this.check('mm_team_create: groups not reported as ignored',
            teamUid && !(team.ignoredFields ?? []).includes('groups'),
            `got ${JSON.stringify(team)}`);

        if (teamUid) {
            let got = await this.testTool('mm_team_get', { uid: teamUid });
            this.check('mm_team_get: groups is the UID list written on create',
                isSameList(got?.groups, [gA, gB]), `got ${JSON.stringify(got?.groups)}`);
            this.check('mm_team_get: partners is an empty list, not a count',
                isSameList(got?.partners, []), `got ${JSON.stringify(got?.partners)}`);

            // list: only resolved when selected; default list fields carry no MM field.
            const listed = await this.testTool('mm_team_list', { pid, selectFields: 'title,groups' });
            const listedTeam = listed?.records?.find(r => r.uid === teamUid);
            this.check('mm_team_list: selected MM field comes back as a UID list',
                isSameList(listedTeam?.groups, [gA, gB]), `got ${JSON.stringify(listedTeam)}`);
            // Relations of a list are read together: each team has to get its own, in its own order.
            const other = await this.callToolSafe('mm_team_create', {
                pid, fields: JSON.stringify({ title: 'MM Team 2', groups: [gB, gA], partners: [teamUid] }),
            });
            const none = await this.callToolSafe('mm_team_create', { pid, fields: JSON.stringify({ title: 'MM Team 3' }) });
            const several = (await this.callToolSafe('mm_team_list', { pid, selectFields: 'title,groups,partners' }))?.records ?? [];
            const relationsOf = uid => JSON.stringify(several.filter(r => r.uid === uid).map(r => [r.groups, r.partners]));
            this.check('mm_team_list: every team of a list gets its own relations',
                relationsOf(teamUid) === JSON.stringify([[[gA, gB], []]])
                    && relationsOf(other?.uid) === JSON.stringify([[[gB, gA], [teamUid]]])
                    && relationsOf(none?.uid) === JSON.stringify([[[], []]]),
                `got ${JSON.stringify(several)}`);
            for (const uid of [other?.uid, none?.uid].filter(Boolean)) {
                await this.callToolSafe('mm_team_delete', { uid });
            }
            const listedDefault = await this.callToolSafe('mm_team_list', { pid });
            const defaultTeam = listedDefault?.records?.find(r => r.uid === teamUid);
            this.check('mm_team_list: default fields do not include the MM field',
                defaultTeam && !('groups' in defaultTeam), `got ${JSON.stringify(defaultTeam)}`);

            // record_search returns the list too, but refuses a condition on the MM column.
            const searched = await this.testTool('record_search', {
                tableName: 'tx_mcpmmfixture_team', search: JSON.stringify({ title: 'MM Team' }), pid,
            });
            // On a dynamic table a plain-text term used to be rejected as invalid JSON; it now
            // LIKE-matches the label field (TCA ctrl.label = title).
            const plainSearched = await this.testTool('record_search', {
                tableName: 'tx_mcpmmfixture_team', search: 'MM Team', pid,
            });
            this.check('record_search: plain-text term on a dynamic table searches its label field',
                plainSearched?.records?.some(r => r.uid === teamUid), `got ${JSON.stringify(plainSearched)}`);
            const searchedTeam = searched?.records?.find(r => r.uid === teamUid);
            this.check('record_search: MM field resolved to a UID list',
                isSameList(searchedTeam?.groups, [gA, gB]), `got ${JSON.stringify(searchedTeam)}`);
            try {
                await this.callTool('record_search', {
                    tableName: 'tx_mcpmmfixture_team', search: JSON.stringify({ groups: { op: 'eq', value: String(gA) } }),
                });
                this.check('record_search: condition on MM field rejected', false, 'no error was raised');
            } catch (e) {
                this.check('record_search: condition on MM field rejected',
                    e.message.includes('many-to-many'), `got "${e.message}"`);
            }

            // Update with the comma-separated string form.
            await this.testTool('mm_team_update', { uid: teamUid, fields: JSON.stringify({ groups: String(gB) }) });
            got = await this.callToolSafe('mm_team_get', { uid: teamUid });
            this.check('mm_team_update: comma-separated string replaces the relation',
                isSameList(got?.groups, [gB]), `got ${JSON.stringify(got?.groups)}`);

            // Batch update (generic and generated) with an array.
            await this.testTool('record_update_batch', {
                tableName: 'tx_mcpmmfixture_team', uids: String(teamUid), fields: JSON.stringify({ groups: [gA] }),
            });
            got = await this.callToolSafe('mm_team_get', { uid: teamUid });
            this.check('record_update_batch: MM field written from a UID array',
                isSameList(got?.groups, [gA]), `got ${JSON.stringify(got?.groups)}`);

            await this.testTool('mm_team_update_batch', {
                uids: String(teamUid), fields: JSON.stringify({ groups: [gB, gA] }),
            });
            got = await this.callToolSafe('mm_team_get', { uid: teamUid });
            this.check('mm_team_update_batch: MM field written in the given order',
                isSameList(got?.groups, [gB, gA]), `got ${JSON.stringify(got?.groups)}`);

            // Dry run validates the MM value exactly like the real write.
            try {
                await this.callTool('mm_team_update_batch', {
                    uids: String(teamUid), fields: JSON.stringify({ groups: [gA, 'abc'] }), dryRun: true,
                });
                this.check('mm_team_update_batch: dry run rejects non-integer entry', false, 'no error was raised');
            } catch (e) {
                this.check('mm_team_update_batch: dry run rejects non-integer entry',
                    e.message.includes('"abc"'), `got "${e.message}"`);
            }

            // orderBy on the MM column is refused, since it would sort by the relation count.
            try {
                await this.callTool('record_search', { tableName: 'tx_mcpmmfixture_team', search: '{}', orderBy: 'groups' });
                this.check('record_search: orderBy on MM field rejected', false, 'no error was raised');
            } catch (e) {
                this.check('record_search: orderBy on MM field rejected',
                    e.message.includes('Invalid orderBy field: groups'), `got "${e.message}"`);
            }

            // Invalid entry: rejected, relation untouched.
            try {
                await this.callTool('mm_team_update', { uid: teamUid, fields: JSON.stringify({ groups: [gA, 'abc'] }) });
                this.check('mm_team_update: non-integer entry rejected', false, 'no error was raised');
            } catch (e) {
                this.check('mm_team_update: non-integer entry rejected',
                    e.message.includes('"groups"') && e.message.includes('"abc"'), `got "${e.message}"`);
            }
            got = await this.callToolSafe('mm_team_get', { uid: teamUid });
            this.check('mm_team_update: rejected write left the relation unchanged',
                isSameList(got?.groups, [gB, gA]), `got ${JSON.stringify(got?.groups)}`);

            // Clear with an empty array.
            await this.testTool('mm_team_update', { uid: teamUid, fields: JSON.stringify({ groups: [] }) });
            got = await this.callToolSafe('mm_team_get', { uid: teamUid });
            this.check('mm_team_update: empty array clears the relation',
                isSameList(got?.groups, []), `got ${JSON.stringify(got?.groups)}`);

            // Group MM (partners → another team) round-trips the same way.
            const partner = await this.callToolSafe('mm_team_create', {
                pid, fields: JSON.stringify({ title: 'MM Partner Team', partners: [teamUid] }),
            });
            if (partner?.uid) {
                const gotPartner = await this.callToolSafe('mm_team_get', { uid: partner.uid });
                this.check('group MM field: partners round-trips as a UID list',
                    isSameList(gotPartner?.partners, [teamUid]), `got ${JSON.stringify(gotPartner?.partners)}`);
                await this.callToolSafe('mm_team_delete', { uid: partner.uid });
            } else {
                this.check('group MM field: partners round-trips as a UID list', false, 'could not create partner team');
            }

            await this.testFlexFormObject(teamUid);
            await this.testTextEdits('mm_team', teamUid, 'title');
            await this.testInlineChildren(teamUid, pid);

            await this.testTool('mm_team_delete', { uid: teamUid });
        }

        await this.testTool('mm_group_delete', { uid: gA });
        await this.callToolSafe('mm_group_delete', { uid: gB });
    }

    /** TMS-63: a text field takes a list of search-and-replace edits; a refused list changes nothing. */
    async testTextEdits(prefix, uid, field) {
        const update = async (value) => {
            try {
                await this.callTool(`${prefix}_update`, { uid, fields: JSON.stringify({ [field]: value }) });
                return null;
            } catch (e) {
                return e.message;
            }
        };
        const read = async () => (await this.callTool(`${prefix}_get`, { uid }))[field];

        await update('Helo big big world');
        const applied = await update([
            { search: 'Helo', replace: 'Hello' },
            { search: 'big', replace: 'small', replaceAll: true },
            { search: 'Hello small', replace: 'Hello žluť' },
        ]);
        this.check(`${prefix}_update: text edits run in order`,
            applied === null && await read() === 'Hello žluť small world', `got ${applied} / ${await read()}`);

        const noMatch = await update([{ search: 'Hello', replace: 'Bye' }, { search: 'missing', replace: 'x' }]);
        const ambiguous = await update([{ search: 'l', replace: 'x' }]);
        this.check(`${prefix}_update: refused text edits name the field and change nothing`,
            noMatch?.includes(`"${field}"`) && noMatch.includes('edit 2') && ambiguous?.includes('more than once')
                && await read() === 'Hello žluť small world',
            `got "${noMatch}" / "${ambiguous}" / ${await read()}`);
    }

    /**
     * #40: a FlexForm field is written and read as an object, checked against the record's data structure,
     * and a partial object only changes the fields it names (the fixture team's two-sheet `settings`).
     */
    async testFlexFormObject(teamUid) {
        const read = async () => (await this.callToolSafe('mm_team_get', { uid: teamUid }))?.settings;

        await this.testTool('mm_team_update', {
            uid: teamUid,
            fields: JSON.stringify({ settings: { 'settings.color': 'red' } }),
        });
        let settings = await read();
        this.check('flex field: flat object written, read back as sheets',
            settings?.sDEF?.['settings.color'] === 'red', `got ${JSON.stringify(settings)}`);

        await this.callToolSafe('mm_team_update', {
            uid: teamUid,
            fields: JSON.stringify({ settings: { options: { 'settings.size': 'L' } } }),
        });
        settings = await read();
        this.check('flex field: sheet-keyed partial update keeps the other values',
            settings?.sDEF?.['settings.color'] === 'red' && settings?.options?.['settings.size'] === 'L',
            `got ${JSON.stringify(settings)}`);

        try {
            await this.callTool('mm_team_update', {
                uid: teamUid,
                fields: JSON.stringify({ settings: { 'settings.colour': 'blue' } }),
            });
            this.check('flex field: unknown name rejected', false, 'typo was accepted');
        } catch (e) {
            this.check('flex field: unknown name rejected',
                e.message.includes('settings.colour') && e.message.includes('sDEF.settings.color'), `got "${e.message}"`);
        }
        settings = await read();
        this.check('flex field: rejected write left the values unchanged',
            settings?.sDEF?.['settings.color'] === 'red', `got ${JSON.stringify(settings)}`);
    }

    /** #41: <prefix>_get lists the record's inline children (the fixture team's `members`) as a UID list. */
    async testInlineChildren(teamUid, pid) {
        const m1 = (await this.callToolSafe('mm_group_create', {
            pid, fields: JSON.stringify({ title: 'Member 1', parent_team: teamUid }),
        }))?.uid;
        const m2 = (await this.callToolSafe('mm_group_create', {
            pid, fields: JSON.stringify({ title: 'Member 2', parent_team: teamUid }),
        }))?.uid;

        const got = await this.callToolSafe('mm_team_get', { uid: teamUid });
        const members = [...(got?.members ?? [])].sort((a, b) => a - b);
        this.check('<prefix>_get: inline children listed as a UID list',
            m1 && m2 && JSON.stringify(members) === JSON.stringify([m1, m2].sort((a, b) => a - b)),
            `created ${JSON.stringify([m1, m2])}, got ${JSON.stringify(got?.members)}`);

        for (const uid of [m1, m2].filter(Boolean)) {
            await this.callToolSafe('mm_group_delete', { uid });
        }
    }

    /** #41: record_create for a table without its own create tool (sys_category). */
    async testRecordCreate(pid) {
        const created = await this.testTool('record_create', {
            tableName: 'sys_category',
            pid,
            fields: JSON.stringify({ title: 'MCP Category' }),
        });
        const uid = created?.uid;
        const found = uid ? await this.callToolSafe('record_search', {
            tableName: 'sys_category', search: JSON.stringify({ uid: { eq: uid } }),
        }) : null;
        this.check('record_create: sys_category record created and readable',
            found?.records?.[0]?.title === 'MCP Category', `got ${JSON.stringify(found ?? created)}`);
        if (uid) {
            await this.callToolSafe('record_delete_batch', { tableName: 'sys_category', uids: String(uid) });
        }
    }

    async cleanupRecords(pageUid, childUid, contentUid) {
        section('Cleanup');
        if (contentUid) await this.testTool('content_delete', { uid: contentUid });
        if (childUid) await this.testTool('pages_delete', { uid: childUid });
        if (pageUid) await this.testTool('pages_delete', { uid: pageUid });
    }

    /** Record a named assertion outside the plain tool-call flow. */
    check(name, ok, errorMessage) {
        if (ok) {
            this.passed.push({ tool: name });
            pass(name);
        } else {
            this.failed.push({ tool: name, error: errorMessage });
            fail(name, errorMessage);
        }
    }

    /**
     * Permission scenario for a non-admin editor (fixtures in test-data.sql: user "editor",
     * group 10 mounted on page 1, fixture pages 80/90/91, root-level redirect 900).
     * Everything here runs against a connection bootstrapped with --user editor.
     */
    async runEditorScenario() {
        await this.discoverCapabilities();

        section('Editor: root-level records stay readable');
        if (this.availableTools.has('redirect_list')) {
            // Regression guard: sys_redirect is a rootLevel table (all rows at pid 0); the page
            // read constraint must not hide it from non-admins.
            const redirects = await this.testTool('redirect_list', {});
            const rows = Array.isArray(redirects?.records) ? redirects.records : [];
            this.check(
                'redirect_list returns the root-level fixture redirect',
                rows.some(r => r.source_path === '/integration-fixture-redirect'),
                `fixture redirect not in list (got ${rows.length} rows)`,
            );
        } else {
            skip('redirect_list', 'typo3/cms-redirects not installed');
            this.skipped.push({ tool: 'redirect_list', reason: 'extension not installed' });
        }

        section('Editor: admin-only tools');
        const editorLog = await this.callToolSafe('log_list', {});
        this.check('log_list refused for a non-admin', editorLog === null, `editor read sys_log: ${JSON.stringify(editorLog)?.slice(0, 200)}`);

        section('Editor: page ACL + webmount containment');

        // Inside the webmount with group SHOW permission — must be readable.
        const visible = await this.testTool('pages_get', { uid: 80 });
        this.check(
            'pages_get inside webmount',
            visible?.title === 'Editor Visible Page',
            `expected fixture title, got '${visible?.title ?? JSON.stringify(visible)}'`,
        );

        // Outside the webmount, although perms_everybody grants SHOW — must be refused.
        // Either the call is refused outright or the page is simply invisible to this user, which
        // pages_get reports as found:false. Both are containment; returning the row is not.
        const outside = await this.callToolSafe('pages_get', { uid: 91 });
        this.check(
            'pages_get outside webmount refused',
            outside === null || outside.found === false,
            `page outside webmount was returned: '${outside?.title}'`,
        );

        section('Editor: count/search consistency');
        const count = await this.testTool('record_count', { tableName: 'pages' });
        const search = await this.testTool('record_search', { tableName: 'pages', search: '{}', limit: 500 });
        const searchRecords = Array.isArray(search?.records) ? search.records : [];

        this.check(
            'record_count matches record_search total',
            typeof count?.count === 'number' && count.count === search?.total,
            `count=${count?.count} vs search total=${search?.total}`,
        );
        this.check(
            'search excludes pages outside webmount',
            !searchRecords.some(r => r.uid === 90 || r.uid === 91),
            'out-of-mount page leaked into search results',
        );

        section('Editor: page access of site and layout reads');
        const languages = await this.callToolSafe('site_languages', { pageId: 80 });
        this.check('site_languages on a mounted page', Array.isArray(languages) && languages.length > 0, `got ${JSON.stringify(languages)}`);
        const layout = await this.readResource('typo3://pages/80/backend-layout').catch(e => e.message);
        this.check('backend-layout of a mounted page', Array.isArray(layout?.columns), `got ${JSON.stringify(layout)}`);
        const sites = await this.readResource('typo3://sites').catch(e => e.message);
        this.check('typo3://sites lists the mounted site', Array.isArray(sites) && sites.some(s => s.rootPageId === 1), `got ${JSON.stringify(sites)}`);

        for (const [name, action] of [
            ['site_languages', uid => () => this.callTool('site_languages', { pageId: uid })],
            ['backend-layout', uid => () => this.readResource(`typo3://pages/${uid}/backend-layout`)],
        ]) {
            const [hidden, missing] = [await this.refusalOf(action(93), 93), await this.refusalOf(action(999999), 999999)];
            this.check(`${name} answers alike for a hidden and a missing page`, hidden !== null && hidden === missing, `hidden: ${hidden} / missing: ${missing}`);
        }

        section('Editor: page from a URL');
        const resolve = async url => (await this.callTool('pages_resolve_url', { url })).pages;
        const mounted = await resolve('http://localhost/editor-visible');
        this.check('pages_resolve_url finds a mounted page', mounted.length === 1 && mounted[0].uid === 80 && mounted[0].languageId === 0,
            `got ${JSON.stringify(mounted)}`);
        for (const [name, url] of [
            ['a path', '/editor-visible'], ['a domain without scheme', 'localhost/editor-visible'], ['a trailing slash, query and fragment', 'http://localhost/editor-visible/?a=b#c5'],
            ['https', 'https://localhost/editor-visible'], ['?id=', 'http://localhost/?id=80'], ['index.php?id=', 'http://localhost/index.php?id=80'],
        ]) {
            const pages = await resolve(url);
            this.check(`pages_resolve_url with ${name}`, pages.length === 1 && pages[0].uid === 80, `got ${JSON.stringify(pages)}`);
        }
        const item = await resolve('http://localhost/editor-visible/item/42');
        this.check('pages_resolve_url returns the route arguments', item[0]?.uid === 80 && item[0]?.routeArguments?.mcp_item === '42',
            `got ${JSON.stringify(item)}`);
        for (const [name, url] of [
            ['an unknown path', 'http://localhost/no-such-page'], ['an unknown domain', 'https://unknown.example/editor-visible'],
            ['an unreadable page', 'http://localhost/?id=93'], ['a page outside the mounts', 'http://localhost/?id=91'],
            ['the slug of an unreadable page', 'http://localhost/no-editor-access'],
        ]) {
            const pages = await resolve(url).catch(e => e.message);
            this.check(`pages_resolve_url finds nothing for ${name}`, Array.isArray(pages) && pages.length === 0, `got ${JSON.stringify(pages)}`);
        }

        section('Editor: filemount containment');

        // Regression guard for issue #8. Core attaches filemounts through StoragePermissionsAspect,
        // which only runs for backend requests — the MCP endpoint is a frontend/CLI context, so the
        // extension has to apply them itself. Without that, an editor reaches all of fileadmin.
        const storages = await this.testTool('file_storage_list', {});
        const storageRows = Array.isArray(storages?.storages) ? storages.storages : [];
        const fileadmin = storageRows.find(s => s.uid === 1);
        const mountPaths = Array.isArray(fileadmin?.mounts) ? fileadmin.mounts.map(m => m.path) : [];

        this.check(
            'file_storage_list reports the editor as mount-confined',
            fileadmin?.fullAccess === false,
            `storage 1 reported fullAccess=${fileadmin?.fullAccess} (mounts: ${mountPaths.join(', ') || 'none'})`,
        );
        this.check(
            'file_storage_list exposes the user_upload filemount',
            mountPaths.includes('/user_upload/'),
            `mounts were: ${mountPaths.join(', ') || 'none'}`,
        );

        // The storage root is outside the mount, so listing '/' must surface the mounts rather
        // than the whole of fileadmin.
        const root = await this.testTool('file_list', { directoryPath: '/', storageUid: 1 });
        const rootDirs = Array.isArray(root?.directories) ? root.directories.map(d => d.identifier) : [];
        this.check(
            'file_list of the root returns the filemounts',
            rootDirs.length > 0 && rootDirs.every(d => d === '/user_upload/'),
            `root listing returned: ${rootDirs.join(', ') || 'nothing'}`,
        );

        // Inside the mount: allowed.
        const inMount = await this.callToolSafe('file_list', { directoryPath: '/user_upload/', storageUid: 1 });
        this.check(
            'file_list inside the filemount',
            Array.isArray(inMount?.files),
            `listing the mount failed: ${JSON.stringify(inMount)}`,
        );

        // Outside the mount: refused, both for reads and for writes. The write case is the one
        // reported in issue #8 — an upload to an unmounted directory silently succeeded.
        const outsideList = await this.callToolSafe('file_list', { directoryPath: '/outside-mount/', storageUid: 1 });
        this.check(
            'file_list outside the filemount refused',
            outsideList === null,
            'editor listed a directory outside their filemount',
        );

        const outsideUpload = await this.callToolSafe('file_upload', {
            fileName: 'mount-escape.txt',
            content: 'should never be written',
            directoryPath: '/outside-mount/',
            storageUid: 1,
        });
        this.check(
            'file_upload outside the filemount refused',
            outsideUpload === null,
            `editor uploaded into a directory outside their filemount: ${JSON.stringify(outsideUpload)}`,
        );

        // file_search must not leak metadata from outside the mount either. Both planted files are
        // indexed in sys_file, so this distinguishes real confinement from an empty result.
        const found = await this.testTool('file_search', { extension: 'txt', storageUid: 1 });
        const identifiers = (found?.files ?? []).map(f => f.identifier);
        this.check(
            'file_search returns the in-mount file',
            identifiers.includes('/user_upload/reachable.txt'),
            `search returned: ${identifiers.join(', ') || 'nothing'}`,
        );
        this.check(
            'file_search stays within the filemount',
            identifiers.every(i => i.startsWith('/user_upload/')),
            `search leaked files outside the mount: ${identifiers.filter(i => !i.startsWith('/user_upload/')).join(', ')}`,
        );

        // file_get_info answers for one path, so it needs the same confinement, and a refusal must not
        // tell an existing file from a missing one.
        const inMountInfo = await this.testTool('file_get_info', { fileIdentifier: '/user_upload/reachable.txt', storageUid: 1 });
        this.check(
            'file_get_info inside the filemount',
            inMountInfo?.identifier === '/user_upload/reachable.txt',
            `got ${JSON.stringify(inMountInfo)}`,
        );
        const infoRefusal = async (fileIdentifier) => {
            try {
                return `answered: ${JSON.stringify(await this.callTool('file_get_info', { fileIdentifier, storageUid: 1 }))}`;
            } catch (e) {
                return `refused: ${e.message}`;
            }
        };
        const outsideInfo = await infoRefusal('/outside-mount/unreachable.txt');
        const missingInfo = await infoRefusal('/outside-mount/does-not-exist.txt');
        this.check(
            'file_get_info outside the filemount refused like a missing file',
            outsideInfo.startsWith('refused') && outsideInfo === missingInfo,
            `existing: ${outsideInfo} / missing: ${missingInfo}`,
        );

        section('Editor: table grants still enforced');
        // No tables_select for be_users — must be refused with a tool error, never a result.
        let beUsersDenied = false;
        try {
            await this.callTool('record_search', { tableName: 'be_users', search: '{}' });
        } catch {
            beUsersDenied = true;
        }
        this.check('record_search on be_users refused', beUsersDenied, 'editor could search be_users');

        // sys_template is ctrl.adminOnly: core hides it from a non-admin whatever tables_select says,
        // so neither the dedicated tools nor the generic read surface may answer.
        for (const [name, args] of [
            ['typoscript_list', {}],
            ['typoscript_active', { pageId: 1 }],
            ['typoscript_rootline', { pageId: 1 }],
            ['record_search', { tableName: 'sys_template', search: '{}' }],
        ]) {
            let denied = false;
            try {
                await this.callTool(name, args);
            } catch {
                denied = true;
            }
            this.check(`${name} on sys_template refused`, denied, `editor could reach sys_template via ${name}`);
        }
    }

    /** A non-admin inside a workspace (user "workspace-editor", page 81: edit but not delete). */
    async runWorkspaceEditorScenario() {
        await this.discoverCapabilities();
        section('Workspace editor: refused deletes');
        if (!this.availableTools.has('workspace_switch')) {
            skip('workspace editor', 'typo3/cms-workspaces not installed');
            return;
        }

        const refusal = async (uid) => {
            try {
                await this.callTool('pages_delete', { uid });
                return null;
            } catch (e) {
                return e.message.replaceAll(String(uid), 'UID');
            }
        };
        const change = async () => (await this.callTool('workspace_changes_list', { table: 'pages' }))
            .tables?.pages?.find(c => c.liveUid === 81);

        // The pages an editor can reach used to be cached for the whole process, so a new one stayed out.
        await this.callTool('pages_list', { pid: 80 });
        const created = await this.callToolSafe('pages_create', { pid: 80, fields: JSON.stringify({ title: 'Created by the editor' }) });
        const own = created?.uid ? await this.callToolSafe('pages_get', { uid: created.uid }) : null;
        const ownListed = await this.callToolSafe('pages_list', { pid: 80 });
        this.check('a page the editor creates is readable right away',
            own?.title === 'Created by the editor' && ownListed?.records?.some(r => r.uid === created.uid) === true,
            `created ${JSON.stringify(created)}, got ${JSON.stringify(own)?.slice(0, 200)}`);
        await this.callToolSafe('pages_delete', { uid: created?.uid });

        const mine = await this.callTool('workspace_list', {}).catch(e => e.message);
        this.check('workspace_list shows a member only their own workspaces',
            Array.isArray(mine) && mine.some(w => w.uid === 1 && w.access === 'member') && !mine.some(w => w.uid === 2), `got ${JSON.stringify(mine)}`);
        const workspace = await this.callTool('workspace_get', { workspaceId: 1 }).catch(e => e.message);
        this.check('workspace_get gives a member the stages, but not the people',
            workspace?.stages?.map(s => s.uid).join(',') === '0,1,-10' && !('members' in workspace) && !('adminusers' in workspace),
            `got ${JSON.stringify(workspace)}`);
        const [foreign, none] = [2, 999999].map(id => this.callTool('workspace_get', { workspaceId: id }).then(r => JSON.stringify(r), e => e.message));
        this.check('workspace_get answers alike for a foreign and a missing workspace',
            await foreign === await none && (await foreign).includes('not accessible'), `foreign: ${await foreign} / missing: ${await none}`);

        await this.callTool('workspace_switch', { workspaceId: 1 });
        try {
            // Fills the per-process list of the editor's pages, which cannot know the version made by the move.
            await this.callTool('pages_list', { pid: 1 });
            await this.callTool('pages_move', { uid: 81, afterUid: 80 });
            await this.callTool('pages_update', { uid: 81, fields: JSON.stringify({ title: 'Edited after the move' }) });
            this.check('fixture: the page is moved in the workspace', (await change())?.state === 'movePointer', `got ${JSON.stringify(await change())}`);

            const { pid } = await this.callTool('pages_get', { uid: 81 });
            const listed = (await this.callTool('pages_list', { pid })).records.filter(r => r.title === 'Edited after the move' || r.uid === 81);
            this.check('pages_list shows a moved page once to an editor', listed.length === 1 && listed[0].uid === 81,
                `got ${JSON.stringify(listed.map(r => [r.uid, r.title]))}`);

            const error = await refusal(81);
            this.check('pages_delete without delete permission is refused', error !== null, 'the page was deleted');
            this.check('a refused delete keeps the move and the edits', (await change())?.state === 'movePointer'
                && (await this.callTool('pages_get', { uid: 81 })).title === 'Edited after the move',
            `state ${(await change())?.state}, title ${(await this.callToolSafe('pages_get', { uid: 81 }))?.title}, error ${error}`);

            await this.checkStagesOfAMember(await change());
            await this.checkChangesOutsideTheWebmount();
            await this.checkRecordMovedIntoTheWebmount();

            const [hidden, missing] = [await refusal(91), await refusal(999999)];
            this.check('pages_delete answers alike for a hidden and a missing page', hidden !== null && hidden === missing, `hidden: ${hidden} / missing: ${missing}`);
        } finally {
            const left = await change();
            if (left) {
                await this.callToolSafe('workspace_discard', { table: 'pages', workspaceVersionUid: left.uid });
            }
            await this.callToolSafe('workspace_switch', { workspaceId: 0 });
        }
    }

    /** TMS-92: a member sends their version to the next stage, but neither skips one nor takes it out of a foreign stage. */
    async checkStagesOfAMember(version) {
        const stage = async () => (await this.callTool('workspace_changes_list', { table: 'pages' }))
            .tables?.pages?.find(c => c.uid === version.uid)?.stage;
        const send = async (to) => {
            try {
                await this.callTool('workspace_stage_set', { table: 'pages', workspaceVersionUid: version.uid, stage: to });
                return null;
            } catch (e) {
                return e.message;
            }
        };

        const skipped = await send(-10);
        this.check('a member cannot skip a stage', skipped?.includes('0 (editing), 1 (Review), -10 (ready to publish)') && await stage() === 0,
            `got ${skipped}, stage ${await stage()}`);
        const next = await send(1);
        this.check('a member sends a version to the next stage', next === null && await stage() === 1, `got ${next}, stage ${await stage()}`);
        const back = await send(0);
        this.check('a member cannot move a version out of a stage of others', back !== null && await stage() === 1, `got ${back}, stage ${await stage()}`);
    }

    /** An admin changes page 91, outside the editor's webmount, in the same workspace; the editor must not learn of it. */
    // The live row stays on a page the editor may not read; the lists name the record by its live uid.
    async checkRecordMovedIntoTheWebmount() {
        const admin = new IntegrationTestRunner('admin');
        await admin.connect();
        let uid = null;
        try {
            await admin.callTool('workspace_switch', { workspaceId: 0 });
            uid = (await admin.callTool('content_create', { pid: 91, fields: JSON.stringify({ header: 'Moved into the mount', CType: 'text' }) })).uid;
            const { uid: translation } = await admin.callTool('record_translate', { table: 'tt_content', uid, targetLanguageId: 1 });
            await admin.callTool('workspace_switch', { workspaceId: 1 });
            const before = await this.callTool('content_get', { uid });
            this.check('content_get does not find a record outside the webmount', before.found === false, `got ${JSON.stringify(before).slice(0, 200)}`);
            await admin.callTool('content_move', { uid, targetPid: 80 });

            const listed = (await this.callTool('content_list', { pid: 80 })).records.filter(r => r.header === 'Moved into the mount' && r.sys_language_uid !== 1);
            this.check('content_list shows a record moved into the webmount', listed.length === 1 && listed[0].uid === uid, `got ${JSON.stringify(listed)}`);
            const record = await this.callTool('content_get', { uid });
            this.check('content_get lists its translation under the live uid', record.translations?.length === 1 && record.translations[0].uid === translation,
                `expected ${translation}, got ${JSON.stringify(record.translations)}`);
            this.check('content_get finds it under the listed uid', record.uid === uid && record.pid === 80, `got ${JSON.stringify(record).slice(0, 200)}`);
            const preview = await this.callToolSafe('record_delete_batch', { tableName: 'tt_content', uids: String(uid), dryRun: true });
            this.check('batch tools find it under the listed uid', preview?.uids?.[0] === uid, `got ${JSON.stringify(preview)}`);
        } finally {
            const changes = await admin.callToolSafe('workspace_changes_list', { table: 'tt_content', limit: 500 });
            for (const change of (changes?.tables?.tt_content ?? []).filter(c => c.liveUid === uid)) {
                await admin.callToolSafe('workspace_discard', { table: 'tt_content', workspaceVersionUid: change.uid });
            }
            await admin.callToolSafe('workspace_switch', { workspaceId: 0 });
            await admin.callToolSafe('content_delete', { uid });
            await admin.disconnect();
        }
    }

    async checkChangesOutsideTheWebmount() {
        const admin = new IntegrationTestRunner('admin');
        await admin.connect();
        const outside = [];
        try {
            await admin.callTool('workspace_switch', { workspaceId: 1 });
            await admin.callTool('pages_update', { uid: 91, fields: JSON.stringify({ title: 'Changed outside the mount' }) });
            await admin.callTool('content_create', { pid: 91, fields: JSON.stringify({ header: 'New outside the mount' }) });
            const { tables } = await admin.callTool('workspace_changes_list', {});
            for (const [table, isOutside] of [['pages', c => c.liveUid === 91], ['tt_content', c => c.pid === 91]]) {
                outside.push(...(tables[table] ?? []).filter(isOutside).map(c => ({ table, uid: c.uid })));
            }
            this.check('fixture: an admin changed a page and content outside the webmount', outside.length === 2, `got ${JSON.stringify(outside)}`);

            const seen = (await this.callTool('workspace_changes_list', {})).tables;
            this.check('workspace_changes_list lists the change inside the webmount', seen.pages?.some(c => c.liveUid === 81), `got ${JSON.stringify(seen)}`);
            this.check('workspace_changes_list omits changes outside the webmount',
                !outside.some(({ table, uid }) => seen[table]?.some(c => c.uid === uid)), `got ${JSON.stringify(seen)}`);

            for (const { table, uid } of outside) {
                for (const tool of ['workspace_publish', 'workspace_discard']) {
                    const at = version => this.refusalOf(() => this.callTool(tool, { table, workspaceVersionUid: version }), version);
                    const [hidden, missing] = [await at(uid), await at(999999)];
                    this.check(`${tool} answers alike for a hidden and a missing ${table} version`,
                        hidden !== null && hidden === missing, `hidden: ${hidden} / missing: ${missing}`);
                }
            }
        } finally {
            for (const { table, uid } of outside) {
                await admin.callToolSafe('workspace_discard', { table, workspaceVersionUid: uid });
            }
            await admin.callToolSafe('workspace_switch', { workspaceId: 0 });
            await admin.disconnect();
        }
    }

    // ---- Main execution ----

    async run() {
        const tools = await this.discoverCapabilities();

        if (tools.length === 0) {
            log(`\n${c.red}ERROR: No tools discovered. Is the extension installed?${c.reset}`);
            process.exit(2);
        }

        await this.testSchemaAndPermissions();

        const { pageUid, childUid } = await this.testPageOperations();
        const { contentUid } = await this.testContentOperations(pageUid);

        await this.testSearchOperations(pageUid);
        await this.testFileOperations();
        await this.testFileReferences(contentUid);
        await this.testTranslation(pageUid);
        await this.testBatchOperations(pageUid);
        await this.testRecordCreate(pageUid ?? 1);
        await this.testCache();
        await this.testBackendUserAndGroupOperations();
        await this.testLogOperations(pageUid);
        await this.testConditionalTools();
        await this.testDynamicTools(pageUid);
        await this.testMMRelationFields(pageUid);
        await this.testTypoScriptOperations(pageUid);
        await this.testWorkspaceOperations(pageUid);
        await this.testWorkspaceDeletes();
        await this.cleanupRecords(pageUid, childUid, contentUid);

        // Check for any tools that were discovered but not tested
        section('Coverage');
        const tested = new Set([
            ...this.passed.map(r => r.tool),
            ...this.failed.map(r => r.tool),
            ...this.skipped.map(r => r.tool),
        ]);
        const untested = [...this.availableTools].filter(t => !tested.has(t));
        if (untested.length > 0) {
            log(`  Untested tools (${untested.length}): ${untested.join(', ')}`);
        } else {
            log(`  All ${this.availableTools.size} discovered tools covered.`);
        }
    }

    printReport() {
        const total = this.passed.length + this.failed.length + this.skipped.length;

        log(`\n${c.bold}=== Results (${this.user}) ===${c.reset}`);
        log(`  Total:   ${total}`);
        log(`  ${c.green}Passed:  ${this.passed.length}${c.reset}`);
        log(`  ${c.red}Failed:  ${this.failed.length}${c.reset}`);
        log(`  ${c.yellow}Skipped: ${this.skipped.length}${c.reset}`);

        if (this.failed.length > 0) {
            log(`\n${c.bold}${c.red}Failed tools:${c.reset}`);
            for (const f of this.failed) {
                log(`  ${c.red}\u2717${c.reset} ${f.tool}: ${f.error}`);
            }
        }

        // GitHub Actions annotation format
        if (isCI && this.failed.length > 0) {
            for (const f of this.failed) {
                console.log(`::error title=MCP Tool Failed: ${f.tool}::${f.error}`);
            }
        }

        return this.failed.length === 0;
    }
}

// --- Entry point ---

async function main() {
    log(`${c.bold}=== TYPO3 MCP Server Integration Tests ===${c.reset}`);
    log(`TYPO3 path: ${TYPO3_PATH}`);

    const runner = new IntegrationTestRunner();

    try {
        await runner.connect();
        await runner.run();
    } catch (e) {
        log(`\n${c.red}Fatal error: ${e.message}${c.reset}`);
        if (e.stack) log(e.stack);
        await runner.disconnect();
        process.exit(2);
    }

    await runner.disconnect();

    // ---- Non-admin scenario on a separate connection ----
    log(`\n${c.bold}=== Non-Admin (editor) Scenario ===${c.reset}`);
    const editorRunner = new IntegrationTestRunner('editor');

    try {
        await editorRunner.connect();
        await editorRunner.runEditorScenario();
    } catch (e) {
        log(`\n${c.red}Fatal error in editor scenario: ${e.message}${c.reset}`);
        if (e.stack) log(e.stack);
        await editorRunner.disconnect();
        process.exit(2);
    }

    await editorRunner.disconnect();

    // ---- Non-admin with workspace access ----
    log(`\n${c.bold}=== Workspace Editor Scenario ===${c.reset}`);
    const workspaceRunner = new IntegrationTestRunner('workspace-editor');

    try {
        await workspaceRunner.connect();
        await workspaceRunner.runWorkspaceEditorScenario();
    } catch (e) {
        log(`\n${c.red}Fatal error in workspace editor scenario: ${e.message}${c.reset}`);
        if (e.stack) log(e.stack);
        await workspaceRunner.disconnect();
        process.exit(2);
    }

    await workspaceRunner.disconnect();

    // Each report is printed, whatever the ones before it say.
    const results = [runner, editorRunner, workspaceRunner].map((r) => r.printReport());
    process.exit(results.every(Boolean) ? 0 : 1);
}

main();
