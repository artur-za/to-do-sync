# Flodo Open MCP — API key, no OAuth

The endpoint lives on the existing Flodo Open server and uses the same database and sync revisions as Mac/Mini App. There is no second task store and no extra always-running process.

- SSH: `https://DOMAIN/index.php?route=mcp` (retain any deployment subdirectory).
- Vercel: `https://DOMAIN/api/index.php?route=mcp`; the normal `/index.php` rewrite also works.
- Transport: stateless Streamable HTTP, POST JSON-RPC. The server answers JSON; authenticated GET/DELETE return 405 (no SSE stream/session state).
- Auth: `Authorization: Bearer <MCP_API_KEY>`. Alternatively `X-API-Key`; sending both headers is rejected. Keys in URLs are not accepted.
- Supported protocol versions: 2024-11-05, 2025-03-26, 2025-06-18. A newer initialize negotiates 2025-06-18. Subsequent unsupported MCP-Protocol-Version headers return 400.
- Missing/bad/revoked key → 401. A supplied foreign Origin → 403. A valid notification → 202 without a body. Notifications cannot execute mutating tools.

## Issue, inspect and revoke keys

Use the provided CLI on the server. It stores only a SHA-256 hash of a random 256-bit secret, plus key ID, label, scope and creation time in the existing private database. No schema migration or new database is needed. Keys do not expire automatically; revoke by ID immediately when needed.

For an installer-managed SSH deployment, `mcp-key.php` is in the private root:

```sh
umask 077
php /PRIVATE/mcp-key.php create 'My AI client' > /PRIVATE/new-mcp-key.json
php /PRIVATE/mcp-key.php create 'Read-only client' --read-only > /PRIVATE/new-readonly-key.json
php /PRIVATE/mcp-key.php list
php /PRIVATE/mcp-key.php revoke KEY_ID
```

`create` intentionally refuses to print a secret into a TTY. Consume its output privately, never in chat/logs. `list` exposes only metadata, not keys or hashes. The plaintext key is available only in the creation output; if it is lost, issue a replacement and revoke the old ID.

For an existing installation, keep config/data intact and specify both paths:

```sh
php deploy/mcp-key.php --config /PRIVATE/config.php --source /PRIVATE/src create 'My AI client' > /PRIVATE/new-mcp-key.json
```

On Vercel run this CLI in an authorized environment with the existing Production DB connection and config.vercel.php, retaining the required app environment values. Do not put the creation command behind a public HTTP endpoint. Database migrations must preserve `mcp-key:*` meta rows. A separate key can be issued for each client; no key grants access to billing, SSH or Telegram credentials.

## Connect a client

Choose Streamable HTTP, use the endpoint above, select API-key/Bearer auth, and paste only the `api_key` value from the private creation output into the client's credential field. No OAuth sign-in or discovery endpoint is required.

For clients with JSON configuration and literal HTTP headers (store the resulting filled configuration privately):

```json
{
  "mcpServers": {
    "flodo-open": {
      "url": "https://DOMAIN/index.php?route=mcp",
      "headers": {"Authorization": "Bearer <MCP_API_KEY>"}
    }
  }
}
```

Check your client's secret/environment substitution syntax before replacing the placeholder; it differs between clients. Never commit a filled config.

To build a private portable plugin with API-key connection metadata and no packaged credentials:

```sh
python3 deploy/mcp-plugin.py --endpoint 'https://DOMAIN/index.php?route=mcp' --output /tmp/flodo-open-plugin
```

The output ZIP includes Agent Plugins 1.0 manifests, a skill and icon. OpenAI auth metadata is `auth.type=api_key`, `headerScheme=bearer`. Saving/importing a plugin is separate from entering its API key; a successful archive upload does not prove a client is authenticated.

## Tools and integrity

Read-only keys expose `get_board`, `list_tasks`, `get_task`, `list_lists`. Full keys also expose `create_task`, `update_task`, `move_task`, `complete_task`, `reopen_task`, `delete_task`, `restore_task`, `create_list`, `update_list` (13 tools total).

- Read by UUID and use the returned current `version` as `expected_version` when changing an existing record. A concurrent edit returns `isError: true`, `error: version_conflict` without applying any part of the write.
- Keys are rechecked under the write transaction so a concurrent revocation cannot authorize a late write.
- Create without a date/column defaults to Later; the deadline chooses a column only on creation. Explicit bucket wins. Existing columns are user-owned; dates never move them.
- For safe creation retries supply a stable task_id/list_id. An identical record returns the existing version; a different record with that UUID is refused. The server does not blindly retry non-idempotent creates.
- Delete writes a sync tombstone and stores a recoverable copy in the conflict archive (`mcp-undo-task`). Restore requires its exact deletion version. Restoring does not re-pin the task. Other unrelated records are not modified.
- Note edits preserve separate `images`; modifying a plain note replaces legacy noteData formatting. Image bytes/RTFD are omitted from ordinary results. `get_task(include_images=true)` returns image content blocks.
- List results truncate notes over 1,000 characters and flag note_truncated; get_task returns the full note. Use limit/offset; default list_tasks excludes done tasks.
- MCP does not send Telegram messages directly. Reminders and daily Today remain handled by the existing minute scheduler.

## Tests

```sh
php server/tests/mcp.php
python3 -m unittest discover -s deploy/tests -v
```

The PHP suite covers scoped keys, revocation, protocol handling, notifications, version conflicts, rollback, column ownership, images and recoverable deletion. HTTP integration tests cover the real installed route, key separation from Mac sync, Origin, version headers and read-only access. CI also runs the suite on a real isolated PostgreSQL instance.

Official SDK verification:

```sh
npm ci --prefix mcp
# Supply FLODO_MCP_URL and FLODO_MCP_API_KEY through your secure environment.
node mcp/smoke.mjs --read-only
# Full smoke test creates and deletes only its own disposable task:
node mcp/smoke.mjs
```

Never print the environment or creation output. Verification of the live endpoint should report statuses only, not private task contents.
