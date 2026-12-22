<?php

namespace TwillAi\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;
use TwillAi\Exceptions\TwillAiException;
use TwillAi\Services\ModuleRegistry;
use TwillAi\Services\PayloadBuilder;
use TwillAi\Services\PromptComposer;
use TwillAi\Tools\Concerns\HandlesToolErrors;

class CreateContent implements Tool
{
    use HandlesToolErrors;

    public function __construct(
        protected ModuleRegistry $registry,
        protected PayloadBuilder $builder,
        protected PromptComposer $prompts,
    ) {}

    public function name(): string
    {
        return 'create_content';
    }

    public function description(): Stringable|string
    {
        $payloadExample = $this->prompts->createPayloadExample();
        $perLanguageNote = $this->prompts->perLanguageNote();

        return <<<DESC
Create a new CMS entry as a DRAFT (publishing is impossible for you and stays human-only). Slugs are generated automatically from the title per locale.

The "payload" argument is a JSON object string with these sections (all optional except fields):
{$payloadExample}
The editor key and every block name above are examples taken from this site's registry — always confirm them with get_module_schema and list_blocks. Never guess one, and never add or strip a prefix.

A block's "children" attaches child content, keyed by name (see the block in list_blocks):
- INLINE REPEATERS (a "repeaters" key on the block, e.g. a list of questions on an FAQ block): each item is {"content": {...}} with NO "type". An item also takes its own "medias" and "browsers", and its own "files", as listed under that repeater, e.g. {"content": {...}, "medias": {"<media role>": [55]}, "files": {"<file role>": [12]}}.
- NESTED BLOCK EDITORS (a "nested_editors" key): each item is a FULL block {"type": "...", "content": {...}, "children": {...}}, where "type" must be one of that editor's allowed_blocks. These nest as deep as the blocks allow.
Putting a block in the wrong editor (top-level or nested) is rejected — a block can only go where its editor's allowed list permits.

Nested-editor shape, using the names list_blocks returns for the block you are filling:
"children": {"<nested_editor name>": [{"type": "<one of its allowed_blocks>", "content": {...}, "children": {...}}]}

A block or repeater item takes images under "medias", by the names in its "media_roles", and files (an SVG icon, a PDF) under "files", by the names in its "file_roles". Media ids come from search_media and file ids from search_files: two libraries, each with its own ids. {$perLanguageNote}
An image that needs its own text in this one place is an object: {"id": 55, "metadatas": {"altText": "...", "caption": "...", "video": null}}, each text plain or keyed by locale. Leave a text out, or null, to show the media library's.
The entry itself has "medias" but takes no "files": those are set by a human.

A block or repeater item may also carry its own "browsers" for internal links, e.g. a hero's "primary_page": [12], where the id comes from search_content. A field with "options" in list_blocks takes only one of those values.

Translated fields and translated block fields are objects keyed by locale; in a single-language project send plain values (the schema shows translatable: false). Relation ids come from search_content. Use get_module_schema and list_blocks first so every name is exact.
Returns the new entry's id and edit_url — share the edit_url with the user.
DESC;
    }

    public function handle(Request $request): Stringable|string
    {
        return $this->guard(function () use ($request) {
            $module = (string) $request['module'];

            $this->registry->assertAllows($module, 'create');

            if ($this->registry->isSingleton($module)) {
                throw new TwillAiException("\"{$module}\" is a singleton module — it can only be updated.");
            }

            $payload = $this->decodeJsonArgument($request->offsetExists('payload') ? $request['payload'] : null, 'payload');

            $fields = $this->builder->buildForCreate($module, $payload);

            $repository = $this->registry->repository($module);

            // The agent can't set the entry's own files. Without this, Twill
            // would store an image of the entry as a file too when its role is
            // also in twill.block_editor.files.
            $repository->addIgnoreFieldsBeforeSave(['files']);

            $entry = $repository->create($fields);

            return [
                'created' => true,
                'status' => 'draft',
                'module' => $module,
                'id' => $entry->id,
                'edit_url' => $this->registry->editUrl($module, $entry->id),
            ];
        });
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'module' => $schema->string()->description('Module key from list_modules.')->required(),
            'payload' => $schema->string()->description('The content payload as a JSON object string (see tool description for the exact shape).')->required(),
        ];
    }
}
