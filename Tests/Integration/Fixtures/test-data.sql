-- TYPO3 MCP Server Integration Test Fixtures
-- Creates minimal test data needed for integration tests.
-- Most test data is created dynamically by the test runner via MCP tools.

-- Ensure root page exists and is marked as site root
INSERT INTO pages (uid, pid, title, doktype, slug, is_siteroot, hidden, deleted, crdate, tstamp)
VALUES (1, 0, 'Root Page', 1, '/', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE title = 'Root Page', is_siteroot = 1, hidden = 0, deleted = 0;

-- Ensure default file storage exists (fileadmin/)
INSERT INTO sys_file_storage (uid, pid, name, driver, configuration, is_online, is_default, is_browsable, is_public, is_writable, crdate, tstamp)
VALUES (
    1, 0, 'fileadmin/ (auto-created)', 'Local',
    '<?xml version="1.0" encoding="utf-8" standalone="yes" ?>\n<T3FlexForms>\n<data>\n<sheet index="sDEF">\n<language index="lDEF">\n<field index="basePath"><value index="vDEF">fileadmin/</value></field>\n<field index="pathType"><value index="vDEF">relative</value></field>\n</language>\n</sheet>\n</data>\n</T3FlexForms>',
    1, 1, 1, 1, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
)
ON DUPLICATE KEY UPDATE is_online = 1, is_writable = 1;

-- Ensure a test workspace exists (only takes effect when typo3/cms-workspaces is installed
-- and the sys_workspace table has been created by extension setup).
-- The test runner skips workspace tests if this insert is a no-op.
INSERT IGNORE INTO sys_workspace (uid, pid, title, deleted, tstamp)
VALUES (1, 0, 'Integration Test', 0, UNIX_TIMESTAMP());

-- Reset the admin's workspace to live so each test run starts in a known state
-- (workspace_switch persists to be_users.workspace_id).
UPDATE be_users SET workspace_id = 0 WHERE username = 'admin';

-- ============================================================================
-- Non-admin (editor) scenario fixtures
-- ============================================================================

-- Editor group: read access to pages/tt_content/sys_redirect, webmount on the root page (uid 1).
INSERT INTO be_groups (uid, pid, title, tables_select, tables_modify, db_mountpoints, deleted, hidden, crdate, tstamp)
VALUES (10, 0, 'Integration Editors', 'pages,tt_content,sys_redirect', 'pages,tt_content', '1', 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE
    title = 'Integration Editors',
    tables_select = 'pages,tt_content,sys_redirect',
    tables_modify = 'pages,tt_content',
    db_mountpoints = '1',
    deleted = 0, hidden = 0;

-- Editor user. The password is never used: mcp:server bootstraps the backend user by username.
INSERT INTO be_users (uid, pid, username, password, admin, usergroup, deleted, disable, crdate, tstamp)
VALUES (10, 0, 'editor', 'locked-no-password-login', 0, '10', 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE usergroup = '10', admin = 0, deleted = 0, disable = 0, workspace_id = 0;

-- Give the editor group SHOW rights on the mounted tree (root + fixture page below it).
UPDATE pages SET perms_userid = 1, perms_groupid = 10, perms_group = 31 WHERE uid = 1;

INSERT INTO pages (uid, pid, title, doktype, slug, hidden, deleted, perms_userid, perms_groupid, perms_group, perms_everybody, crdate, tstamp)
VALUES (80, 1, 'Editor Visible Page', 1, '/editor-visible', 0, 0, 1, 10, 31, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE title = 'Editor Visible Page', pid = 1, hidden = 0, deleted = 0, perms_groupid = 10, perms_group = 31, perms_everybody = 0;

-- A page tree OUTSIDE the editor's webmount whose ACL nevertheless grants SHOW to everybody.
-- The MCP read paths must still refuse it: ACL alone is not enough without webmount containment.
INSERT INTO pages (uid, pid, title, doktype, slug, hidden, deleted, perms_userid, perms_groupid, perms_group, perms_everybody, crdate, tstamp)
VALUES
    (90, 0, 'Outside Mount Root', 1, '/outside-mount', 0, 0, 1, 0, 0, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
    (91, 90, 'Outside Mount Page', 1, '/outside-mount/page', 0, 0, 1, 0, 0, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE hidden = 0, deleted = 0, perms_everybody = 1;

-- Root-level redirect (sys_redirect is a rootLevel table — every row lives at pid 0).
-- The editor must be able to list it through the pid-0 allowance of the page read constraint.
INSERT IGNORE INTO sys_redirect (uid, pid, source_host, source_path, target, deleted, disabled, createdon, updatedon)
VALUES (900, 0, '*', '/integration-fixture-redirect', 'https://example.com/', 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());

-- Editor filemount: confines the editor to fileadmin/user_upload/ within storage 1.
-- The folders themselves are created by setup-typo3.sh; core silently drops a filemount whose
-- folder does not exist, which would leave the editor unrestricted and mask the test.
INSERT INTO sys_filemounts (uid, pid, title, identifier, read_only, hidden, deleted, sorting, tstamp)
VALUES (10, 0, 'Editor Uploads', '1:/user_upload/', 0, 0, 0, 1, UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE title = 'Editor Uploads', identifier = '1:/user_upload/', read_only = 0, hidden = 0, deleted = 0;

-- Attach the mount to the editor group and grant the file operations the scenario exercises.
UPDATE be_groups
SET file_mountpoints = '10',
    file_permissions = 'readFolder,writeFolder,addFolder,renameFolder,moveFolder,copyFolder,deleteFolder,readFile,writeFile,addFile,renameFile,replaceFile,moveFile,copyFile,deleteFile'
WHERE uid = 10;

-- ============================================================================
-- Workspace editor scenario fixtures
-- ============================================================================

-- A second editor who may use live and the test workspace. Separate from "editor", who has no
-- workspace access at all and covers core's "no workspace" state.
INSERT INTO be_groups (uid, pid, title, workspace_perms, pagetypes_select, deleted, hidden, crdate, tstamp)
VALUES (11, 0, 'Integration Workspace Editors', 1, '1', 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE workspace_perms = 1, pagetypes_select = '1', deleted = 0, hidden = 0;

INSERT INTO be_users (uid, pid, username, password, admin, usergroup, deleted, disable, crdate, tstamp)
VALUES (11, 0, 'workspace-editor', 'locked-no-password-login', 0, '10,11', 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE usergroup = '10,11', admin = 0, deleted = 0, disable = 0, workspace_id = 0;

UPDATE sys_workspace SET members = 'be_users_11', custom_stages = 1 WHERE uid = 1;

-- A workspace the member does not belong to.
INSERT INTO sys_workspace (uid, pid, title, deleted, tstamp)
VALUES (2, 0, 'Foreign Workspace', 0, UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE members = '', adminusers = '', deleted = 0;

-- A stage between "editing" and "ready to publish"; the member is not responsible for it.
INSERT INTO sys_workspace_stage (uid, pid, title, parentid, sorting)
VALUES (1, 0, 'Review', 1, 1)
ON DUPLICATE KEY UPDATE parentid = 1, deleted = 0, responsible_persons = NULL;

-- Inside the mount and the site, but without any grant for the editors.
INSERT INTO pages (uid, pid, title, doktype, slug, hidden, deleted, perms_userid, perms_groupid, perms_group, perms_everybody, crdate, tstamp)
VALUES (93, 1, 'Page Without Editor Access', 1, '/no-editor-access', 0, 0, 1, 0, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE pid = 1, hidden = 0, deleted = 0, perms_groupid = 0, perms_group = 0, perms_everybody = 0;

-- SHOW (1) + EDIT (2) + CONTENT_EDIT (16), but not DELETE (4).
INSERT INTO pages (uid, pid, title, doktype, slug, hidden, deleted, perms_userid, perms_groupid, perms_group, perms_everybody, sorting, crdate, tstamp)
VALUES (81, 1, 'Editable Undeletable Page', 1, '/editable-undeletable', 0, 0, 1, 10, 19, 0, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE title = 'Editable Undeletable Page', pid = 1, hidden = 0, deleted = 0, perms_groupid = 10, perms_group = 19, perms_everybody = 0;
