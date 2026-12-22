<?php

namespace TwillAi\Services;

use A17\Twill\Models\Contracts\TwillModelContract;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Serializes a Twill module entry into the agent-facing payload shape — the
 * same shape PayloadBuilder accepts. This both powers the get_content tool
 * and guarantees lossless updates: update payloads are merged ON TOP of the
 * serialized current state, so Twill's "absent means delete" form semantics
 * (blocks, medias, sync relations) can never wipe content the agent did not
 * explicitly touch.
 */
class ContentSerializer
{
    /**
     * The custom texts of an image as Twill's admin stores them when nobody
     * wrote any: null means the library's own text. Twill reads these keys
     * without checking for them, so they are always all there.
     */
    public const EMPTY_METADATAS = ['altText' => null, 'caption' => null, 'video' => null];

    public function __construct(
        protected ModuleRegistry $registry,
        protected BlockSchemaService $blockSchema,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(string $moduleKey, TwillModelContract $entry): array
    {
        $config = $this->registry->get($moduleKey);

        if (method_exists($entry, 'translations')) {
            $entry->loadMissing('translations');
        }

        return [
            'id' => $entry->id,
            'published' => (bool) $entry->published,
            'edit_url' => $this->registry->editUrl($moduleKey, $entry->id),
            'locales' => $this->activeLocales($entry),
            'fields' => $this->serializeFields($entry, $config),
            'slugs' => $this->serializeSlugs($entry),
            'medias' => $this->serializeMedias($entry),
            'browsers' => $this->serializeBrowsers($entry, $config),
            'sync' => $this->serializeSyncFields($entry, $config),
            'blocks' => $this->serializeBlocks($entry, $config),
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function activeLocales(TwillModelContract $entry): array
    {
        if (! method_exists($entry, 'translations')) {
            return [];
        }

        return $entry->translations->where('active', true)->pluck('locale')->values()->all();
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    protected function serializeFields(TwillModelContract $entry, array $config): array
    {
        $fields = [];

        foreach ($entry->translatedAttributes ?? [] as $attribute) {
            $fields[$attribute] = $entry->translations
                ->mapWithKeys(fn ($translation) => [$translation->locale => $translation->{$attribute}])
                ->all();
        }

        foreach (array_keys($config['extra_fields'] ?? []) as $attribute) {
            $fields[$attribute] = $entry->{$attribute};
        }

        return $fields;
    }

    /**
     * @return array<string, string>
     */
    protected function serializeSlugs(TwillModelContract $entry): array
    {
        if (! method_exists($entry, 'slugs')) {
            return [];
        }

        return $entry->slugs()
            ->where('active', true)
            ->pluck('slug', 'locale')
            ->all();
    }

    /**
     * @return array<string, array<int|string, array<mixed>>>
     */
    protected function serializeMedias(TwillModelContract $entry): array
    {
        if (! method_exists($entry, 'medias')) {
            return [];
        }

        // A file role with a crop config: see withoutStrayRows().
        $fileRoles = array_diff($entry->filesParams ?? [], array_keys($entry->mediasParams ?? []));

        return $this->mediasFromRelation(
            $entry->medias->reject(fn ($media) => in_array($media->pivot->role, $fileRoles, true))
        );
    }

    /**
     * Shared pivot-to-payload mapping for entry and block medias: role => list
     * of images, or role => locale => list on a site that sets its images per
     * language (twill.media_library.translated_form_fields).
     *
     * @return array<string, array<int|string, array<mixed>>>
     */
    protected function mediasFromRelation(Collection $medias): array
    {
        $byRole = $medias->groupBy('pivot.role');

        if (! config('twill.media_library.translated_form_fields', false)) {
            return $byRole->map(fn (Collection $rows) => $this->mediaItems($rows))->all();
        }

        return $byRole->map(
            fn (Collection $rows) => $rows->groupBy('pivot.locale')->map(fn (Collection $perLocale) => $this->mediaItems($perLocale))->all()
        )->all();
    }

    /**
     * Twill stores an image as one row per crop. The crops and custom texts are
     * returned with it, so updates never lose what an editor set by hand. An
     * image used twice in one role has every crop twice: the second row of a
     * crop belongs to the second image.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function mediaItems(Collection $rows): array
    {
        $items = [];
        $seen = [];

        foreach ($rows as $row) {
            $pivot = $row->pivot;
            $crop = (string) $pivot->crop;
            $nth = $seen[$row->id][$pivot->locale][$crop] = ($seen[$row->id][$pivot->locale][$crop] ?? 0) + 1;

            $items["{$row->id}#{$nth}"] ??= [
                'id' => (int) $row->id,
                'alt_text' => $row->alt_text,
                'metadatas' => ((array) json_decode((string) $pivot->metadatas, true)) + self::EMPTY_METADATAS,
                'crops' => [],
            ];

            $items["{$row->id}#{$nth}"]['crops'][$crop] ??= [
                'name' => $pivot->ratio,
                'x' => $pivot->crop_x,
                'y' => $pivot->crop_y,
                'width' => $pivot->crop_w,
                'height' => $pivot->crop_h,
            ];
        }

        return array_values($items);
    }

    /**
     * Role => locale => files. Twill stores files per language on every site.
     *
     * @return array<string, array<string, array<int, array{id: int, filename: ?string}>>>
     */
    protected function filesFromRelation(Collection $files): array
    {
        return $files->groupBy('pivot.role')->map(
            fn (Collection $rows) => $rows->groupBy('pivot.locale')->map(
                fn (Collection $perLocale) => $perLocale->map(fn ($file) => [
                    'id' => (int) $file->id,
                    'filename' => $file->filename,
                ])->values()->all()
            )->all()
        )->all();
    }

    /**
     * A block's images and files, without the rows Twill adds by mistake. It
     * reads both from one list, so a role that has a crop config AND is in
     * twill.block_editor.files is stored twice: as an image and as a file, both
     * with the same id. Only the block's form says which of the two it is; for
     * a block without one, the image, whose crops and texts would be lost.
     *
     * @param  Closure(): (array<string, mixed>|null)  $schema
     * @return array{0: Collection, 1: Collection}
     */
    protected function withoutStrayRows(object $block, Closure $schema): array
    {
        $medias = $block->medias;
        $files = $block->files;

        if ($medias->isEmpty() && $files->isEmpty()) {
            return [$medias, $files];
        }

        $mediaRoles = $this->blockSchema->mediaRoles($schema());
        $fileRoles = $this->blockSchema->fileRoles($schema());

        return [
            $medias->reject(fn ($media) => isset($fileRoles[$media->pivot->role]) && ! isset($mediaRoles[$media->pivot->role])),
            $files->reject(fn ($file) => ! isset($fileRoles[$file->pivot->role]) && (
                isset($mediaRoles[$file->pivot->role])
                || $medias->contains(fn ($media) => $media->pivot->role === $file->pivot->role && (int) $media->id === (int) $file->id)
            )),
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, array<int, array<string, mixed>>>
     */
    protected function serializeBrowsers(TwillModelContract $entry, array $config): array
    {
        $browsers = [];

        foreach (array_keys($config['browsers'] ?? []) as $name) {
            $browsers[$name] = [];
        }

        $related = DB::table(config('twill.related_table', 'twill_related'))
            ->where('subject_type', $entry->getMorphClass())
            ->where('subject_id', $entry->getKey())
            ->orderBy('position')
            ->get();

        foreach ($related as $item) {
            $browsers[$item->browser_name][] = [
                'id' => (int) $item->related_id,
                'endpointType' => $item->related_type,
            ];
        }

        return $browsers;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, array<int, int>>
     */
    protected function serializeSyncFields(TwillModelContract $entry, array $config): array
    {
        $sync = [];

        foreach (array_keys($config['sync_fields'] ?? []) as $field) {
            $relation = Str::camel($field);

            $sync[$field] = method_exists($entry, $relation)
                ? $entry->{$relation}()->pluck($entry->{$relation}()->getRelated()->getQualifiedKeyName())->map(fn ($id) => (int) $id)->all()
                : [];
        }

        return $sync;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, array<int, array<string, mixed>>>
     */
    protected function serializeBlocks(TwillModelContract $entry, array $config): array
    {
        if (! method_exists($entry, 'blocks')) {
            return [];
        }

        $allBlocks = $entry->blocks()->with(['medias', 'files'])->orderBy('position')->get();
        $childrenByParent = $allBlocks->whereNotNull('parent_id')->groupBy('parent_id');

        $result = [];

        foreach (array_keys($config['block_editors'] ?? []) as $editor) {
            $result[$editor] = [];
        }

        foreach ($allBlocks->whereNull('parent_id') as $block) {
            $editor = $block->editor_name ?? 'default';
            $result[$editor] ??= [];
            $result[$editor][] = $this->serializeBlockNode($block, $childrenByParent);
        }

        return $result;
    }

    /**
     * Recursively serialize a block and its descendant tree. Every node keeps
     * its "type" so updates can rebuild it; PayloadBuilder classifies each
     * child key (nested block editor vs inline repeater) when rebuilding.
     *
     * @param  Collection<int, Collection>  $childrenByParent
     * @param  (Closure(): (array<string, mixed>|null))|null  $parentSchema
     * @return array<string, mixed>
     */
    protected function serializeBlockNode(object $block, Collection $childrenByParent, ?Closure $parentSchema = null): array
    {
        // Read only when a link, image or file needs it: describing a block
        // runs its form.
        $schema = fn (): ?array => $parentSchema !== null && $this->blockSchema->isRepeater($block->type)
            ? $this->blockSchema->repeaterSchemaFor($parentSchema(), (string) $block->child_key)
            : $this->blockSchema->describeBlock($block->type);

        $content = (array) $block->content;
        $browsers = $this->serializeBlockBrowsers($block, $content, $schema);
        unset($content['browsers']);
        [$medias, $files] = $this->withoutStrayRows($block, $schema);

        $node = [
            'id' => $block->id,
            'type' => $block->type,
            'content' => $content,
            'medias' => $this->mediasFromRelation($medias),
            'files' => $this->filesFromRelation($files),
            'browsers' => $browsers,
            'children' => [],
        ];

        foreach (($childrenByParent[$block->id] ?? collect())->sortBy('position')->groupBy('child_key') as $childKey => $kids) {
            $node['children'][(string) $childKey] = $kids
                ->map(fn ($child) => $this->serializeBlockNode($child, $childrenByParent, $schema))
                ->values()
                ->all();
        }

        return $node;
    }

    /**
     * Block browsers live as id arrays in the content JSON; the rich
     * endpointType comes from twill_related rows saved by BlockRepository.
     *
     * @param  array<string, mixed>  $content
     * @param  Closure(): (array<string, mixed>|null)  $schema
     * @return array<string, array<int, array<string, mixed>>>
     */
    protected function serializeBlockBrowsers(object $block, array $content, Closure $schema): array
    {
        $fromContent = collect($content['browsers'] ?? []);

        if ($fromContent->isEmpty()) {
            return [];
        }

        $related = DB::table(config('twill.related_table', 'twill_related'))
            ->where('subject_type', $block->getMorphClass())
            ->where('subject_id', $block->id)
            ->orderBy('position')
            ->get()
            ->groupBy('browser_name');

        return $fromContent->map(function ($ids, $browserName) use ($related, $schema) {
            $rows = $related[$browserName] ?? collect();

            if ($rows->isNotEmpty()) {
                return $rows->map(fn ($row) => [
                    'id' => (int) $row->related_id,
                    'endpointType' => $row->related_type,
                ])->values()->all();
            }

            // Fallback: ids only — resolve the target from the block schema.
            $targets = $this->blockSchema->browserTargets($schema())[$browserName] ?? [];

            return collect($ids)->map(fn ($id) => array_filter([
                'id' => (int) $id,
                'endpointType' => count($targets) === 1 ? $targets[0] : null,
            ]))->values()->all();
        })->all();
    }
}
