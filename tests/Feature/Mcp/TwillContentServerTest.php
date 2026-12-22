<?php

use A17\Twill\TwillBlocks;
use Laravel\Mcp\Server\Transport\FakeTransporter;
use TwillAi\Mcp\Servers\TwillContentServer;
use TwillAi\Mcp\Tools\CreateContent;
use TwillAi\Mcp\Tools\ListModules;
use TwillAi\Mcp\Tools\SearchFiles;
use TwillAi\Mcp\Tools\UpdateContent;
use TwillAi\Seo\SeoBridgeContract;
use TwillAi\Tests\Fixtures\FakeSeoBridge;
use TwillAi\Tests\Fixtures\Models\Article;

/**
 * `TwillBlocks::$dynamicRepeaters` / `$loadedDynamicRepeaters` are plain
 * class-level statics that Laravel's per-test container reboot never resets, so
 * repeaters registered by an earlier test file leak into this one's
 * block-editor state.
 */
beforeEach(function () {
    TwillBlocks::$dynamicRepeaters = [];
    TwillBlocks::$loadedDynamicRepeaters = [];
});

/**
 * Reads the INSTANCE, not the property default.
 *
 * The SEO tools are appended in the constructor, because their gate is only
 * decided at boot — getDefaultValue() cannot see them and would report nine
 * whatever the truth was.
 *
 * @return array<int, class-string>
 */
function mcpRegisteredTools(): array
{
    // Constructed with laravel/mcp's own fake transport: Transport is an
    // interface with no container binding outside a live MCP request, so
    // app() cannot build the server.
    $server = new TwillContentServer(new FakeTransporter);

    $property = new ReflectionProperty($server, 'tools');
    $property->setAccessible(true);

    return $property->getValue($server);
}

/**
 * The connector's tool surface is a contract, not an implementation detail:
 * docs/test-plan.md has a human counting these, so both counts are pinned.
 */
it('registers exactly the nine content tools without the SEO Suite', function () {
    app()->instance(SeoBridgeContract::class, new FakeSeoBridge(available: false));

    $names = collect(mcpRegisteredTools())->map(fn (string $tool) => app($tool)->name())->all();

    expect($names)->toEqualCanonicalizing([
        'list_modules',
        'get_module_schema',
        'list_blocks',
        'search_content',
        'get_content',
        'search_media',
        'search_files',
        'create_content',
        'update_content',
    ]);
});

it('adds exactly three SEO tools when the Suite is installed', function () {
    app()->instance(SeoBridgeContract::class, new FakeSeoBridge(available: true));

    $names = collect(mcpRegisteredTools())->map(fn (string $tool) => app($tool)->name())->all();

    expect($names)->toHaveCount(12)
        ->toContain('get_seo', 'analyze_seo_text', 'update_seo');
});

it('exposes no tool that can publish, delete or upload', function () {
    app()->instance(SeoBridgeContract::class, new FakeSeoBridge(available: true));

    $names = collect(mcpRegisteredTools())->map(fn (string $tool) => app($tool)->name());

    expect($names->filter(fn (string $name) => preg_match('/publish|delete|upload|attachment/', $name) === 1))
        ->toBeEmpty();
});

it('marks read tools read-only and write tools not', function () {
    // Annotations come back as an array when populated, an empty object when not.
    $readOnly = fn (string $tool) => ((array) app($tool)->toArray()['annotations'])['readOnlyHint'] ?? false;

    expect($readOnly(ListModules::class))->toBeTrue()
        ->and($readOnly(SearchFiles::class))->toBeTrue()
        ->and($readOnly(CreateContent::class))->toBeFalse();
});

it('answers list_modules over MCP', function () {
    TwillContentServer::tool(ListModules::class)
        ->assertOk()
        ->assertHasNoErrors()
        ->assertSee('articles');
});

it('creates content as an unpublished draft', function () {
    $payload = [
        'fields' => [
            'title' => ['en' => 'MCP Draft'],
        ],
        'locales' => ['en'],
        'blocks' => [
            'default' => [
                ['type' => 'fixture-text', 'content' => ['body' => ['en' => '<p>Body</p>']]],
            ],
        ],
    ];

    TwillContentServer::tool(CreateContent::class, [
        'module' => 'articles',
        'payload' => json_encode($payload),
        'external_ref' => 'draft-001',
    ])->assertOk()->assertHasNoErrors()->assertSee('edit_url');

    $article = Article::first();

    expect($article)->not->toBeNull()
        ->and((bool) $article->published)->toBeFalse();
});

it('updates an entry without dropping its blocks', function () {
    TwillContentServer::tool(CreateContent::class, [
        'module' => 'articles',
        'payload' => json_encode([
            'fields' => ['title' => ['en' => 'Before']],
            'locales' => ['en'],
            'blocks' => [
                'default' => [
                    ['type' => 'fixture-text', 'content' => ['body' => ['en' => '<p>Body</p>']]],
                ],
            ],
        ]),
        'external_ref' => 'update-001',
    ])->assertHasNoErrors();

    $article = Article::first();
    $blocksBefore = $article->blocks()->count();

    expect($blocksBefore)->toBeGreaterThan(0);

    TwillContentServer::tool(UpdateContent::class, [
        'module' => 'articles',
        'id' => $article->id,
        'payload' => json_encode([
            'fields' => ['title' => ['en' => 'After']],
            'locales' => ['en'],
        ]),
    ])->assertOk()->assertHasNoErrors();

    $article->refresh();

    expect($article->getTranslation('en')->title)->toBe('After')
        ->and($article->blocks()->count())->toBe($blocksBefore)
        ->and((bool) $article->published)->toBeFalse();
});

it('keeps the locales an MCP update does not send', function () {
    TwillContentServer::tool(CreateContent::class, [
        'module' => 'articles',
        'payload' => json_encode([
            'fields' => ['title' => ['en' => 'Before', 'nl' => 'Voor']],
            'locales' => ['en', 'nl'],
        ]),
        'external_ref' => 'locales-001',
    ])->assertHasNoErrors();

    $article = Article::first();

    TwillContentServer::tool(UpdateContent::class, [
        'module' => 'articles',
        'id' => $article->id,
        'payload' => json_encode(['fields' => ['title' => ['en' => 'After']]]),
    ])->assertOk()->assertHasNoErrors();

    $article->refresh();

    expect($article->getTranslation('en')->title)->toBe('After')
        ->and($article->getTranslation('nl')->title)->toBe('Voor');
});

it('reports a failed create as an MCP error rather than a success', function () {
    TwillContentServer::tool(CreateContent::class, [
        'module' => 'no_such_module',
        'payload' => '{}',
        'external_ref' => 'bad-module',
    ])->assertHasErrors();

    expect(Article::count())->toBe(0);
});

it('rejects a payload that is not valid JSON', function () {
    TwillContentServer::tool(CreateContent::class, [
        'module' => 'articles',
        'payload' => 'not json at all',
        'external_ref' => 'bad-json',
    ])->assertHasErrors();
});
