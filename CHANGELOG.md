# Changelog

Notable changes to `yotech-ai/twill-cms-ai-assistant`. Releases before 1.3.0 are described on the [GitHub releases page](https://github.com/Yotech-AI/Twill-AI-Assistant/releases).

## 1.5.0 (unreleased)

### Added

- **Images and links on repeater items.** An item of an inline repeater takes its own `medias` and `browsers` in `create_content` and `update_content`, at any depth, also inside a nested block editor. They are checked against the repeater of the block they are sent in, so two blocks can each have a repeater `items` with different fields.
- **`list_blocks` describes a repeater like a block**, with `media_roles`, `browsers`, `repeaters` and `nested_editors` next to its `fields`.
- **`list_blocks` gives the options of select, radio, checkbox and multi-select fields** as `{"value": ..., "label": "..."}`, in the form's order and with the value's own type. Options from a closure are listed too; one that throws leaves them out. An option that can't be chosen has `"selectable": false`, and a field with more than 250 options lists the first 250 plus `options_total`.
- The tool descriptions and prompts tell the model that `options` are a field's only valid values, and that a repeater item takes its own images and links.

### Changed

- In a repeater, a media or browser field is no longer listed under `fields`: it is under that repeater's `media_roles` or `browsers`. A file field there has the same note as in a block: it can't be set yet.
- A browser a repeater doesn't have is refused, with the names it does have. Before, every link on a repeater item was dropped without a word.
- A nested block editor inside a repeater only takes the blocks its form allows, like one inside a block.
- A link is stored under the target's morph class, as Twill's own admin does. On a site without a morph map that is the class name, as before.

### Fixed

- Every option in `list_blocks` was empty. A `Wysiwyg` field's editor settings are no longer listed as its options.
- Sending the blocks of `get_content` back removed the internal link of every repeater item, and failed on a repeater inside a repeater.
- On a site with a morph map, links that `get_content` returned were refused, so an entry with a linked entry of its own could not be updated at all.
- A link in a block that the entry already has is kept when its target is in the trash, instead of failing the update.
- Fields inside `Columns` were missing from `list_blocks`.
- A nested block editor whose form names no blocks, or names them by class, refused every block. It now takes the ones Twill's admin offers.

## 1.4.0 (2026-11-13)

### Added

- **Self-service MCP connectors.** A Twill user connects any AI app (Claude, ChatGPT, Mistral Le Chat or another MCP client) with only `https://<site>/mcp/twill`. The app registers itself, the user logs in to Twill and approves, and that approval registers the connector, with a Twill user of its own for attribution. Config: `twill-ai.mcp.self_service` (`TWILL_AI_MCP_SELF_SERVICE`, default `true`) and `twill-ai.mcp.allowed_redirect_hosts` (default `null`, any app).
- **A Connectors page** under Twill AI, for users who may approve. It lists every connector with the host its access goes to, who approved it and when (or "artisan"), its last use and live tokens. It has Revoke, and "Add an app by hand" for an app that can't register itself.
- `mcp:doctor` shows self-service, the allowed apps and the apps waiting for approval.

### Changed

- With self-service on, only users who pass Twill's edit gate may approve a connector. A view-only user is asked to get an editor or admin.
- The approval screen shows the name the app gave itself, where its access goes and what it may do.
- With self-service on, `/oauth/register` accepts only the redirect URIs OAuth 2.1 allows: https, http on a loopback address, or a private-use scheme, all plain ASCII. Anything else gets `invalid_redirect_uri`. The endpoint is shared with the host application, so this applies to its own MCP clients too. A host's own `mcp.custom_schemes` list still decides which private-use schemes register.
- A connector app that asks on Passport's own `/oauth/authorize` is sent to the connector's screen, so a host's customer login can never approve one. On the old setup (`passport.guard` = `twill_users`) Passport's screen stays, with the same checks as the connector's.
- Approving an app that registered itself revokes the tokens it was given before it was a connector.
- The approval screens can't be shown in a frame (`X-Frame-Options: DENY`, `frame-ancestors 'none'`), and their buttons read Approve and Deny.
- `update_content` never changes which languages are active; `locales` in an update payload is ignored. A block id that an earlier update replaced is refused with a request to read the entry again.

### Fixed

- `update_content` replaced a translated field as a whole, so a payload with only `en` cleared `nl` and `de`. Every locale the payload leaves out now keeps its text, also in blocks sent with their `id`, and a locale sent as `""` or `null` is cleared.

### Upgrading from 1.3

```bash
composer update yotech-ai/twill-cms-ai-assistant
php artisan migrate
php artisan route:cache   # only if you cache routes
```

- The migration adds two nullable columns to `mcp_clients`: who approved a connector, and when.
- Self-service is on by default, so Twill editors can connect apps right after the update. If you published `config/twill-ai.php`, add `'self_service' => env('TWILL_AI_MCP_SELF_SERVICE', true)` and `'allowed_redirect_hosts' => null` to its `mcp` section, or the env variable is never read.
- Existing connectors and their tokens keep working; the Connectors page lists them as approved by "artisan". Tokens an app got before it was registered, which the endpoint refused in 1.3, are revoked when an editor approves it.
- If you published the package's views, compare your `mcp/authorize.blade.php` with the package's: the new approval details are only in the package's copy. Its forms are unchanged.

## 1.3.0 (2026-11-12)

### Added

- laravel/ai 0.11 support, alongside 0.3 and 0.10.
- The MCP connector runs its own OAuth authorization server: its own approval screen at `/twill-ai/oauth/authorize` (`twill-ai.mcp.oauth_prefix`), behind the CMS login, and its own discovery documents. A host's own OAuth setup is left alone.
- `mcp:doctor` follows the sign-in chain the way Claude does.

### Changed

- `passport.guard` no longer has to be `twill_users`.
- `mcp:client-create` binds clients to the CMS user provider, so other Passport guards refuse their tokens.
- Composer refuses untested laravel/mcp and Passport versions.

### Fixed

- A host that calls `Mcp::oauthRoutes()` itself keeps its `POST /oauth/register` and the rate limit on it.
