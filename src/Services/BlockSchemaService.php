<?php

namespace TwillAi\Services;

use A17\Twill\Facades\TwillBlocks;
use A17\Twill\Services\Blocks\Block as BlockDefinition;
use A17\Twill\Services\Forms\Columns;
use A17\Twill\Services\Forms\Fields\Traits\HasOptions;
use A17\Twill\Services\Forms\InlineRepeater;
use A17\Twill\Services\Forms\Option;
use A17\Twill\TwillBlocks as TwillBlocksManager;
use A17\Twill\View\Components\Blocks\TwillBlockComponent;
use Closure;
use ReflectionObject;
use Throwable;
use TwillAi\Exceptions\TwillAiException;
use UnexpectedValueException;

/**
 * Reflects Twill component blocks (TwillBlockComponent::getForm()) into a
 * machine-readable schema the AI agent can reason about: field names, types,
 * translatability, options, media and file roles, browser targets and inline
 * repeaters.
 * A repeater is described with the same keys as a block, to any depth.
 */
class BlockSchemaService
{
    /** A field with more options than this lists the first ones and the total. */
    protected const MAX_LISTED_OPTIONS = 250;

    /** @var array<string, array<string, mixed>> */
    protected array $cache = [];

    /**
     * Boot-time copy of Twill's block-directory registration, kept so queued
     * agent runs can re-seed it in a long-running worker.
     *
     * @var array<string, array<mixed>>|null
     */
    protected static ?array $registrationSnapshot = null;

    /**
     * Capture Twill's block-directory registration while it is still intact.
     * Twill fills these static lists in its provider register() and consumes
     * them when the block collection is first built; in a long-running queue
     * worker that happens once, leaving later runs with an empty registry.
     */
    public function captureRegistration(): void
    {
        if (self::$registrationSnapshot !== null) {
            return;
        }

        self::$registrationSnapshot = [
            'blocks' => TwillBlocksManager::$blockDirectories,
            'repeaters' => TwillBlocksManager::$repeatersDirectories,
            'components' => TwillBlocksManager::$componentBlockNamespaces,
            'manual' => TwillBlocksManager::$manualBlocks,
        ];
    }

    /**
     * Re-seed Twill's block registry (from the boot-time snapshot, falling back
     * to the configured directories) so a block collection rebuilt between
     * queue jobs is complete again. Safe — and intended — to call every run.
     */
    public function ensureRegistered(): void
    {
        if (self::$registrationSnapshot !== null) {
            TwillBlocksManager::$blockDirectories += self::$registrationSnapshot['blocks'];
            TwillBlocksManager::$repeatersDirectories += self::$registrationSnapshot['repeaters'];
            TwillBlocksManager::$componentBlockNamespaces += self::$registrationSnapshot['components'];
            TwillBlocksManager::$manualBlocks += self::$registrationSnapshot['manual'];
        }

        foreach ((array) config('twill.block_editor.directories.source.blocks', []) as $value) {
            if (isset($value['path'])) {
                TwillBlocksManager::$blockDirectories[$value['path']] ??= [
                    'source' => $value['source'] ?? 'app',
                    'renderNamespace' => null,
                ];
            }
        }

        foreach ((array) config('twill.block_editor.directories.source.repeaters', []) as $value) {
            if (isset($value['path'])) {
                TwillBlocksManager::$repeatersDirectories[$value['path']] ??= [
                    'source' => $value['source'] ?? 'app',
                    'renderNamespace' => null,
                ];
            }
        }

        // Inline repeaters re-register when block forms are parsed again.
        TwillBlocksManager::$loadedDynamicRepeaters = [];

        // Drop any schema cached against a previously-empty collection.
        $this->cache = [];
    }

    /**
     * Describe a list of blocks by name.
     *
     * @param  array<int, string>  $names
     * @return array<int, array<string, mixed>>
     */
    public function describeBlocks(array $names): array
    {
        return collect($names)
            ->map(fn (string $name) => $this->describeBlock($name))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function describeBlock(string $name): ?array
    {
        if (isset($this->cache[$name])) {
            return $this->cache[$name];
        }

        $definition = $this->findDefinition($name);

        if (! $definition) {
            return null;
        }

        return $this->cache[$name] = [
            'block' => $definition->name,
            'title' => (string) $definition->title,
            ...$this->describeForm($this->formFieldsFor($definition)),
        ];
    }

    /**
     * Describe a repeater by its child key alone. Twill keeps one definition
     * per repeater name for the whole site, so when two blocks use the same
     * name this is only one of them: prefer repeaterSchemaFor() when the parent
     * is known. Null when no such repeater is registered, or when it is a Blade
     * file, which has no form to read.
     *
     * @return array<string, mixed>|null
     */
    public function describeRepeater(string $childKey): ?array
    {
        $definition = $this->findRepeater($childKey);

        if (! $definition || (! $definition->inlineRepeater && ! $definition->componentClass)) {
            return null;
        }

        return $this->describeBlock($definition->name);
    }

    /**
     * The schema of the repeater under one child key of a described block or
     * repeater, falling back to the site-wide definition of that name when the
     * parent's own schema does not list it.
     *
     * @param  array<string, mixed>|null  $parentSchema
     * @return array<string, mixed>|null
     */
    public function repeaterSchemaFor(?array $parentSchema, string $childKey): ?array
    {
        foreach ($parentSchema['repeaters'] ?? [] as $repeater) {
            if ($repeater['key'] === $childKey) {
                return $repeater;
            }
        }

        return $this->describeRepeater($childKey);
    }

    /**
     * Whether a stored block type (e.g. dynamic-repeater-faq_items) is a
     * repeater's row rather than a block.
     */
    public function isRepeater(string $type): bool
    {
        return $this->findDefinition($type)?->type === BlockDefinition::TYPE_REPEATER;
    }

    public function blockExists(string $name): bool
    {
        return $this->findDefinition($name) !== null;
    }

    /**
     * Resolve the Vue component string Twill's repositories expect as the
     * incoming block "type" (e.g. app-text -> a17-block-app-text).
     */
    public function componentFor(string $name): string
    {
        $definition = $this->findDefinition($name);

        if (! $definition) {
            throw new TwillAiException("Unknown block \"{$name}\".");
        }

        return $definition->component;
    }

    /**
     * Resolve the repeater component for an inline repeater child key
     * (e.g. faq_items -> dynamic-repeater-faq_items).
     */
    public function repeaterComponentFor(string $childKey): string
    {
        $repeater = $this->findRepeater($childKey);

        if ($repeater) {
            return $repeater->component;
        }

        throw new TwillAiException(
            "Unknown repeater \"{$childKey}\". Use the repeater keys returned by the list_blocks tool."
        );
    }

    /**
     * Browser field targets for a block: field name => possible model classes.
     *
     * @return array<string, array<int, string>>
     */
    public function browserTargetsFor(string $blockName): array
    {
        return $this->browserTargets($this->describeBlock($blockName));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function mediaRolesFor(string $blockName): array
    {
        return $this->mediaRoles($this->describeBlock($blockName));
    }

    /**
     * browserTargetsFor(), for a schema already at hand: a block's or one of
     * its repeaters'.
     *
     * @param  array<string, mixed>|null  $schema
     * @return array<string, array<int, string>>
     */
    public function browserTargets(?array $schema): array
    {
        return array_column($schema['browsers'] ?? [], 'models', 'name');
    }

    /**
     * @param  array<string, mixed>|null  $schema
     * @return array<string, array<string, mixed>>
     */
    public function mediaRoles(?array $schema): array
    {
        return array_column($schema['media_roles'] ?? [], null, 'name');
    }

    /**
     * @param  array<string, mixed>|null  $schema
     * @return array<string, array<string, mixed>>
     */
    public function fileRoles(?array $schema): array
    {
        return array_column($schema['file_roles'] ?? [], null, 'name');
    }

    /**
     * Whether Twill stores a block's files for this role. It only does so for
     * the roles in this one list, whatever the block's form says, and drops
     * the others without a word.
     */
    public function savesFiles(string $role): bool
    {
        return in_array($role, (array) config('twill.block_editor.files', []), true);
    }

    /**
     * Whether Twill stores a block's images for this role: one with a crop
     * config. The same three places BlockRepository's hasRole() looks in.
     */
    public function savesImages(string $role): bool
    {
        $blockModel = twillModel('block');

        return array_key_exists($role, TwillBlocks::getAllCropConfigs())
            || array_key_exists($role, (new $blockModel)->getMediasParams())
            || array_key_exists($role, (array) config('twill.settings.crops', []));
    }

    protected function findDefinition(string $name): ?BlockDefinition
    {
        $this->syncDynamicRepeaters();

        return TwillBlocks::getBlocks()->first(
            fn (BlockDefinition $definition) => $definition->name === $name
        ) ?? TwillBlocks::getRepeaters()->first(
            fn (BlockDefinition $definition) => $definition->name === $name
        );
    }

    /**
     * Find a repeater by its child key: a registered one carries that name, an
     * inline one is registered as dynamic-repeater-<key>.
     */
    protected function findRepeater(string $childKey): ?BlockDefinition
    {
        $this->syncDynamicRepeaters();

        $repeaters = TwillBlocks::getRepeaters();

        foreach ([$childKey, 'dynamic-repeater-'.$childKey] as $name) {
            $repeater = $repeaters->first(fn (BlockDefinition $definition) => $definition->name === $name);

            if ($repeater) {
                return $repeater;
            }
        }

        return null;
    }

    /**
     * Twill tracks dynamic (inline) repeaters in static properties that
     * outlive the app instance (e.g. across tests). When a fresh block
     * collection is built, already-"loaded" repeaters are skipped and go
     * missing — re-add any registered dynamic repeater the current
     * collection doesn't contain.
     */
    protected function syncDynamicRepeaters(): void
    {
        try {
            $collection = TwillBlocks::getBlockCollection();

            foreach (TwillBlocksManager::$dynamicRepeaters as $name => $repeater) {
                $blockName = 'dynamic-repeater-'.$name;

                if (! $collection->contains(fn (BlockDefinition $block) => $block->name === $blockName)) {
                    $collection->add($repeater->asBlock());
                    TwillBlocksManager::$loadedDynamicRepeaters[$name] = true;
                }
            }
        } catch (Throwable) {
            // Never let bookkeeping break a lookup; the lookup itself will report.
        }
    }

    /**
     * @return array<int, object>
     */
    protected function formFieldsFor(BlockDefinition $definition): array
    {
        // An inline repeater has no component class: its form is the repeater.
        if ($definition->inlineRepeater) {
            return $this->repeaterFields($definition->inlineRepeater);
        }

        $componentClass = $definition->componentClass ?? null;

        if (! $componentClass || ! class_exists($componentClass)) {
            return [];
        }

        try {
            $component = app($componentClass);
            $form = $component->getForm();
        } catch (Throwable) {
            return [];
        }

        return $this->flattenFormItems($form->all());
    }

    /**
     * @return array<int, object>
     */
    protected function repeaterFields(InlineRepeater $repeater): array
    {
        return $this->flattenFormItems($this->extractProperties($repeater)['fields'] ?? []);
    }

    /**
     * Describe the fields of one form, a block's or a repeater's.
     *
     * @param  array<int, object>  $fields
     * @return array<string, array<int, array<string, mixed>>>
     */
    protected function describeForm(array $fields): array
    {
        $schema = [
            'fields' => [],
            'media_roles' => [],
            'file_roles' => [],
            'browsers' => [],
            'repeaters' => [],
            // Nested block editors (a BlockEditor field inside this form):
            // each holds child blocks chosen from an allowed list, sent under
            // the matching key in "children".
            'nested_editors' => [],
        ];

        foreach ($fields as $field) {
            $this->applyFieldToSchema($field, $schema);
        }

        return $schema;
    }

    /**
     * Flatten nested form containers (fieldsets, columns) into a field list.
     *
     * @return array<int, object>
     */
    protected function flattenFormItems(iterable $items): array
    {
        $fields = [];

        foreach ($items as $item) {
            if (! is_object($item)) {
                continue;
            }

            if ($item instanceof InlineRepeater) {
                $fields[] = $item;

                continue;
            }

            if ($item instanceof Columns) {
                foreach ([$item->left, $item->middle, $item->right] as $column) {
                    $fields = array_merge($fields, $this->flattenFormItems($column ?? []));
                }

                continue;
            }

            $properties = $this->extractProperties($item);
            $nested = $properties['fields'] ?? null;

            // Containers (fieldsets) expose nested fields; flatten them.
            if (is_iterable($nested) && ! isset($properties['name'])) {
                $fields = array_merge($fields, $this->flattenFormItems($nested));

                continue;
            }

            if (isset($properties['name'])) {
                $fields[] = $item;
            }
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    protected function applyFieldToSchema(object $field, array &$schema): void
    {
        $properties = $this->extractProperties($field);
        $type = class_basename($field);
        $name = $properties['name'] ?? null;

        if ($field instanceof InlineRepeater) {
            $schema['repeaters'][] = [
                'key' => $name,
                'label' => $this->stringOrNull($properties['label'] ?? null),
                ...$this->describeForm($this->repeaterFields($field)),
            ];

            return;
        }

        if ($name === null) {
            return;
        }

        switch ($type) {
            case 'Medias':
                $schema['media_roles'][] = [
                    'name' => $name,
                    'max' => $properties['max'] ?? 1,
                    'crops' => $this->cropsForRole($name),
                ];

                return;

            case 'Browser':
                $schema['browsers'][] = [
                    'name' => $name,
                    'max' => $properties['max'] ?? null,
                    'models' => $this->browserModels($properties),
                ];

                return;

            case 'Files':
                $schema['file_roles'][] = [
                    'name' => $name,
                    'max' => $properties['max'] ?? 1,
                ] + ($this->savesFiles((string) $name) ? [] : [
                    'note' => "Twill doesn't save files for this role until the site adds \"{$name}\" to twill.block_editor.files. Don't set it; tell the user.",
                ]);

                return;

            case 'BlockEditor':
                $schema['nested_editors'][] = [
                    'name' => $name,
                    'allowed_blocks' => $this->allowedBlocks($properties),
                ];

                return;

            default:
                $schema['fields'][] = $this->describeSimpleField($field, $properties);
        }
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    protected function describeSimpleField(object $field, array $properties): array
    {
        $described = [
            'name' => $properties['name'],
            'type' => strtolower(class_basename($field)),
            // Twill's IsTranslatable trait stores the flag as $translated.
            'translatable' => (bool) ($properties['translated'] ?? $properties['translatable'] ?? false),
        ];

        $described += $this->describeOptions($field, $properties['options'] ?? null);

        if (isset($properties['default']) && (is_scalar($properties['default']) || is_array($properties['default']))) {
            $described['default'] = $properties['default'];
        }

        if (! empty($properties['note'])) {
            $described['note'] = $this->stringOrNull($properties['note']);
        }

        return $described;
    }

    /**
     * The choices of a field with Twill's HasOptions trait (Select, Radios,
     * Checkboxes, MultiSelect). Other fields use the word for something else:
     * a Wysiwyg's options are its editor's settings.
     *
     * A closure runs the site's own code, so one that fails leaves the options
     * out rather than taking the whole block list down with it.
     *
     * @return array{options?: array<int, array<string, mixed>>, options_total?: int}
     */
    protected function describeOptions(object $field, mixed $options): array
    {
        if (! in_array(HasOptions::class, class_uses_recursive($field), true)) {
            return [];
        }

        $listed = [];
        $total = 0;

        try {
            $options = $options instanceof Closure ? $options() : $options;

            if (! is_iterable($options)) {
                return [];
            }

            foreach ($options as $key => $option) {
                if (++$total <= self::MAX_LISTED_OPTIONS) {
                    $listed[] = $this->describeOption($option, $key);
                }
            }
        } catch (Throwable) {
            return [];
        }

        return ['options' => $listed] + ($total > self::MAX_LISTED_OPTIONS ? ['options_total' => $total] : []);
    }

    /**
     * One option in any form Twill takes: an Option, an array holding its value,
     * label and selectable (named, or in that order), or value => label.
     *
     * @return array{value: int|string, label: string, selectable?: false}
     */
    protected function describeOption(mixed $option, int|string $key): array
    {
        $parts = match (true) {
            $option instanceof Option => $option->toArray(),
            is_array($option) => $option,
            default => ['value' => $key, 'label' => $option],
        };

        $value = $parts['value'] ?? $parts[0]
            ?? throw new UnexpectedValueException('An option has no value.');
        $label = $this->stringOrNull($parts['label'] ?? $parts[1] ?? null) ?? (string) $value;
        $selectable = (bool) ($parts['selectable'] ?? $parts[2] ?? true);

        return ['value' => $value, 'label' => $label] + ($selectable ? [] : ['selectable' => false]);
    }

    /**
     * The block names a nested editor takes. Twill also accepts class names in
     * that list, and an editor without a list takes every block it does not
     * exclude.
     *
     * @param  array<string, mixed>  $properties
     * @return array<int, string>
     */
    protected function allowedBlocks(array $properties): array
    {
        $blocks = array_values($properties['blocks'] ?? []);

        if ($blocks === []) {
            return collect(generate_list_of_available_blocks([], [], false, $properties['excludeBlocks'] ?? []))
                ->pluck('name')
                ->all();
        }

        return array_map(
            fn ($block) => is_subclass_of($block, TwillBlockComponent::class) ? $block::getBlockIdentifier() : $block,
            $blocks
        );
    }

    /**
     * Resolve a Browser field's target model classes. Twill stores a single
     * target as $moduleName and multiple targets as $modules entries.
     *
     * @param  array<string, mixed>  $properties
     * @return array<int, string>
     */
    protected function browserModels(array $properties): array
    {
        $models = [];

        if (! empty($properties['moduleName'])) {
            $models[] = $this->modelFromModuleName((string) $properties['moduleName']);
        }

        foreach ($properties['modules'] ?? [] as $module) {
            $moduleName = is_array($module) ? ($module['name'] ?? null) : $module;

            if (is_string($moduleName) && $moduleName !== '') {
                $models[] = class_exists($moduleName) ? $moduleName : $this->modelFromModuleName($moduleName);
            }
        }

        return array_values(array_unique(array_filter($models)));
    }

    protected function modelFromModuleName(string $moduleName): ?string
    {
        try {
            return getModelByModuleName($moduleName);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function cropsForRole(string $role): array
    {
        try {
            $crops = TwillBlocks::getAllCropConfigs()[$role] ?? [];
        } catch (Throwable) {
            $crops = [];
        }

        return collect($crops)->map(fn ($definitions, $crop) => [
            'crop' => $crop,
            'ratios' => collect($definitions)->map(fn ($definition) => $definition['name'] ?? 'default')->all(),
        ])->values()->all();
    }

    /**
     * Read all object properties (including protected) defensively.
     *
     * @return array<string, mixed>
     */
    protected function extractProperties(object $object): array
    {
        $properties = [];
        $reflection = new ReflectionObject($object);

        do {
            foreach ($reflection->getProperties() as $property) {
                if (array_key_exists($property->getName(), $properties)) {
                    continue;
                }

                $property->setAccessible(true);

                if ($property->isInitialized($object)) {
                    $properties[$property->getName()] = $property->getValue($object);
                }
            }
        } while ($reflection = $reflection->getParentClass());

        return $properties;
    }

    protected function stringOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return is_scalar($value) || $value instanceof \Stringable ? (string) $value : null;
    }
}
