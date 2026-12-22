# Changelog

Notable changes to `yotech-ai/twill-cms-ai-assistant`. Releases before 1.3.0 are described on the [GitHub releases page](https://github.com/Yotech-AI/Twill-AI-Assistant/releases).

## 1.6.0 (unreleased)

### Added

- **laravel/mcp 1.x support**, from 1.2.1, alongside 0.9 and 0.5.9. The connector then also serves clients on MCP protocol `2026-07-28` (`server/discover`), next to those that open with `initialize`. Composer still refuses 1.0.0 up to 1.2.0, which security advisories cover, and the untested 0.6 to 0.8.
- On laravel/mcp 1.x, the connector's endpoint accepts requests from the origins of Claude, ChatGPT and Mistral Le Chat. laravel/mcp's new `Origin` check refuses them otherwise. It applies to the connector only; your own MCP servers keep laravel/mcp's rule.

### Changed

- The endpoint's 401 always names the connector's own discovery document, also on a site that points laravel/mcp's 401 somewhere else (possible from laravel/mcp 1.3).
- `mcp:doctor` checks the sign-in chain with Claude's `Origin`, and shows the HTTP status when the chain is broken.

### Upgrading from 1.5

```bash
composer update yotech-ai/twill-cms-ai-assistant
```

A site that stays on laravel/mcp 0.9 or 0.5 has nothing else to do. There are no migrations and no new config keys.

To move to laravel/mcp 1.x, which clears the security advisories for laravel/mcp, run this after the update above. 1.5 refuses laravel/mcp 1.x, so the order matters:

```bash
composer require laravel/mcp:^1.2.1 -W
php artisan route:cache   # only if you cache routes
php artisan mcp:doctor
```

- A connected Claude doesn't have to connect again: its access and refresh tokens keep working, and so do other connected apps.
- On laravel/mcp 1.x, an app that sends an `Origin` of its own and isn't Claude, ChatGPT or Le Chat gets a 403 until you add that origin to `allowed_origins` in `config/mcp.php`.
- If the site has an MCP server of its own, read laravel/mcp's [upgrade guide](https://github.com/laravel/mcp/blob/main/UPGRADE.md) for it too.

## 1.5.0 (2026-12-22)

### Added

- **Files in blocks.** A block, a nested block and a repeater item take `files` next to `medias` in `create_content` and `update_content`: `{"icon": [12]}`, stored under the app's default locale, or `{"icon": {"en": [12], "nl": [13]}}` per language. An unknown role is refused with the roles the block has, an id that isn't in the file library is refused, and a role in the wrong section is refused with the right one.
- **`search_files`**, a read-only tool in the admin chat and the MCP connector: the site's file library by filename, newest first, 12 per page, with `id`, `filename`, `size` and `url`. Nothing can be uploaded. The connector now has nine tools, twelve with the SEO Suite.
- **`list_blocks` lists a block's and a repeater's file fields** under `file_roles`, as `{"name": "icon", "max": 1}`. A role that isn't in `twill.block_editor.files` has a note that Twill doesn't save it until the site adds it there.
- **`get_content` returns the `files` of every block**, per role and language, with `id` and `filename`.
- **Custom texts of images.** `get_content` returns an image's own alt text, caption and video URL in one place as `metadatas`, and `create_content` and `update_content` take them: `{"id": 55, "metadatas": {"altText": "..."}}`.
- **Images and links on repeater items.** An item of an inline repeater takes its own `medias` and `browsers` in `create_content` and `update_content`, at any depth, also inside a nested block editor. They are checked against the repeater of the block they are sent in, so two blocks can each have a repeater `items` with different fields.
- **`list_blocks` describes a repeater like a block**, with `media_roles`, `browsers`, `repeaters` and `nested_editors` next to its `fields`.
- **`list_blocks` gives the options of select, radio, checkbox and multi-select fields** as `{"value": ..., "label": "..."}`, in the form's order and with the value's own type. Options from a closure are listed too; one that throws leaves them out. An option that can't be chosen has `"selectable": false`, and a field with more than 250 options lists the first 250 plus `options_total`.
- The tool descriptions and prompts tell the model that `options` are a field's only valid values, and that a repeater item takes its own images, files and links.

### Changed

- In a repeater, a media or browser field is no longer listed under `fields`: it is under that repeater's `media_roles` or `browsers`. A file field is under `file_roles`, in a block and in a repeater.
- **A block keeps what a payload doesn't mention.** For a block sent with its `id`, `medias`, `files` or `browsers` that are left out stay, and so does one role, browser or language left out of them. Before, leaving them out removed them. An empty list now is what removes something. A block without an id is new, and `children` is still the full list.
- **Images per language.** With `twill.media_library.translated_form_fields` on, `get_content` returns `medias` as an object per language, `{"cover": {"en": [...], "nl": [...]}}`, for blocks and for the entry itself, and payloads take that shape. A plain list still works: it is stored under the app's default locale and replaces the role. With the setting off nothing changes, and an object per language is refused.
- A browser a repeater doesn't have is refused, with the names it does have. Before, every link on a repeater item was dropped without a word.
- A nested block editor inside a repeater only takes the blocks its form allows, like one inside a block.
- A link is stored under the target's morph class, as Twill's own admin does. On a site without a morph map that is the class name, as before.

### Fixed

- `update_content` removed every file from the blocks it rebuilt, also when it only changed a text.
- `update_content` removed the entry's own files, whatever it was asked to change. It never touches them now.
- On a site with images per language, an update stored every language's image under one language.
- An update dropped an image's custom alt text, caption and video URL, and its crops when only its id was sent. An image that is already in the role now keeps them.
- `imageAsArray()` failed on an image the assistant had set, because its custom texts were stored as an empty list. Such an image is repaired when its block or role is saved again.
- Every option in `list_blocks` was empty. A `Wysiwyg` field's editor settings are no longer listed as its options.
- Sending the blocks of `get_content` back removed the internal link of every repeater item, and failed on a repeater inside a repeater.
- On a site with a morph map, links that `get_content` returned were refused, so an entry with a linked entry of its own could not be updated at all.
- A link in a block that the entry already has is kept when its target is in the trash, instead of failing the update.
- Fields inside `Columns` were missing from `list_blocks`.
- A nested block editor whose form names no blocks, or names them by class, refused every block. It now takes the ones Twill's admin offers.

### Upgrading from 1.4

```bash
composer update yotech-ai/twill-cms-ai-assistant
php artisan queue:restart
```

- Update this package only, as above. Composer may refuse a full `composer update` while the site has a laravel/mcp below 1.2.1, because of a security advisory.
- There are no migrations and no new config keys.
- Restart the queue worker, or the admin chat keeps running the old tools.
- Every `Files` field in a block needs its role in `twill.block_editor.files`, or Twill doesn't save it. `list_blocks` says which roles are missing.
- Refresh the connector in the AI app (or remove it and add it again), so it sees `search_files`.
- Leaving a block's `medias`, `files` or `browsers` out of an update now keeps them. An integration that relied on leaving them out to remove them has to send an empty list.
- On a site with `twill.media_library.translated_form_fields` on, `medias` in `get_content` is now an object per language. Payloads with a plain list keep working.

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
