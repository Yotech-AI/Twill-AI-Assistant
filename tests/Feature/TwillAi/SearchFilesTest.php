<?php

use A17\Twill\Models\File;
use Laravel\Ai\Tools\Request;
use TwillAi\Agents\TwillAssistant;
use TwillAi\Models\Chat;
use TwillAi\Tools\SearchFiles;

/**
 * @return array<string, mixed>
 */
function searchFiles(array $arguments = []): array
{
    return json_decode((string) app(SearchFiles::class)->handle(new Request($arguments)), true);
}

function libraryFile(string $name): File
{
    return File::create(['uuid' => 'files/'.$name, 'filename' => $name, 'size' => 2048]);
}

it('finds files by part of their name, with what the model needs to pick one', function () {
    $arrow = libraryFile('arrow-left.svg');
    libraryFile('brochure.pdf');

    $found = searchFiles(['query' => 'arrow']);

    expect($found['total'])->toBe(1)
        ->and($found['results'])->toHaveCount(1)
        ->and(array_keys($found['results'][0]))->toBe(['id', 'filename', 'size', 'url'])
        ->and($found['results'][0]['id'])->toBe($arrow->id)
        ->and($found['results'][0]['filename'])->toBe('arrow-left.svg')
        ->and($found['results'][0]['size'])->toBe($arrow->size)
        ->and($found['results'][0]['url'])->toContain('files/arrow-left.svg');
});

it('answers an empty list when no file matches', function () {
    libraryFile('arrow.svg');

    expect(searchFiles(['query' => 'nope']))->toBe(['page' => 1, 'total' => 0, 'results' => []]);
});

it('browses the library newest first, 12 to a page', function () {
    $ids = array_map(fn (int $n) => libraryFile("icon-{$n}.svg")->id, range(1, 14));
    $newestFirst = array_reverse($ids);

    $first = searchFiles();
    $second = searchFiles(['page' => 2]);

    expect(array_column($first['results'], 'id'))->toBe(array_slice($newestFirst, 0, 12))
        ->and($first['total'])->toBe(14)
        ->and(array_column($second['results'], 'id'))->toBe(array_slice($newestFirst, 12))
        ->and($second['page'])->toBe(2)
        ->and(searchFiles(['page' => 3])['results'])->toBe([]);
});

it('leaves out a file that is in the trash', function () {
    libraryFile('arrow.svg')->delete();

    expect(searchFiles(['query' => 'arrow'])['total'])->toBe(0);
});

it('is a tool of the admin chat, which has a label for it', function () {
    $names = collect((new TwillAssistant(new Chat))->tools())->map(fn ($tool) => $tool->name())->all();

    expect($names)->toContain('search_files')
        ->and(file_get_contents(__DIR__.'/../../../resources/js/api.js'))->toContain('search_files:')
        ->and(file_get_contents(__DIR__.'/../../../resources/dist/twill-ai.iife.js'))->toContain('Searching file library');
});
