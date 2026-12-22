<?php

namespace TwillAi\Services;

use A17\Twill\Models\Contracts\TwillModelContract;
use A17\Twill\Models\Media;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use TwillAi\Exceptions\TwillAiException;

/**
 * Converts an agent-facing payload into the exact $fields array Twill's
 * ModuleRepository::create()/update() expects (a CMS form submit).
 *
 * SAFETY INVARIANTS (hard-coded, not prompt-based):
 *  - created entries are ALWAYS drafts (published = false);
 *  - updates NEVER change publish state (the key is stripped);
 *  - publish dates, deletion flags and unknown keys are rejected/stripped;
 *  - only registry-whitelisted modules/fields/editors/blocks are accepted.
 */
class PayloadBuilder
{
    /** Fake frontend ids for new blocks; far above any real auto-increment. */
    protected const NEW_BLOCK_ID_BASE = 900000000;

    /** @var array<int, string> */
    protected array $errors = [];

    protected int $blockIdSequence = 0;

    protected int $blockCount = 0;

    /**
     * When true, every block is given a fresh synthetic id so the repository
     * replaces the whole block tree (delete old, create new) instead of
     * diffing. Updates use this: Twill 3.5.x infinite-loops when an update
     * payload mixes kept (real-id) and new (synthetic-id) sibling blocks, so
     * we never hand it that mix.
     */
    protected bool $useFreshBlockIds = false;

    /**
     * The entry's stored blocks by id, on an update only, so a block the
     * payload sends with its id can keep the locales it does not send.
     *
     * @var array<int, array{type: string, child_key: ?string, content: array<string, mixed>}>
     */
    protected array $storedBlocks = [];

    /**
     * The links the entry's stored blocks have, on an update that sends
     * blocks: browser name => "<endpointType>#<id>" => true. What get_content
     * returned is accepted back as it is, also when the linked entry is in the
     * trash or the browser's form does not say which model it links to.
     *
     * @var array<string, array<string, true>>
     */
    protected array $storedLinks = [];

    protected bool $updating = false;

    public function __construct(
        protected ModuleRegistry $registry,
        protected BlockSchemaService $blockSchema,
        protected ContentSerializer $serializer,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function buildForCreate(string $moduleKey, array $payload): array
    {
        $this->storedBlocks = [];
        $this->storedLinks = [];
        $this->updating = false;

        $fields = $this->build($moduleKey, $payload, existing: null, freshBlockIds: true);

        // The one rule that can never be broken: the agent only creates drafts.
        $fields['published'] = false;

        return $fields;
    }

    /**
     * Merges the partial agent payload on top of the entry's current state so
     * Twill's full-form semantics never delete untouched content.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function buildForUpdate(string $moduleKey, TwillModelContract $entry, array $payload): array
    {
        $this->assertOnlyKnownSections($payload);

        $current = $this->serializer->toPayload($moduleKey, $entry);
        $translated = $this->registry->modelInstance($moduleKey)->translatedAttributes ?? [];

        // Always re-send fields plus the cheap id-array relations (browsers,
        // sync): Twill's handlers wipe these when absent, and re-sending
        // current state merged with the agent's changes keeps the untouched
        // ones intact (idempotent — no churn).
        $merged = [
            'fields' => array_merge($current['fields'], $this->keepUnsentLocales(Arr::get($payload, 'fields', []), $current['fields'], $translated)),
            'browsers' => array_merge($current['browsers'], Arr::get($payload, 'browsers', [])),
            'sync' => array_merge($current['sync'], Arr::get($payload, 'sync', [])),
        ];

        // Heavy sections (blocks, medias) are rebuilt ONLY when the agent
        // actually sends them; otherwise the repository leaves them untouched
        // (see UpdateContent's ignore list) — so a fields-only update never
        // re-validates or churns the block tree. When blocks ARE sent, send
        // the full set per editor (merged with current).
        if (array_key_exists('blocks', $payload)) {
            $merged['blocks'] = array_merge($current['blocks'], $payload['blocks']);
        }

        if (array_key_exists('medias', $payload)) {
            $merged['medias'] = array_merge($current['medias'], $payload['medias']);
        }

        $this->storedBlocks = $this->storedBlocksOf($entry);
        $this->storedLinks = array_key_exists('blocks', $payload) ? $this->storedLinksOf(array_keys($this->storedBlocks)) : [];
        $this->updating = true;

        // Which locales are active is the editor's call, like publishing, so
        // an update keeps every locale's active flag whatever the payload
        // says: an echoed "locales" from get_content or a create example
        // must not switch a language on or off.
        $fields = $this->build($moduleKey, $merged, existing: $entry, freshBlockIds: true, activeLocales: $current['locales']);

        // Updates never touch the publish state.
        unset($fields['published']);

        return $fields;
    }

    /**
     * Heavy sections (blocks, medias) the agent did NOT send on an update; the
     * repository should leave these untouched instead of wiping them.
     *
     * @param  array<string, mixed>  $payload
     * @return array<int, string>
     */
    public function untouchedSections(array $payload): array
    {
        return array_values(array_filter(
            ['blocks', 'medias'],
            fn (string $section) => ! array_key_exists($section, $payload),
        ));
    }

    /**
     * A translated field keeps the stored value of every locale the payload
     * does not send. Twill fills a missing locale with null, so without this
     * an English-only update wiped every other language. A locale sent as
     * null or "" is still cleared.
     *
     * @param  array<string, mixed>  $stored
     * @param  array<int, string>  $translated
     */
    protected function keepUnsentLocales(mixed $sent, array $stored, array $translated): mixed
    {
        if (! is_array($sent)) {
            return $sent;
        }

        foreach ($sent as $name => $value) {
            if (in_array($name, $translated, true) && is_array($value) && is_array($stored[$name] ?? null)) {
                $sent[$name] = array_replace($stored[$name], $value);
            }
        }

        return $sent;
    }

    /**
     * @return array<int, array{type: string, child_key: ?string, content: array<string, mixed>}>
     */
    protected function storedBlocksOf(TwillModelContract $entry): array
    {
        if (! method_exists($entry, 'blocks')) {
            return [];
        }

        return $entry->blocks()->get()->mapWithKeys(fn ($block) => [(int) $block->id => [
            'type' => (string) $block->type,
            'child_key' => $block->child_key,
            'content' => (array) $block->content,
        ]])->all();
    }

    /**
     * @param  array<int, int>  $blockIds
     * @return array<string, array<string, true>>
     */
    protected function storedLinksOf(array $blockIds): array
    {
        $blockModel = twillModel('block');
        $links = [];

        $rows = DB::table(config('twill.related_table', 'twill_related'))
            ->where('subject_type', (new $blockModel)->getMorphClass())
            ->whereIn('subject_id', $blockIds)
            ->get(['browser_name', 'related_type', 'related_id']);

        foreach ($rows as $row) {
            $links[$row->browser_name][$row->related_type.'#'.$row->related_id] = true;
        }

        return $links;
    }

    /**
     * The block counterpart of keepUnsentLocales(), for a block the payload
     * sends with the id get_content gave it. Only this entry's own blocks of
     * the same kind match; anything else is a new block and gets only what it
     * sends. A translated field the block leaves out keeps all its locales.
     *
     * @param  array<string, mixed>  $content
     * @param  array<int, string>  $kinds  stored block types this node may match
     * @param  array<int, string>  $locales
     * @return array<string, mixed>
     */
    protected function keepUnsentBlockLocales(array $content, mixed $id, array $kinds, array $locales): array
    {
        $stored = is_int($id) || (is_string($id) && ctype_digit($id))
            ? ($this->storedBlocks[(int) $id] ?? null)
            : null;

        if ($stored === null || ! in_array($stored['type'], $kinds, true)) {
            return $content;
        }

        foreach ($stored['content'] as $field => $value) {
            if (! $this->isStoredLocaleMap($value, $locales)) {
                continue;
            }

            // {} sends no locale, so every locale keeps its text, as it does
            // for a translated field on the entry itself.
            if (! array_key_exists($field, $content)) {
                $content[$field] = $value;
            } elseif ($content[$field] === [] || $this->isLocaleMap($content[$field], $locales)) {
                $content[$field] = array_replace($value, $content[$field]);
            }
        }

        return $content;
    }

    /**
     * Refuse a block id that is no block at all any more. Every update gives
     * the tree fresh ids, so an id from an earlier read, sent again by a retry
     * or by a second update built from the same get_content, would otherwise
     * make that block new and silently drop the locales it does not send.
     * Another entry's block id is still just ignored.
     */
    protected function assertCurrentBlockId(mixed $id, string $path): void
    {
        if (! $this->updating || ! (is_int($id) || (is_string($id) && ctype_digit($id)))) {
            return;
        }

        $id = (int) $id;

        if ($id >= self::NEW_BLOCK_ID_BASE || isset($this->storedBlocks[$id])) {
            return;
        }

        if (twillModel('block')::query()->whereKey($id)->exists()) {
            return;
        }

        $this->errors[] = "\"{$path}\" has block id {$id}, which no longer exists: block ids change with every update. Call get_content again and send the ids it returns.";
    }

    /**
     * @param  array<int, string>  $locales
     */
    protected function isLocaleMap(mixed $value, array $locales): bool
    {
        return is_array($value)
            && $value !== []
            && ! array_is_list($value)
            && array_diff(array_keys($value), $locales) === [];
    }

    /**
     * A stored translated value may still hold a locale the site no longer
     * uses; one of its keys being a current locale is enough.
     *
     * @param  array<int, string>  $locales
     */
    protected function isStoredLocaleMap(mixed $value, array $locales): bool
    {
        return is_array($value)
            && $value !== []
            && ! array_is_list($value)
            && array_intersect(array_keys($value), $locales) !== [];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<int, string>|null  $activeLocales  kept as given instead of read from the payload
     * @return array<string, mixed>
     */
    protected function build(string $moduleKey, array $payload, ?TwillModelContract $existing, bool $freshBlockIds = false, ?array $activeLocales = null): array
    {
        $this->errors = [];
        $this->blockIdSequence = 0;
        $this->blockCount = 0;
        $this->useFreshBlockIds = $freshBlockIds;

        $this->assertOnlyKnownSections($payload);

        $config = $this->registry->get($moduleKey);
        $model = $this->registry->modelInstance($moduleKey);
        $locales = $this->registry->locales();

        $fields = [];

        $activeLocales ??= $this->resolveActiveLocales($payload, $locales);

        $this->applyFields($fields, $payload, $model, $config, $locales);

        // Only translatable modules consume the per-locale "languages" key.
        // Single-language projects (no $translatedAttributes) must not receive
        // it, or it would be passed to a model that has no translations.
        if (! empty($model->translatedAttributes ?? [])) {
            $this->applyLanguages($fields, $activeLocales, $locales);
        }

        // Only emit a section when it is present in the payload, so the
        // repository (told to ignore the rest) leaves untouched sections alone
        // rather than receiving an empty array and wiping them.
        if (array_key_exists('medias', $payload)) {
            $this->applyMedias($fields, $payload, $model);
        }

        if (array_key_exists('browsers', $payload)) {
            $this->applyBrowsers($fields, $payload, $config);
        }

        if (array_key_exists('sync', $payload)) {
            $this->applySyncFields($fields, $payload, $config);
        }

        if (array_key_exists('blocks', $payload)) {
            $this->applyBlocks($fields, $payload, $config, $locales, $existing);
        }

        if ($this->errors !== []) {
            throw TwillAiException::withErrors($this->errors);
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function assertOnlyKnownSections(array $payload): void
    {
        $known = ['fields', 'locales', 'medias', 'browsers', 'sync', 'blocks'];
        // Read-only keys from get_content output that may be echoed back harmlessly.
        $ignored = ['id', 'published', 'edit_url', 'slugs'];

        $unknown = array_diff(array_keys($payload), $known, $ignored);

        if ($unknown !== []) {
            throw TwillAiException::withErrors([
                'Unknown payload sections: '.implode(', ', $unknown).'. Allowed sections: '.implode(', ', $known).'.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<int, string>  $locales
     * @return array<int, string>
     */
    protected function resolveActiveLocales(array $payload, array $locales): array
    {
        $requested = $payload['locales'] ?? null;

        if (is_array($requested) && $requested !== []) {
            foreach ($requested as $locale) {
                if (! in_array($locale, $locales, true)) {
                    $this->errors[] = "Locale \"{$locale}\" is not enabled. Available locales: ".implode(', ', $locales).'.';
                }
            }

            return array_values(array_intersect($locales, $requested));
        }

        // Fall back to the locales used in translated field values.
        $used = [];

        foreach ($payload['fields'] ?? [] as $value) {
            if (is_array($value)) {
                $used = array_merge($used, array_keys($value));
            }
        }

        $used = array_values(array_intersect($locales, array_unique($used)));

        return $used !== [] ? $used : $locales;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $config
     * @param  array<int, string>  $locales
     */
    protected function applyFields(array &$fields, array $payload, TwillModelContract $model, array $config, array $locales): void
    {
        $translated = $model->translatedAttributes ?? [];
        $extras = $config['extra_fields'] ?? [];

        foreach ($payload['fields'] ?? [] as $name => $value) {
            if (in_array($name, $translated, true)) {
                if (! is_array($value)) {
                    $this->errors[] = "Field \"{$name}\" is translated and must be an object keyed by locale, e.g. {\"en\": \"...\"}.";

                    continue;
                }

                foreach (array_keys($value) as $locale) {
                    if (! in_array($locale, $locales, true)) {
                        $this->errors[] = "Field \"{$name}\" uses unknown locale \"{$locale}\".";
                    }
                }

                $fields[$name] = $value;

                continue;
            }

            if (array_key_exists($name, $extras)) {
                $fields[$name] = $this->castExtraField($value, $extras[$name]);

                continue;
            }

            $this->errors[] = "Unknown field \"{$name}\" for this module. Allowed: "
                .implode(', ', array_merge($translated, array_keys($extras))).'.';
        }
    }

    protected function castExtraField(mixed $value, string $type): mixed
    {
        return match ($type) {
            'boolean' => (bool) $value,
            'integer' => (int) $value,
            'number' => (float) $value,
            'array' => is_array($value) ? $value : [$value],
            default => is_scalar($value) ? (string) $value : $value,
        };
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  array<int, string>  $activeLocales
     * @param  array<int, string>  $locales
     */
    protected function applyLanguages(array &$fields, array $activeLocales, array $locales): void
    {
        $fields['languages'] = collect($locales)->map(fn (string $locale) => [
            'value' => $locale,
            'published' => in_array($locale, $activeLocales, true),
        ])->values()->all();
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $payload
     */
    protected function applyMedias(array &$fields, array $payload, TwillModelContract $model): void
    {
        $medias = $payload['medias'] ?? [];

        if (! is_array($medias)) {
            $this->errors[] = 'The "medias" section must be an object of role => [media ids].';

            return;
        }

        $allowedRoles = array_keys($model->mediasParams ?? []);
        $fields['medias'] = [];

        foreach ($medias as $role => $items) {
            if (! in_array($role, $allowedRoles, true)) {
                $this->errors[] = "Unknown media role \"{$role}\". Allowed roles: ".(implode(', ', $allowedRoles) ?: '(none)').'.';

                continue;
            }

            $fields['medias'][$role] = $this->normalizeMediaItems($items, "medias.{$role}");
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function normalizeMediaItems(mixed $items, string $path): array
    {
        if (! is_array($items)) {
            $this->errors[] = "\"{$path}\" must be an array of media ids.";

            return [];
        }

        $normalized = [];

        foreach ($items as $item) {
            if (is_int($item) || (is_string($item) && ctype_digit($item))) {
                $normalized[] = ['id' => (int) $item];
            } elseif (is_array($item) && isset($item['id'])) {
                $entry = ['id' => (int) $item['id']];

                if (! empty($item['crops']) && is_array($item['crops'])) {
                    $entry['crops'] = $item['crops'];
                }

                $normalized[] = $entry;
            } else {
                $this->errors[] = "\"{$path}\" contains an invalid media reference; use plain media ids from the search_media tool.";
            }
        }

        $ids = array_column($normalized, 'id');
        $existing = Media::query()->whereIn('id', $ids)->pluck('id')->all();

        foreach (array_diff($ids, $existing) as $missing) {
            $this->errors[] = "Media id {$missing} in \"{$path}\" does not exist in the media library.";
        }

        return $normalized;
    }

    /**
     * Resolve the model class a browser points at.
     *
     * A registry entry may name its target either way round, and both have to
     * work: ModuleRegistry::describe() reports a browser to the agent as
     * `related_module` (read from the "module" key), so a registry written to
     * match the vocabulary the agent is given uses "module". An explicit "model"
     * class stays supported for targets that are not registered modules at all,
     * and wins when both are present.
     *
     * @param  array<string, mixed>  $browserConfig
     * @return class-string|null
     */
    protected function browserTargetModel(array $browserConfig): ?string
    {
        if (! empty($browserConfig['model'])) {
            return $browserConfig['model'];
        }

        $module = $browserConfig['module'] ?? null;

        if (! is_string($module) || $module === '') {
            return null;
        }

        return $this->registry->has($module)
            ? $this->registry->get($module)['model'] ?? null
            : null;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $config
     */
    protected function applyBrowsers(array &$fields, array $payload, array $config): void
    {
        $registryBrowsers = $config['browsers'] ?? [];
        $browsers = $payload['browsers'] ?? [];

        if (! is_array($browsers)) {
            $this->errors[] = 'The "browsers" section must be an object of browser name => [ids].';

            return;
        }

        $fields['browsers'] = [];

        foreach ($browsers as $name => $items) {
            if (! array_key_exists($name, $registryBrowsers)) {
                $this->errors[] = "Unknown browser \"{$name}\". Allowed browsers: ".(implode(', ', array_keys($registryBrowsers)) ?: '(none)').'.';

                continue;
            }

            $browserConfig = $registryBrowsers[$name];
            $targetModel = $this->browserTargetModel($browserConfig);

            if ($targetModel === null) {
                $this->errors[] = "Browser \"{$name}\" is misconfigured: its registry entry needs a "
                    .'"module" (another registered module key) or an explicit "model" class.';

                continue;
            }

            $normalized = $this->normalizeBrowserItems($items, [$targetModel], "browsers.{$name}");

            if (($browserConfig['max'] ?? null) && count($normalized) > $browserConfig['max']) {
                $this->errors[] = "Browser \"{$name}\" accepts at most {$browserConfig['max']} item(s).";

                continue;
            }

            $fields['browsers'][$name] = $normalized;
        }
    }

    /**
     * Links are stored under the target's morph class, as Twill's own admin
     * does: the class name, or its alias on a site with a morph map. The
     * payload may use either.
     *
     * @param  array<int, string>  $targetModels
     * @param  array<string, true>  $storedLinks  the entry's own links in this browser, see $storedLinks
     * @return array<int, array<string, mixed>>
     */
    protected function normalizeBrowserItems(mixed $items, array $targetModels, string $path, array $storedLinks = []): array
    {
        if (! is_array($items)) {
            $this->errors[] = "\"{$path}\" must be an array of ids.";

            return [];
        }

        $normalized = [];
        $idsByModel = [];

        foreach ($items as $item) {
            $isId = is_int($item) || (is_string($item) && ctype_digit($item));

            if (! $isId && ! (is_array($item) && isset($item['id']))) {
                $this->errors[] = "\"{$path}\" contains an invalid reference; use ids from the search_content tool.";

                continue;
            }

            $id = (int) ($isId ? $item : $item['id']);
            $type = $isId ? null : ($item['endpointType'] ?? null);

            if (is_string($type) && isset($storedLinks["{$type}#{$id}"]) && class_exists($this->modelForType($type))) {
                $normalized[] = ['id' => $id, 'endpointType' => $type];

                continue;
            }

            if ($targetModels === []) {
                $this->errors[] = "\"{$path}\" does not say which content it links to, so it only takes the links this entry already has, exactly as get_content returned them.";

                continue;
            }

            if ($type === null && count($targetModels) !== 1) {
                $this->errors[] = "\"{$path}\" links to multiple content types; provide objects with id + endpointType.";

                continue;
            }

            $model = $type === null ? $targetModels[0] : $this->targetModelForType($type, $targetModels);

            if ($model === null) {
                $this->errors[] = "\"{$path}\" item {$id} has an invalid endpointType. Allowed: ".implode(', ', $targetModels).'.';

                continue;
            }

            $normalized[] = ['id' => $id, 'endpointType' => (new $model)->getMorphClass()];
            $idsByModel[$model][] = $id;
        }

        // Validate the referenced entries exist.
        foreach ($idsByModel as $modelClass => $ids) {
            $existing = $modelClass::query()->whereIn('id', $ids)->pluck('id')->all();

            foreach (array_diff($ids, $existing) as $missing) {
                $this->errors[] = "\"{$path}\" references ".class_basename($modelClass)." id {$missing}, which does not exist.";
            }
        }

        return $normalized;
    }

    /**
     * The model class a link's type stands for: a class name, or an alias from
     * the site's morph map.
     */
    protected function modelForType(string $type): string
    {
        return Relation::getMorphedModel($type) ?? $type;
    }

    /**
     * @param  array<int, string>  $targetModels
     */
    protected function targetModelForType(mixed $type, array $targetModels): ?string
    {
        if (! is_string($type)) {
            return null;
        }

        $model = $this->modelForType($type);

        foreach ($targetModels as $targetModel) {
            // getMorphClass() also covers a model that names its own type.
            if ($model === $targetModel || $type === (new $targetModel)->getMorphClass()) {
                return $targetModel;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $config
     */
    protected function applySyncFields(array &$fields, array $payload, array $config): void
    {
        $syncConfig = $config['sync_fields'] ?? [];

        foreach ($payload['sync'] ?? [] as $name => $ids) {
            if (! array_key_exists($name, $syncConfig)) {
                $this->errors[] = "Unknown sync field \"{$name}\". Allowed: ".(implode(', ', array_keys($syncConfig)) ?: '(none)').'.';

                continue;
            }

            if (! is_array($ids)) {
                $this->errors[] = "\"sync.{$name}\" must be an array of ids.";

                continue;
            }

            $ids = array_map('intval', $ids);
            $modelClass = $syncConfig[$name];
            $existing = $modelClass::query()->whereIn('id', $ids)->pluck('id')->all();

            foreach (array_diff($ids, $existing) as $missing) {
                $this->errors[] = "\"sync.{$name}\" references ".class_basename($modelClass)." id {$missing}, which does not exist.";
            }

            $fields[$name] = $ids;
        }

        // Always submit every configured sync field so updates never wipe
        // relations that were merged in from current state by buildForUpdate().
        foreach (array_keys($syncConfig) as $name) {
            $fields[$name] ??= [];
        }
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $config
     * @param  array<int, string>  $locales
     */
    protected function applyBlocks(array &$fields, array $payload, array $config, array $locales, ?TwillModelContract $existing): void
    {
        $editors = $config['block_editors'] ?? [];
        $blocksByEditor = $payload['blocks'] ?? [];

        if (! is_array($blocksByEditor)) {
            $this->errors[] = 'The "blocks" section must be an object of editor name => [blocks].';

            return;
        }

        $existingBlockIds = $existing && method_exists($existing, 'blocks')
            ? $existing->blocks()->pluck('id')->map(fn ($id) => (int) $id)->all()
            : [];

        $fields['blocks'] = [];

        foreach ($blocksByEditor as $editor => $blocks) {
            if (! array_key_exists($editor, $editors)) {
                $this->errors[] = "Unknown block editor \"{$editor}\". Available editors: ".(implode(', ', array_keys($editors)) ?: '(none)').'.';

                continue;
            }

            if (! is_array($blocks)) {
                $this->errors[] = "\"blocks.{$editor}\" must be an array of block objects.";

                continue;
            }

            foreach (array_values($blocks) as $index => $block) {
                $built = $this->buildBlock($block, $editor, $editors[$editor], $locales, $existingBlockIds, "blocks.{$editor}[{$index}]");

                if ($built !== null) {
                    $fields['blocks'][] = $built;
                }
            }
        }

        $max = (int) config('twill-ai.max_blocks_per_request', 30);

        if ($this->blockCount > $max) {
            $this->errors[] = "Too many blocks in one request ({$this->blockCount}); the maximum is {$max}.";
        }
    }

    /**
     * @param  array<int, string>  $allowedBlocks
     * @param  array<int, string>  $locales
     * @param  array<int, int>  $existingBlockIds
     * @return array<string, mixed>|null
     */
    protected function buildBlock(mixed $block, string $editor, array $allowedBlocks, array $locales, array $existingBlockIds, string $path): ?array
    {
        if (! is_array($block)) {
            $this->errors[] = "\"{$path}\" must be a block object.";

            return null;
        }

        $type = $block['type'] ?? null;

        if (! is_string($type) || $type === '') {
            $this->errors[] = "\"{$path}\" is missing its \"type\".";

            return null;
        }

        if (! in_array($type, $allowedBlocks, true)) {
            $this->errors[] = "Block \"{$type}\" is not allowed in the \"{$editor}\" editor. Allowed: ".implode(', ', $allowedBlocks).'.';

            return null;
        }

        try {
            $component = $this->blockSchema->componentFor($type);
        } catch (TwillAiException $e) {
            $this->errors[] = "\"{$path}\": ".$e->getMessage();

            return null;
        }

        $this->blockCount++;

        $content = $block['content'] ?? [];

        if (! is_array($content)) {
            $this->errors[] = "\"{$path}\" content must be an object of field => value.";
            $content = [];
        }

        unset($content['browsers']);
        $this->validateBlockContentLocales($content, $locales, $path);
        $this->assertCurrentBlockId($block['id'] ?? null, $path);
        $content = $this->keepUnsentBlockLocales($content, $block['id'] ?? null, [$type, $component], $locales);
        $schema = $this->blockSchema->describeBlock($type);

        $built = [
            'id' => $this->resolveBlockId($block['id'] ?? null, $existingBlockIds, $path),
            'type' => $component,
            'editor_name' => $editor,
            'content' => $content,
            'medias' => $this->buildBlockMedias($block['medias'] ?? [], $schema, "block \"{$type}\"", $path),
            'browsers' => $this->buildBlockBrowsers($block['browsers'] ?? [], $schema, "block \"{$type}\"", $path),
            'blocks' => [],
        ];

        foreach ($block['children'] ?? [] as $childKey => $children) {
            $built['blocks'][$childKey] = $this->buildChildren($children, (string) $childKey, $schema, $locales, $existingBlockIds, "{$path}.children.{$childKey}");
        }

        return $built;
    }

    /**
     * @param  array<int, int>  $existingBlockIds
     */
    protected function resolveBlockId(mixed $id, array $existingBlockIds, string $path): int
    {
        if (! $this->useFreshBlockIds && $id !== null && (is_int($id) || ctype_digit((string) $id))) {
            $id = (int) $id;

            if (in_array($id, $existingBlockIds, true)) {
                return $id;
            }

            if ($id < self::NEW_BLOCK_ID_BASE) {
                $this->errors[] = "\"{$path}\" references block id {$id}, which does not belong to this entry.";
            }
        }

        return self::NEW_BLOCK_ID_BASE + (++$this->blockIdSequence);
    }

    /**
     * @param  array<int, string>  $locales
     * @param  array<string, mixed>  $content
     */
    protected function validateBlockContentLocales(array $content, array $locales, string $path): void
    {
        foreach ($content as $field => $value) {
            if (! is_array($value) || array_is_list($value)) {
                continue;
            }

            $keys = array_keys($value);
            $localeLike = array_intersect($keys, $locales);

            if ($localeLike === []) {
                continue;
            }

            foreach (array_diff($keys, $locales) as $unknown) {
                $this->errors[] = "\"{$path}\" field \"{$field}\" uses unknown locale \"{$unknown}\".";
            }
        }
    }

    /**
     * @param  array<string, mixed>|null  $schema  of the block or repeater the images belong to
     * @param  string  $owner  names that block or repeater in an error, e.g. repeater "slides"
     * @return array<string, array<int, array<string, mixed>>>
     */
    protected function buildBlockMedias(mixed $medias, ?array $schema, string $owner, string $path): array
    {
        if (! is_array($medias)) {
            $this->errors[] = "\"{$path}\" medias must be an object of role => [media ids].";

            return [];
        }

        $roles = $this->blockSchema->mediaRoles($schema);
        $built = [];

        foreach ($medias as $role => $items) {
            if (! array_key_exists($role, $roles)) {
                $this->errors[] = "\"{$path}\": {$owner} has no media role \"{$role}\". Allowed: ".(implode(', ', array_keys($roles)) ?: '(none)').'.';

                continue;
            }

            $built[$role] = $this->normalizeMediaItems($items, "{$path}.medias.{$role}");
        }

        return $built;
    }

    /**
     * @param  array<string, mixed>|null  $schema  of the block or repeater the links belong to; null when it has no form to read
     * @param  string  $owner  names that block or repeater in an error, e.g. repeater "slides"
     * @return array<string, array<int, array<string, mixed>>>
     */
    protected function buildBlockBrowsers(mixed $browsers, ?array $schema, string $owner, string $path): array
    {
        if (! is_array($browsers)) {
            $this->errors[] = "\"{$path}\" browsers must be an object of name => [ids].";

            return [];
        }

        $targets = $this->blockSchema->browserTargets($schema);
        $built = [];

        foreach ($browsers as $name => $items) {
            if ($schema !== null && ! array_key_exists($name, $targets)) {
                $this->errors[] = "\"{$path}\": {$owner} has no browser \"{$name}\". Allowed: ".(implode(', ', array_keys($targets)) ?: '(none)').'.';

                continue;
            }

            $built[$name] = $this->normalizeBrowserItems($items, $targets[$name] ?? [], "{$path}.browsers.{$name}", $this->storedLinks[$name] ?? []);
        }

        return $built;
    }

    /**
     * Build the children of a block under one child key. Twill stores two
     * kinds of children identically (child row with parent_id + child_key):
     *  - nested block-editor children: real, typed blocks chosen from the
     *    block's BlockEditor field (e.g. a case slide's "content");
     *  - inline-repeater items: homogeneous rows (e.g. "answers", "cards").
     * The key is classified against the parent's reflected schema, a block's or
     * a repeater's, with a "does each item carry a block type?" fallback for a
     * parent whose form doesn't list the key (e.g. a block written as a Blade
     * file). Recurses to any depth.
     *
     * @param  array<string, mixed>|null  $parentSchema
     * @param  array<int, string>  $locales
     * @param  array<int, int>  $existingBlockIds
     * @return array<int, array<string, mixed>>
     */
    protected function buildChildren(mixed $children, string $childKey, ?array $parentSchema, array $locales, array $existingBlockIds, string $path): array
    {
        if (! is_array($children)) {
            $this->errors[] = "\"{$path}\" must be an array of child blocks.";

            return [];
        }

        foreach ($parentSchema['nested_editors'] ?? [] as $editor) {
            if ($editor['name'] === $childKey) {
                return $this->buildNestedEditorChildren($children, $childKey, $editor['allowed_blocks'], $locales, $existingBlockIds, $path);
            }
        }

        $isRepeater = in_array($childKey, array_column($parentSchema['repeaters'] ?? [], 'key'), true);

        if (! $isRepeater) {
            // get_content gives a repeater's rows a type too, so a type only
            // makes the children blocks when it isn't a repeater's.
            $first = Arr::first($children);
            $type = is_array($first) ? ($first['type'] ?? null) : null;

            $isRepeater = $type === null || (is_string($type) && $this->blockSchema->isRepeater($type));
        }

        return $isRepeater
            ? $this->buildRepeaterChildren($children, $childKey, $this->blockSchema->repeaterSchemaFor($parentSchema, $childKey), $locales, $existingBlockIds, $path)
            : $this->buildNestedEditorChildren($children, $childKey, null, $locales, $existingBlockIds, $path);
    }

    /**
     * Build typed child blocks for a nested block editor.
     *
     * @param  array<int, mixed>  $children
     * @param  array<int, string>|null  $allowed  null = any registered block
     * @param  array<int, string>  $locales
     * @param  array<int, int>  $existingBlockIds
     * @return array<int, array<string, mixed>>
     */
    protected function buildNestedEditorChildren(array $children, string $childKey, ?array $allowed, array $locales, array $existingBlockIds, string $path): array
    {
        $built = [];

        foreach (array_values($children) as $index => $child) {
            if (! is_array($child)) {
                $this->errors[] = "\"{$path}[{$index}]\" must be a block object with a \"type\".";

                continue;
            }

            $type = $child['type'] ?? null;

            if (! is_string($type) || $type === '') {
                $this->errors[] = "\"{$path}[{$index}]\" is missing its \"type\".";

                continue;
            }

            if ($allowed !== null && ! in_array($type, $allowed, true)) {
                $this->errors[] = "Block \"{$type}\" is not allowed in the \"{$childKey}\" editor. Allowed: ".implode(', ', $allowed).'.';

                continue;
            }

            try {
                $component = $this->blockSchema->componentFor($type);
            } catch (TwillAiException $e) {
                $this->errors[] = "\"{$path}[{$index}]\": ".$e->getMessage();

                continue;
            }

            $this->blockCount++;

            $content = is_array($child['content'] ?? null) ? $child['content'] : [];
            unset($content['browsers']);
            $this->validateBlockContentLocales($content, $locales, "{$path}[{$index}]");
            $this->assertCurrentBlockId($child['id'] ?? null, "{$path}[{$index}]");
            $content = $this->keepUnsentBlockLocales($content, $child['id'] ?? null, [$type, $component], $locales);
            $schema = $this->blockSchema->describeBlock($type);

            $node = [
                'id' => $this->resolveBlockId($child['id'] ?? null, $existingBlockIds, "{$path}[{$index}]"),
                'type' => $component,
                // Real block (not a repeater) so Twill resolves it from the
                // block list rather than the repeater list.
                'is_repeater' => false,
                'content' => $content,
                'medias' => $this->buildBlockMedias($child['medias'] ?? [], $schema, "block \"{$type}\"", "{$path}[{$index}]"),
                'browsers' => $this->buildBlockBrowsers($child['browsers'] ?? [], $schema, "block \"{$type}\"", "{$path}[{$index}]"),
                'blocks' => [],
            ];

            foreach ($child['children'] ?? [] as $grandKey => $grandChildren) {
                $node['blocks'][$grandKey] = $this->buildChildren($grandChildren, (string) $grandKey, $schema, $locales, $existingBlockIds, "{$path}[{$index}].children.{$grandKey}");
            }

            $built[] = $node;
        }

        return $built;
    }

    /**
     * Build inline-repeater item rows under one repeater key.
     *
     * @param  array<int, mixed>  $children
     * @param  array<string, mixed>|null  $schema  the repeater's own schema, null when it has no form to read
     * @param  array<int, string>  $locales
     * @param  array<int, int>  $existingBlockIds
     * @return array<int, array<string, mixed>>
     */
    protected function buildRepeaterChildren(array $children, string $childKey, ?array $schema, array $locales, array $existingBlockIds, string $path): array
    {
        try {
            $component = $this->blockSchema->repeaterComponentFor($childKey);
        } catch (TwillAiException $e) {
            $this->errors[] = "\"{$path}\": ".$e->getMessage();

            return [];
        }

        $built = [];

        foreach (array_values($children) as $index => $child) {
            if (! is_array($child)) {
                $this->errors[] = "\"{$path}[{$index}]\" must be an object with a \"content\" key.";

                continue;
            }

            $this->blockCount++;

            $content = is_array($child['content'] ?? null) ? $child['content'] : [];
            unset($content['browsers']);
            $this->validateBlockContentLocales($content, $locales, "{$path}[{$index}]");
            $this->assertCurrentBlockId($child['id'] ?? null, "{$path}[{$index}]");
            $content = $this->keepUnsentBlockLocales($content, $child['id'] ?? null, [$component, $childKey, 'dynamic-repeater-'.$childKey], $locales);

            $node = [
                'id' => $this->resolveBlockId($child['id'] ?? null, $existingBlockIds, "{$path}[{$index}]"),
                'type' => $component,
                'content' => $content,
                'medias' => $this->buildBlockMedias($child['medias'] ?? [], $schema, "repeater \"{$childKey}\"", "{$path}[{$index}]"),
                'browsers' => $this->buildBlockBrowsers($child['browsers'] ?? [], $schema, "repeater \"{$childKey}\"", "{$path}[{$index}]"),
                'blocks' => [],
            ];

            // Repeater items may themselves contain nested repeaters
            // (e.g. table rows -> cells) and nested block editors.
            foreach ($child['children'] ?? [] as $grandKey => $grandChildren) {
                $node['blocks'][$grandKey] = $this->buildChildren($grandChildren, (string) $grandKey, $schema, $locales, $existingBlockIds, "{$path}[{$index}].children.{$grandKey}");
            }

            $built[] = $node;
        }

        return $built;
    }
}
