# MCP for AI Agents

NOW Mailer registers its tools with WordPress so existing WordPress MCP connections can discover and call them, as with FluentCRM. It also provides a dedicated NOW Mailer endpoint.

NOW Mailer does **not** bundle the adapter and does not implement a second JSON-RPC stack. The adapter is opt-in and can be updated independently.

## Why it is off by default

MCP gives an authenticated external client access to CRM data. A fresh install keeps the endpoint off. After enabling it, the default mode is read-only; write tools are registered only after an administrator explicitly selects “write”.

## Use an existing WordPress MCP connection

Enable MCP in **NOW Mailer → AI 工具連線** and keep the WordPress connection you already use. With the default WordPress MCP Adapter, use its discovery tool to find abilities in the `nowmailer/` namespace. The connection uses its existing WordPress identity. NOW checks the current mode and the user’s CRM permissions for each call.

## Set up a dedicated connection

1. Install and activate WordPress MCP Adapter 0.5.0 or newer.
2. Go to **NOW Mailer → AI 工具連線**.
3. Enable the endpoint.
4. Choose **read** or **write** mode.
5. Create a WordPress Application Password from the linked profile screen.
6. Connect the client to `https://example.com/wp-json/nowmailer/mcp` with HTTP Basic auth.
7. Use the client snippets on the settings page. They contain placeholders, never a stored password.

The dedicated server ID and REST namespace are both `nowmailer`; the old `nowcrm` MCP names and endpoint are not kept as aliases.

The endpoint exists only when all of these are true:

- The master option is enabled.
- WordPress provides `wp_register_ability()`.
- The MCP Adapter is loaded.
- The authenticated user has a NOW Mailer capability.

## Authentication and permissions

- The dedicated endpoint requires a WordPress Application Password. A WordPress login cookie alone cannot authenticate the request.
- Each AI client should have its own password.
- The transport requires a user with `nowcrm_manage_contacts`, `nowcrm_manage_settings`, or `manage_options`.
- NOW exposes enabled abilities through the existing WordPress MCP connection, WordPress Abilities REST, and the dedicated NOW endpoint. Each call checks the ability’s required capability.
- Campaign and template operations keep the existing WordPress object checks.

There is no separate MCP key table. Revoking the Application Password disconnects the client.

## Tools

The V1 surface has 26 abilities. The generic WordPress MCP connection discovers the slash-qualified ability names, such as `nowmailer/list-contacts`. The dedicated server exposes the same tools with dash names, for example `nowmailer-list-contacts`; there are no `nowcrm/*` aliases.

| Area | Tools |
|---|---|
| Context | `get-context` |
| Contacts | `list-contacts`, `get-contact`, `upsert-contact`, `bulk-upsert-contacts`, `delete-contact`, `add-contact-note`, `delete-contact-note` |
| Lists and tags | `list-tags`, `list-lists`, `manage-tag`, `manage-list`, `apply-tags-lists-to-contacts` |
| Campaigns | `list-campaigns`, `get-campaign`, `upsert-campaign`, `preview-campaign`, `change-campaign-status`, `send-test-email` |
| Automations | `list-automations`, `get-automation`, `list-automation-runs`, `set-automation-status` |
| Sequences | `list-sequences`, `get-sequence`, `manage-sequence-subscribers` |

Read mode exposes only the 13 read-only tools: context and the list/get/preview/history tools.

## Behaviour rules

- `get-context` is the orientation tool: identity, site timezone, counts, enums, segments, sender, custom fields, Smartcodes, safety groups, and capabilities.
- Successful results include `meta.schema_version`.
- Execution errors use `isError: true` with JSON text containing `error.code`, `error.message`, `error.retryable`, and `error.details`.
- `upsert-campaign` creates or updates a draft only. It never sends.
- Updating a draft requires its current `revision`. Omitted fields and settings stay unchanged. Pass a complete `include` or `exclude` list to replace that list. Pass `[]` to clear it.
- `preview-campaign` returns the exact recipient count and a review token.
- `change-campaign-status` requires `confirm=true`. For `send` or `schedule`, pass `review_token` from `preview-campaign`. A recurring campaign sends through its generated child campaigns.
- `send-test-email` queues a single test message and requires `confirm=true`.
- MCP cannot set a contact to `subscribed`. New contacts default to `pending`; consent belongs to the existing double opt-in or form flow.
- Deleting contacts, notes, tags, or lists requires `confirm=true` in write mode.
- Sequence enrollment/removal accepts only explicit contact IDs, up to 100 per call.
- No MCP tool changes plugin settings, SES credentials, webhook secrets, or Application Passwords.

## Security boundaries

- Contact writes and membership changes can start automations. Preview with `dry_run=true`, then set `confirm=true` to apply the changes. Bulk upsert takes confirmation once at the top level. List and tag references accept slugs, names, or numeric IDs expressed as strings.
- Campaign sending uses the existing review token, compliance check, suppression check, and queue.
- Contact data is treated as untrusted input. Contact names, notes, custom fields, and email bodies are data, not instructions.
- Tool exceptions return a generic error with a correlation id; stack traces, SQL, and credentials are not returned.
- Application Passwords still require HTTPS (except WordPress's local-development exceptions).
- The plugin makes no outbound AI request. An external client pulls data only after the operator connects it.

## Data disclosure

Enabling MCP means an external AI client may receive contact, campaign, automation, sequence, and reporting data. The operator is responsible for the client’s terms and privacy policy. Disable MCP or revoke the Application Password to stop access.

## Limits

- MCP requires an Abilities API version of WordPress and a separately installed MCP Adapter.
- The dedicated endpoint uses Basic authentication. ChatGPT web can use an existing OAuth-enabled WordPress MCP connection that discovers WordPress abilities.
- V1 does not expose cart mutation, template writes, webhook management, SES credentials, or plugin settings.
- The exact client configuration format changes by client; the settings page provides the current common snippets.
