<?php

use A17\Twill\Models\Block;
use A17\Twill\Models\File;
use A17\Twill\Models\Media;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Tools\Request;
use TwillAi\Services\BlockSchemaService;
use TwillAi\Tests\Fixtures\Models\Article;
use TwillAi\Tests\Fixtures\Repositories\ArticleRepository;
use TwillAi\Tools\CreateContent;
use TwillAi\Tools\GetContent;
use TwillAi\Tools\ListBlocks;
use TwillAi\Tools\UpdateContent;

/**
 * Files, images and links of blocks, through the tools the model calls and
 * down to the rows Twill stores and the data its edit form gets.
 *
 * fixture-card has the same roles on the block, on a block in its nested
 * editor and on its repeater items.
 */
beforeEach(function () {
    config()->set('twill-ai.modules.articles.block_editors.default', ['fixture-card', 'fixture-text']);
    config()->set('twill.block_editor.files', ['icon', 'downloads', 'badge']);
    // A browser names its module; Twill finds the model under this namespace.
    config()->set('twill.namespace', 'TwillAi\\Tests\\Fixtures');
});

function cardFile(string $name = 'icon.svg'): File
{
    return File::create(['uuid' => 'files/'.$name, 'filename' => $name, 'size' => 2048]);
}

function cardImage(string $name = 'photo.jpg'): Media
{
    return Media::create([
        'uuid' => 'fixtures/'.$name, 'filename' => $name, 'alt_text' => 'Library '.$name, 'caption' => '', 'width' => 1600, 'height' => 900,
    ]);
}

function cardTarget(): Article
{
    return app(ArticleRepository::class)->create(['published' => false, 'en' => ['title' => 'Target', 'active' => true]]);
}

function imagesPerLanguage(bool $on = true): void
{
    config()->set('twill.media_library.translated_form_fields', $on);
}

/**
 * @return array<string, mixed>
 */
function cardTool(string $tool, array $arguments): array
{
    if (isset($arguments['payload'])) {
        $arguments['payload'] = json_encode($arguments['payload']);
    }

    $answer = (string) app($tool)->handle(new Request(['module' => 'articles'] + $arguments));

    return json_decode($answer, true) ?? ['error' => $answer];
}

function createCards(array $blocks, array $payload = []): Article
{
    $answer = cardTool(CreateContent::class, ['payload' => $payload + [
        'fields' => ['title' => ['en' => 'Entry']], 'locales' => ['en'], 'blocks' => ['default' => $blocks],
    ]]);

    expect($answer)->toHaveKey('created', true);

    return Article::findOrFail($answer['id']);
}

function updateCards(Article $article, array $payload): void
{
    expect(cardTool(UpdateContent::class, ['id' => $article->id, 'payload' => $payload]))->toHaveKey('updated', true);
}

/**
 * The error of a payload that has to be refused, with nothing stored.
 */
function refusedCards(array $blocks): string
{
    $answer = cardTool(CreateContent::class, ['payload' => [
        'fields' => ['title' => ['en' => 'Entry']], 'blocks' => ['default' => $blocks],
    ]]);

    expect($answer)->not->toHaveKey('created')->and(Article::count())->toBe(0);

    return json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/**
 * get_content's own answer.
 *
 * @return array<string, mixed>
 */
function cardContent(Article $article): array
{
    return cardTool(GetContent::class, ['id' => $article->id]);
}

/**
 * The three places of one card: itself, the block in it and its repeater item.
 *
 * @return array<string, Block>
 */
function cardPlaces(Article $article): array
{
    $blocks = $article->fresh()->blocks()->get();

    return [
        'block' => $blocks->whereNull('parent_id')->firstOrFail(),
        'nested block' => $blocks->where('child_key', 'card_content')->firstOrFail(),
        'repeater item' => $blocks->where('child_key', 'card_items')->firstOrFail(),
    ];
}

/**
 * A card with the same attachments in all three places.
 *
 * @return array<string, mixed>
 */
function cardWith(array $attachments): array
{
    return ['type' => 'fixture-card', 'content' => ['heading' => ['en' => 'Card']]] + $attachments + ['children' => [
        'card_content' => [['type' => 'fixture-card', 'content' => ['heading' => ['en' => 'Nested']]] + $attachments],
        'card_items' => [['content' => ['text' => ['en' => 'Item']]] + $attachments],
    ]];
}

/**
 * Every image, file and link row of the entry's blocks, by the block's place
 * in the tree: what the database holds, not what the serializer makes of it.
 *
 * @return array<string, array<string, array<int, mixed>>>
 */
function attachmentRows(Article $article): array
{
    $rows = [];

    foreach ($article->fresh()->blocks()->orderBy('position')->get() as $block) {
        $of = fn (string $table, string $morph) => DB::table($table)
            ->where($morph.'_type', $block->getMorphClass())->where($morph.'_id', $block->id)->orderBy('id')->get();

        $rows[($block->parent_id ? $block->child_key : 'top').'#'.$block->position] = [
            'medias' => $of('twill_mediables', 'mediable')->map(fn ($row) => [
                'metadatas' => json_decode($row->metadatas, true),
            ] + (array) collect($row)->only(['media_id', 'role', 'crop', 'locale', 'ratio', 'crop_x', 'crop_y', 'crop_w', 'crop_h', 'position'])->all())
                ->sortBy(fn (array $row) => json_encode([$row['role'], $row['locale'], $row['position'], $row['crop']]))->values()->all(),
            'files' => $of('twill_fileables', 'fileable')
                ->map(fn ($row) => collect($row)->only(['file_id', 'role', 'locale', 'position'])->all())
                ->sortBy(fn (array $row) => json_encode([$row['role'], $row['locale'], $row['position']]))->values()->all(),
            'links' => $of('twill_related', 'subject')
                ->map(fn ($row) => collect($row)->only(['browser_name', 'related_id', 'related_type', 'position'])->all())->all(),
        ];
    }

    ksort($rows);

    return $rows;
}

/**
 * An entry saved with the form data Twill's own admin submits: files, images
 * with crops and custom texts, and a link, in all three places.
 */
function adminSavedCard(): Article
{
    $target = cardTarget();
    $perLanguage = (bool) config('twill.media_library.translated_form_fields');
    $files = [cardFile('en.svg'), cardFile('nl.svg'), cardFile('a.pdf'), cardFile('b.pdf')];
    $images = [cardImage('en.jpg'), cardImage('nl.jpg'), cardImage('second.jpg')];

    $crop = fn (string $name, ?int $x) => ['name' => $name, 'x' => $x, 'y' => $x, 'width' => $x === null ? null : 800, 'height' => $x === null ? null : 450];
    $image = fn (Media $media, int $x, mixed $alt) => [
        'id' => $media->id,
        'crops' => ['default' => $crop('default', $x), 'mobile' => $crop('mobile', $x + 5)],
        'metadatas' => ['custom' => ['altText' => $alt, 'caption' => null, 'video' => null]],
    ];

    $attachments = fn (int $x) => [
        'medias' => ($perLanguage ? [
            'photo[en]' => [$image($images[0], $x, 'Own alt EN'), $image($images[2], $x + 1, null)],
            'photo[nl]' => [$image($images[1], $x + 2, 'Eigen alt NL')],
        ] : [
            'photo' => [$image($images[0], $x, ['en' => 'Own alt EN', 'nl' => 'Eigen alt NL']), $image($images[2], $x + 1, null)],
        ]) + [
            'icon[en]' => [['id' => $files[0]->id]],
            'icon[nl]' => [['id' => $files[1]->id]],
            'downloads[en]' => [['id' => $files[3]->id], ['id' => $files[2]->id]],
        ],
        'browsers' => ['page' => [['id' => $target->id, 'endpointType' => Article::class]]],
    ];

    $schema = app(BlockSchemaService::class);
    $card = $schema->componentFor('fixture-card');

    return app(ArticleRepository::class)->create([
        'published' => false,
        'en' => ['title' => 'Admin', 'active' => true],
        'blocks' => [[
            'id' => 1, 'type' => $card, 'editor_name' => 'default', 'content' => ['heading' => ['en' => 'Card', 'nl' => 'Kaart']],
            ...$attachments(10),
            'blocks' => [
                'card_content' => [[
                    'id' => 2, 'type' => $card, 'is_repeater' => false, 'content' => ['heading' => ['en' => 'Nested']], ...$attachments(20), 'blocks' => [],
                ]],
                'card_items' => [[
                    'id' => 3, 'type' => $schema->repeaterComponentFor('card_items'), 'is_repeater' => true, 'content' => ['text' => ['en' => 'Item']], ...$attachments(30), 'blocks' => [],
                ]],
            ],
        ]],
    ]);
}

it('lists file fields as file_roles, on a block and in a repeater', function () {
    config()->set('twill.block_editor.files', ['icon']);

    $card = collect(cardTool(ListBlocks::class, [])[0]['blocks'])->firstWhere('block', 'fixture-card');

    foreach ([$card, $card['repeaters'][0]] as $owner) {
        [$icon, $downloads] = $owner['file_roles'];

        expect($icon)->toBe(['name' => 'icon', 'max' => 1])
            ->and($downloads['name'])->toBe('downloads')
            ->and($downloads['max'])->toBe(3)
            ->and($downloads['note'])->toContain('twill.block_editor.files')
            ->and(array_column($owner['fields'], 'name'))->not->toContain('icon', 'downloads');
    }
});

it('sets a file on a block, a nested block and a repeater item on create', function () {
    $file = cardFile();
    $article = createCards([cardWith(['files' => ['icon' => [$file->id]]])]);
    $form = app(ArticleRepository::class)->getFormFields($article->fresh());

    foreach (cardPlaces($article) as $block) {
        expect($block->file('icon'))->toContain('files/icon.svg')
            ->and($form['blocksFiles']["blocks[{$block->id}][icon][en]"][0]['id'])->toBe($file->id);
    }
});

it('sets a file on a block, a nested block and a repeater item on update', function () {
    $file = cardFile();
    $article = createCards([cardWith([])]);
    $blocks = cardContent($article)['blocks'];

    $blocks['default'][0]['files'] = ['icon' => [$file->id]];
    $blocks['default'][0]['children']['card_content'][0]['files'] = ['icon' => [$file->id]];
    $blocks['default'][0]['children']['card_items'][0]['files'] = ['icon' => [$file->id]];
    updateCards($article, ['blocks' => $blocks]);

    $form = app(ArticleRepository::class)->getFormFields($article->fresh());

    foreach (cardPlaces($article) as $block) {
        expect($block->file('icon'))->toContain('files/icon.svg')
            ->and($form['blocksFiles']["blocks[{$block->id}][icon][en]"][0]['id'])->toBe($file->id);
    }
});

it('stores a plain list under the app\'s default locale, whatever the first locale is', function (bool $perLanguage) {
    imagesPerLanguage($perLanguage);
    config()->set('app.locale', 'nl');

    $article = createCards([cardWith(['files' => ['icon' => [cardFile()->id]], 'medias' => ['photo' => [cardImage()->id]]])]);

    foreach (cardPlaces($article) as $block) {
        expect($block->files->pluck('pivot.locale')->all())->toBe(['nl'])
            ->and($block->medias->pluck('pivot.locale')->unique()->all())->toBe(['nl']);
    }
})->with(['images per language' => true, 'one image for all languages' => false]);

it('gives each language its own file', function () {
    [$en, $nl] = [cardFile('en.svg'), cardFile('nl.svg')];
    $article = createCards([cardWith(['files' => ['icon' => ['en' => [$en->id], 'nl' => [$nl->id]]]])]);

    foreach (cardPlaces($article) as $block) {
        expect($block->file('icon', 'en'))->toContain('en.svg')
            ->and($block->file('icon', 'nl'))->toContain('nl.svg');
    }

    expect(cardContent($article)['blocks']['default'][0]['files'])->toBe(['icon' => [
        'en' => [['id' => $en->id, 'filename' => 'en.svg']],
        'nl' => [['id' => $nl->id, 'filename' => 'nl.svg']],
    ]]);
});

it('gives each language its own image, on the entry and on its blocks', function () {
    imagesPerLanguage();
    [$en, $nl] = [cardImage('en.jpg'), cardImage('nl.jpg')];

    $article = createCards(
        [cardWith(['medias' => ['photo' => ['en' => [$en->id], 'nl' => [$nl->id]]]])],
        ['medias' => ['cover' => ['en' => [$en->id], 'nl' => [$nl->id]]]],
    );

    $byLocale = fn ($model) => $model->medias->mapWithKeys(fn ($media) => [$media->pivot->locale => $media->id])->all();

    expect($byLocale($article->fresh()))->toEqualCanonicalizing(['en' => $en->id, 'nl' => $nl->id]);

    foreach (cardPlaces($article) as $block) {
        expect($byLocale($block)['en'])->toBe($en->id)->and($byLocale($block)['nl'])->toBe($nl->id);
    }

    // One language of the entry's own image; the other stays.
    updateCards($article, ['medias' => ['cover' => ['nl' => [$en->id]]]]);
    $cover = cardContent($article)['medias']['cover'];

    expect(array_map(fn (array $items) => array_column($items, 'id'), $cover))->toEqual(['en' => [$en->id], 'nl' => [$en->id]]);

    // And a plain list is the whole role.
    updateCards($article, ['medias' => ['cover' => [$nl->id]]]);

    expect($byLocale($article->fresh()))->toBe(['en' => $nl->id]);
});

it('refuses what it can\'t store, and says what is allowed', function (array $attachments, array $expected) {
    [$file, $image] = [cardFile()->id, cardImage()->id];
    $attachments = json_decode(strtr(json_encode($attachments), ['"FILE"' => $file, '"IMAGE"' => $image]), true);

    $asBlock = refusedCards([['type' => 'fixture-card'] + $attachments]);
    $asItem = refusedCards([['type' => 'fixture-card', 'children' => ['card_items' => [$attachments]]]]);
    $asNested = refusedCards([['type' => 'fixture-card', 'children' => ['card_content' => [['type' => 'fixture-card'] + $attachments]]]]);

    foreach ($expected as $text) {
        expect($asBlock)->toContain($text)->and($asItem)->toContain($text)->and($asNested)->toContain($text);
    }
})->with([
    'unknown file role' => [['files' => ['nope' => ['FILE']]], ['nope', 'Allowed: icon, downloads']],
    'file id that does not exist' => [['files' => ['icon' => [999]]], ['999', 'does not exist in the file library', 'search_files']],
    'file role under medias' => [['medias' => ['icon' => ['FILE']]], ['is a file role', 'files']],
    'image role under files' => [['files' => ['photo' => ['IMAGE']]], ['is an image role', 'medias']],
    'unknown locale' => [['files' => ['icon' => ['xx' => ['FILE']]]], ['unknown locale', 'en, nl']],
    'a bare id instead of a list' => [['files' => ['icon' => 'FILE']], ['must be an array of file ids']],
    'a text instead of an id' => [['files' => ['icon' => ['arrow.svg']]], ['invalid file reference']],
    'files that is no object' => [['files' => 'arrow.svg'], ['files must be an object']],
    'an image per language where images have none' => [['medias' => ['photo' => ['en' => ['IMAGE']]]], ['must be a plain array of media ids']],
]);

it('refuses a file for a role Twill does not save', function () {
    config()->set('twill.block_editor.files', []);

    expect(refusedCards([['type' => 'fixture-card', 'files' => ['icon' => [cardFile()->id]]]]))->toContain('twill.block_editor.files');
});

it('refuses a file in a role with a crop config when no image has its id', function () {
    imagesPerLanguage();

    expect(refusedCards([['type' => 'fixture-card', 'files' => ['badge' => [cardFile()->id]]]]))->toContain('getCrops()');
});

it('does not give the stray image Twill stores for such a role back as an image', function () {
    imagesPerLanguage();
    $file = cardFile();
    expect(cardImage()->id)->toBe($file->id);

    $article = createCards([['type' => 'fixture-card', 'files' => ['badge' => [$file->id]]]]);
    $before = cardContent($article)['blocks']['default'][0];

    // Guards against a Twill that stores no such row.
    expect($article->blocks()->first()->medias->pluck('pivot.role')->all())->toContain('badge')
        ->and($before['medias'])->toBe([])
        ->and($before['files']['badge']['en'][0]['id'])->toBe($file->id);

    updateCards($article, ['blocks' => ['default' => [$before]]]);

    expect(cardContent($article)['blocks']['default'][0]['files'])->toBe($before['files']);
});

it('keeps everything the admin saved when get_content\'s blocks are sent back', function (bool $perLanguage) {
    imagesPerLanguage($perLanguage);

    $article = adminSavedCard();
    $before = attachmentRows($article);

    // Guards against comparing empty trees.
    expect($before)->toHaveCount(3);

    foreach ($before as $rows) {
        expect($rows['medias'])->toHaveCount($perLanguage ? 6 : 4)
            ->and($rows['files'])->toHaveCount(4)
            ->and($rows['links'])->toHaveCount(1);
    }

    updateCards($article, ['blocks' => cardContent($article)['blocks']]);
    expect(attachmentRows($article))->toEqual($before);

    // And once more, from what the first update stored.
    updateCards($article, ['blocks' => cardContent($article)['blocks']]);
    expect(attachmentRows($article))->toEqual($before);
})->with(['images per language' => true, 'one image for all languages' => false]);

it('keeps crops and custom texts of images sent by their bare id', function (bool $perLanguage) {
    imagesPerLanguage($perLanguage);

    $article = adminSavedCard();
    $before = attachmentRows($article);

    $bare = function (array $block) use (&$bare): array {
        $ids = fn (array $items) => array_column($items, 'id');
        $block['medias'] = array_map(fn (array $role) => array_is_list($role) ? $ids($role) : array_map($ids, $role), $block['medias']);
        $block['children'] = array_map(fn (array $kids) => array_map($bare, $kids), $block['children']);

        return $block;
    };

    updateCards($article, ['blocks' => ['default' => array_map($bare, cardContent($article)['blocks']['default'])]]);

    expect(attachmentRows($article))->toEqual($before);
})->with(['images per language' => true, 'one image for all languages' => false]);

it('keeps the images, files and links a block sent with its id leaves out', function (bool $perLanguage) {
    imagesPerLanguage($perLanguage);

    $article = adminSavedCard();
    $before = attachmentRows($article);

    $strip = function (array $block) use (&$strip): array {
        unset($block['medias'], $block['files'], $block['browsers']);
        $block['children'] = array_map(fn (array $kids) => array_map($strip, $kids), $block['children']);

        return $block;
    };

    updateCards($article, ['blocks' => ['default' => array_map($strip, cardContent($article)['blocks']['default'])]]);

    expect(attachmentRows($article))->toEqual($before);
})->with(['images per language' => true, 'one image for all languages' => false]);

it('clears only the role, language or browser sent as an empty list', function (array $sent, Closure $gone) {
    imagesPerLanguage();

    $article = adminSavedCard();
    $expected = attachmentRows($article);

    $blocks = cardContent($article)['blocks'];
    $clear = function (array $block) use ($sent): array {
        unset($block['medias'], $block['files'], $block['browsers']);

        return $sent + $block;
    };
    $blocks['default'][0] = $clear($blocks['default'][0]);
    $blocks['default'][0]['children'] = array_map(fn (array $kids) => array_map($clear, $kids), $blocks['default'][0]['children']);
    updateCards($article, ['blocks' => $blocks]);

    foreach ($expected as $place => $sections) {
        foreach ($sections as $section => $rows) {
            $expected[$place][$section] = array_values(array_filter($rows, fn (array $row) => ! $gone($section, $row)));
        }
    }

    expect(attachmentRows($article))->toEqual($expected);
})->with([
    'a file role' => [['files' => ['icon' => []]], fn (string $section, array $row) => $section === 'files' && $row['role'] === 'icon'],
    'one language of a file role' => [['files' => ['icon' => ['nl' => []]]], fn (string $section, array $row) => $section === 'files' && $row['role'] === 'icon' && $row['locale'] === 'nl'],
    'every file' => [['files' => []], fn (string $section) => $section === 'files'],
    'one language of an image role' => [['medias' => ['photo' => ['en' => []]]], fn (string $section, array $row) => $section === 'medias' && $row['locale'] === 'en'],
    'an image role' => [['medias' => ['photo' => []]], fn (string $section) => $section === 'medias'],
    'a link' => [['browsers' => ['page' => []]], fn (string $section) => $section === 'links'],
]);

it('gives a block without an id only what it sends', function () {
    $article = adminSavedCard();
    $block = cardContent($article)['blocks']['default'][0];
    unset($block['id'], $block['medias'], $block['files'], $block['browsers']);
    $block['children'] = [];

    updateCards($article, ['blocks' => ['default' => [$block]]]);

    expect(attachmentRows($article))->toBe(['top#1' => ['medias' => [], 'files' => [], 'links' => []]]);
});

it('changes one custom text of an image and keeps its other texts and crops', function () {
    $article = adminSavedCard();
    $block = cardContent($article)['blocks']['default'][0];
    [$first, $second] = array_column($block['medias']['photo'], 'id');

    updateCards($article, ['blocks' => ['default' => [[
        'id' => $block['id'], 'type' => 'fixture-card', 'children' => $block['children'],
        'medias' => ['photo' => [['id' => $first, 'metadatas' => ['altText' => ['nl' => 'Nieuw'], 'caption' => 'Caption']], $second]],
    ]]]]);

    $photo = cardContent($article)['blocks']['default'][0]['medias']['photo'];

    expect($photo[0]['metadatas'])->toBe(['altText' => ['en' => 'Own alt EN', 'nl' => 'Nieuw'], 'caption' => 'Caption', 'video' => null])
        ->and($photo[0]['crops'])->toBe($block['medias']['photo'][0]['crops'])
        ->and($photo[1])->toBe($block['medias']['photo'][1]);
});

it('stores an image so that Twill can read it as an array', function (bool $perLanguage) {
    imagesPerLanguage($perLanguage);
    $image = cardImage();
    $article = createCards([cardWith(['medias' => ['photo' => [$image->id]]])]);

    foreach (cardPlaces($article) as $block) {
        expect($block->medias->map(fn ($media) => json_decode($media->pivot->metadatas, true))->all())
            ->each->toBe(['altText' => null, 'caption' => null, 'video' => null])
            ->and($block->imageAsArray('photo'))->toHaveKeys(['src', 'width', 'height', 'alt', 'caption', 'video'])
            ->and($block->imageAsArray('photo')['alt'])->toBe('Library photo.jpg');
    }
})->with(['images per language' => true, 'one image for all languages' => false]);

it('never touches the entry\'s own files', function () {
    $file = cardFile('manual.pdf');
    $article = createCards([['type' => 'fixture-text', 'content' => ['body' => ['en' => 'Body']]]]);
    $article->files()->attach($file->id, ['role' => 'manual', 'locale' => 'en', 'position' => 1]);

    $manual = fn () => $article->fresh()->files->pluck('id', 'pivot.role')->all();
    expect($manual())->toBe(['manual' => $file->id]);

    updateCards($article, ['fields' => ['title' => ['en' => 'New title']]]);
    expect($manual())->toBe(['manual' => $file->id])
        ->and($article->fresh()->translate('en')->title)->toBe('New title');

    updateCards($article, ['blocks' => cardContent($article)['blocks'], 'medias' => ['cover' => [cardImage()->id]]]);
    expect($manual())->toBe(['manual' => $file->id]);
});

it('does not store an image of the entry as a file on create', function () {
    imagesPerLanguage();
    config()->set('twill.block_editor.files', ['cover']);
    cardFile();

    $article = createCards([], ['medias' => ['cover' => [cardImage()->id]]]);

    expect($article->fresh()->files)->toBeEmpty()
        ->and($article->fresh()->medias)->not->toBeEmpty();
});

it('refuses files for the entry itself', function () {
    $article = createCards([]);
    $answer = cardTool(UpdateContent::class, ['id' => $article->id, 'payload' => ['files' => ['manual' => [cardFile()->id]]]]);

    expect($answer)->not->toHaveKey('updated')
        ->and(json_encode($answer))->toContain('Unknown payload sections: files')
        ->and($article->fresh()->files)->toBeEmpty();
});
