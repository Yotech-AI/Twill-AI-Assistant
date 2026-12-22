<?php

use A17\Twill\Models\Block;
use A17\Twill\Models\Media;
use Illuminate\Database\Eloquent\Relations\Relation;
use Laravel\Mcp\Server\Testing\TestResponse;
use TwillAi\Mcp\Servers\TwillContentServer;
use TwillAi\Mcp\Tools\CreateContent;
use TwillAi\Mcp\Tools\UpdateContent;
use TwillAi\Services\ContentSerializer;
use TwillAi\Tests\Fixtures\Models\Article;
use TwillAi\Tests\Fixtures\Repositories\ArticleRepository;

/**
 * Images and links on the items of an inline repeater, over MCP and down to
 * what Twill stores and gives its own edit form.
 */
beforeEach(function () {
    config()->set('twill-ai.modules.articles.block_editors.default', [
        'fixture-text', 'fixture-faq', 'fixture-section', 'fixture-slider', 'fixture-gallery', 'fixture-stack',
    ]);

    // A browser names its module; Twill finds the model under this namespace.
    config()->set('twill.namespace', 'TwillAi\\Tests\\Fixtures');

    $this->morphMap = Relation::morphMap();
});

afterEach(function () {
    Relation::morphMap($this->morphMap, false);
});

function repeaterMedia(string $name = 'photo.jpg'): Media
{
    return Media::create([
        'uuid' => 'fixtures/'.$name, 'filename' => $name, 'alt_text' => $name, 'caption' => '', 'width' => 1600, 'height' => 900,
    ]);
}

function repeaterTarget(string $title = 'Target'): Article
{
    return app(ArticleRepository::class)->create(['published' => false, 'en' => ['title' => $title, 'active' => true]]);
}

function createWithBlocks(array $blocks): TestResponse
{
    return TwillContentServer::tool(CreateContent::class, [
        'module' => 'articles',
        'payload' => json_encode([
            'fields' => ['title' => ['en' => 'Entry']],
            'locales' => ['en'],
            'blocks' => ['default' => $blocks],
        ]),
        'external_ref' => uniqid('repeater-'),
    ]);
}

function updateBlocks(Article $article, array $blocks): TestResponse
{
    return TwillContentServer::tool(UpdateContent::class, [
        'module' => 'articles',
        'id' => $article->id,
        'payload' => json_encode(['blocks' => ['default' => $blocks]]),
    ]);
}

function latestArticle(): Article
{
    return Article::query()->latest('id')->firstOrFail();
}

/**
 * @return array<int, array<string, mixed>>
 */
function storedBlocks(Article $article): array
{
    return app(ContentSerializer::class)->toPayload('articles', $article->fresh())['blocks']['default'];
}

/**
 * The same tree without block ids, which every update replaces.
 */
function withoutBlockIds(array $blocks): array
{
    return array_map(function (array $block) {
        unset($block['id']);
        $block['children'] = array_map(withoutBlockIds(...), $block['children']);

        return $block;
    }, $blocks);
}

function repeaterItem(Article $article, string $childKey): Block
{
    return $article->fresh()->blocks()->where('child_key', $childKey)->firstOrFail();
}

/**
 * @return array<string, mixed>
 */
function slide(Media $media, Article $target, array $extra = []): array
{
    return ['content' => ['caption' => ['en' => 'Slide']], 'medias' => ['slide_image' => [$media->id]], 'browsers' => ['page' => [$target->id]]] + $extra;
}

it('stores an image and a link on a repeater item on create', function () {
    $media = repeaterMedia();
    $target = repeaterTarget();

    createWithBlocks([['type' => 'fixture-slider', 'children' => ['slides' => [slide($media, $target)]]]])
        ->assertOk()->assertHasNoErrors();

    $article = latestArticle();
    $item = repeaterItem($article, 'slides');

    expect($item->type)->toBe('dynamic-repeater-slides')
        ->and($item->hasImage('slide_image'))->toBeTrue()
        ->and($item->medias->pluck('id')->all())->toBe([$media->id])
        ->and($item->getRelated('page')->pluck('id')->all())->toBe([$target->id]);

    $form = app(ArticleRepository::class)->getFormFields($article->fresh());

    expect($form['blocksMedias']["blocks[{$item->id}][slide_image]"][0]['id'])->toBe($media->id)
        ->and($form['blocksBrowsers']["blocks[{$item->id}][page]"][0]['id'])->toBe($target->id);
});

it('stores an image on a repeater item on update', function () {
    createWithBlocks([['type' => 'fixture-slider', 'children' => ['slides' => [['content' => ['caption' => ['en' => 'Bare']]]]]]])
        ->assertHasNoErrors();

    $article = latestArticle();
    expect(repeaterItem($article, 'slides')->hasImage('slide_image'))->toBeFalse();

    $media = repeaterMedia();
    $blocks = storedBlocks($article);
    $blocks[0]['children']['slides'][0]['medias'] = ['slide_image' => [$media->id]];

    updateBlocks($article, $blocks)->assertOk()->assertHasNoErrors();

    $item = repeaterItem($article, 'slides');
    $form = app(ArticleRepository::class)->getFormFields($article->fresh());

    expect($item->hasImage('slide_image'))->toBeTrue()
        ->and($item->content['caption'])->toBe(['en' => 'Bare'])
        ->and($form['blocksMedias']["blocks[{$item->id}][slide_image]"][0]['id'])->toBe($media->id);
});

it('takes images and links in a repeater inside a repeater', function () {
    $media = repeaterMedia();
    $target = repeaterTarget();

    createWithBlocks([['type' => 'fixture-slider', 'children' => ['slides' => [slide($media, $target, ['children' => ['buttons' => [
        ['content' => ['text' => ['en' => 'Go']], 'medias' => ['button_icon' => [$media->id]], 'browsers' => ['target' => [$target->id]]],
    ]]])]]]])->assertOk()->assertHasNoErrors();

    $button = repeaterItem(latestArticle(), 'buttons');

    expect($button->hasImage('button_icon'))->toBeTrue()
        ->and($button->getRelated('target')->pluck('id')->all())->toBe([$target->id])
        ->and($button->parent_id)->toBe(repeaterItem(latestArticle(), 'slides')->id);
});

it('takes images and links in a repeater inside a nested block editor', function () {
    $media = repeaterMedia();
    $target = repeaterTarget();

    createWithBlocks([['type' => 'fixture-stack', 'children' => ['stack_content' => [
        ['type' => 'fixture-slider', 'children' => ['slides' => [slide($media, $target)]]],
    ]]]])->assertOk()->assertHasNoErrors();

    $item = repeaterItem(latestArticle(), 'slides');

    expect($item->hasImage('slide_image'))->toBeTrue()
        ->and($item->getRelated('page')->pluck('id')->all())->toBe([$target->id]);
});

it('refuses an unknown role or browser on a repeater item and names the allowed ones', function (array $item, array $expected) {
    $response = createWithBlocks([['type' => 'fixture-slider', 'children' => ['slides' => [$item]]]]);

    $response->assertHasErrors();

    foreach ($expected as $text) {
        $response->assertSee($text);
    }

    expect(Article::count())->toBe(0);
})->with([
    'media role' => [['medias' => ['nope' => [1]]], ['nope', 'Allowed: slide_image']],
    'browser' => [['browsers' => ['nope' => [1]]], ['nope', 'Allowed: page']],
    'role in a repeater inside it' => [
        ['children' => ['buttons' => [['medias' => ['slide_image' => [1]]]]]], ['slide_image', 'Allowed: button_icon'],
    ],
]);

it('refuses an image, link or link type that does not exist', function (array $item, string $expected) {
    createWithBlocks([['type' => 'fixture-slider', 'children' => ['slides' => [$item]]]])->assertHasErrors()->assertSee($expected);

    expect(Article::count())->toBe(0);
})->with([
    'media id' => [['medias' => ['slide_image' => [999]]], 'does not exist in the media library'],
    'link id' => [['browsers' => ['page' => [999]]], 'does not exist'],
    'endpointType' => [['browsers' => ['page' => [['id' => 1, 'endpointType' => 'App\\Nope']]]], 'invalid endpointType'],
]);

it('checks two repeaters of the same name each against its own block', function () {
    $media = repeaterMedia();
    $target = repeaterTarget();
    $slider = fn (string $role) => ['type' => 'fixture-slider', 'children' => ['slides' => [['medias' => [$role => [$media->id]]]]]];
    $gallery = fn (string $role) => ['type' => 'fixture-gallery', 'children' => ['slides' => [['medias' => [$role => [$media->id]], 'browsers' => ['credit' => [$target->id]]]]]];

    // Both orders: Twill keeps only one definition of "slides" for the site.
    createWithBlocks([$slider('slide_image'), $gallery('gallery_image')])->assertHasNoErrors();
    $items = latestArticle()->blocks()->where('child_key', 'slides')->orderBy('id')->get();

    expect($items->map(fn (Block $item) => $item->medias->pluck('pivot.role')->all())->all())
        ->toBe([['slide_image'], ['gallery_image']]);

    createWithBlocks([$gallery('gallery_image'), $slider('slide_image')])->assertHasNoErrors();

    createWithBlocks([$slider('gallery_image')])->assertHasErrors()->assertSee('Allowed: slide_image');
    createWithBlocks([$gallery('slide_image')])->assertHasErrors()->assertSee('Allowed: gallery_image');
});

it('keeps every image and link when get_content\'s blocks are sent back unchanged', function (bool $withMorphMap) {
    if ($withMorphMap) {
        Relation::morphMap(['article' => Article::class]);
    }

    $media = repeaterMedia();
    $second = repeaterMedia('second.jpg');
    $target = repeaterTarget();
    $button = ['content' => ['text' => ['en' => 'Go']], 'medias' => ['button_icon' => [$second->id]], 'browsers' => ['target' => [$target->id]]];

    createWithBlocks([
        ['type' => 'fixture-section', 'medias' => ['background' => [$media->id]], 'browsers' => ['related_articles' => [$target->id]]],
        ['type' => 'fixture-slider', 'children' => ['slides' => [
            slide($media, $target, ['children' => ['buttons' => [$button]]]),
            slide($second, $target),
        ]]],
        ['type' => 'fixture-gallery', 'children' => ['slides' => [['medias' => ['gallery_image' => [$media->id]], 'browsers' => ['credit' => [$target->id]]]]]],
        ['type' => 'fixture-stack', 'children' => ['stack_content' => [
            ['type' => 'fixture-slider', 'children' => ['slides' => [slide($media, $target)]]],
        ]]],
    ])->assertHasNoErrors();

    $article = latestArticle();
    $before = storedBlocks($article);
    $first = $before[1]['children']['slides'][0];

    // Guards against comparing two empty trees.
    expect($first['browsers']['page'])->toBe([['id' => $target->id, 'endpointType' => $withMorphMap ? 'article' : Article::class]])
        ->and($first['medias']['slide_image'][0]['id'])->toBe($media->id)
        ->and($first['children']['buttons'][0]['browsers']['target'][0]['id'])->toBe($target->id);

    updateBlocks($article, $before)->assertOk()->assertHasNoErrors();
    expect(withoutBlockIds(storedBlocks($article)))->toEqual(withoutBlockIds($before));

    // And once more, from what the first update stored.
    updateBlocks($article, storedBlocks($article))->assertOk()->assertHasNoErrors();
    expect(withoutBlockIds(storedBlocks($article)))->toEqual(withoutBlockIds($before))
        ->and(repeaterItem($article, 'slides')->getRelated('page')->pluck('id')->all())->toBe([$target->id]);
})->with(['without a morph map' => false, 'with a morph map' => true]);

it('keeps an existing link whose target is in the trash', function () {
    $target = repeaterTarget();

    createWithBlocks([['type' => 'fixture-slider', 'children' => ['slides' => [slide(repeaterMedia(), $target)]]]])->assertHasNoErrors();
    $article = latestArticle();
    $target->delete();

    updateBlocks($article, storedBlocks($article))->assertOk()->assertHasNoErrors();

    expect(storedBlocks($article)[0]['children']['slides'][0]['browsers']['page'][0]['id'])->toBe($target->id);
});

it('still takes the payloads of 1.4.0', function () {
    $media = repeaterMedia();
    $target = repeaterTarget();

    createWithBlocks([
        ['type' => 'fixture-faq', 'content' => ['intro' => ['en' => 'FAQ']], 'children' => ['faq_items' => [
            ['content' => ['question' => ['en' => 'Q'], 'answer' => ['en' => 'A']]],
        ]]],
        ['type' => 'fixture-section', 'medias' => ['background' => [$media->id]], 'browsers' => ['related_articles' => [$target->id]], 'children' => ['section_content' => [
            ['type' => 'fixture-text', 'content' => ['body' => ['en' => 'Nested']]],
            ['type' => 'fixture-faq', 'children' => ['faq_items' => [['content' => ['question' => ['en' => 'Q2']]]]]],
        ]]],
    ])->assertOk()->assertHasNoErrors();

    [$faq, $section] = storedBlocks(latestArticle());

    expect($faq['children']['faq_items'][0]['content']['question'])->toBe(['en' => 'Q'])
        ->and($section['medias']['background'][0]['id'])->toBe($media->id)
        ->and($section['browsers']['related_articles'][0]['id'])->toBe($target->id)
        ->and(array_column($section['children']['section_content'], 'type'))->toBe(['fixture-text', 'fixture-faq'])
        ->and($section['children']['section_content'][1]['children']['faq_items'][0]['content']['question'])->toBe(['en' => 'Q2']);
});

it('clears an image and a link that are sent as an empty list', function () {
    createWithBlocks([['type' => 'fixture-slider', 'children' => ['slides' => [slide(repeaterMedia(), repeaterTarget())]]]])->assertHasNoErrors();

    $article = latestArticle();
    $blocks = storedBlocks($article);
    $blocks[0]['children']['slides'][0]['medias']['slide_image'] = [];
    $blocks[0]['children']['slides'][0]['browsers']['page'] = [];

    updateBlocks($article, $blocks)->assertOk()->assertHasNoErrors();

    $item = repeaterItem($article, 'slides');

    expect($item->hasImage('slide_image'))->toBeFalse()
        ->and($item->getRelated('page'))->toBeEmpty();
});

it('takes a nested block editor inside a repeater, with only the blocks its form allows', function () {
    $panel = fn (string $type) => [['type' => 'fixture-stack', 'children' => ['panels' => [
        ['children' => ['panel_content' => [['type' => $type, 'content' => ['body' => ['en' => 'Panel']]]]]],
    ]]]];

    createWithBlocks($panel('fixture-text'))->assertOk()->assertHasNoErrors();

    $article = latestArticle();
    expect(repeaterItem($article, 'panel_content')->type)->toBe('fixture-text');

    updateBlocks($article, storedBlocks($article))->assertOk()->assertHasNoErrors();
    expect(repeaterItem($article, 'panel_content')->content['body'])->toBe(['en' => 'Panel']);

    createWithBlocks($panel('fixture-faq'))->assertHasErrors()->assertSee('Allowed: fixture-text');
});

it('updates an entry that has a link of its own on a site with a morph map', function () {
    Relation::morphMap(['article' => Article::class]);

    $target = repeaterTarget();
    $article = repeaterTarget('Source');

    $article->saveRelated([['id' => $target->id, 'endpointType' => 'article']], 'related_articles');

    TwillContentServer::tool(UpdateContent::class, [
        'module' => 'articles',
        'id' => $article->id,
        'payload' => json_encode(['fields' => ['title' => ['en' => 'Renamed']]]),
    ])->assertOk()->assertHasNoErrors();

    expect($article->fresh()->getRelated('related_articles')->pluck('id')->all())->toBe([$target->id])
        ->and($article->fresh()->translate('en')->title)->toBe('Renamed');
});
