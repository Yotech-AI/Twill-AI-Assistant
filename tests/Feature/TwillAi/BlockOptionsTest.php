<?php

use Laravel\Ai\Tools\Request;
use TwillAi\Tools\ListBlocks;

/**
 * list_blocks as the model reads it: decoded from the tool's own JSON, so an
 * option that serializes to {} cannot pass for a described one.
 */
beforeEach(function () {
    config()->set('twill-ai.modules.articles.block_editors.default', ['fixture-options', 'fixture-slider']);
});

/**
 * @return array<string, mixed>
 */
function listedBlock(string $name): array
{
    $editors = json_decode((string) app(ListBlocks::class)->handle(new Request(['module' => 'articles'])), true);

    return collect($editors[0]['blocks'])->firstWhere('block', $name);
}

/**
 * @return array<string, mixed>
 */
function listedField(string $name): array
{
    return collect(listedBlock('fixture-options')['fields'])->firstWhere('name', $name);
}

it('lists the options of every field with choices, in form order and with their own type', function () {
    expect(listedField('variant')['options'])->toBe([
        ['value' => 'light', 'label' => 'Light'],
        ['value' => 'dark', 'label' => 'Dark'],
    ])->and(listedField('columns')['options'])->toBe([
        ['value' => 2, 'label' => 'Two'],
        ['value' => 4, 'label' => 'Four'],
        ['value' => 3, 'label' => 'Three'],
    ])->and(listedField('extras')['options'])->toBe([
        ['value' => 'video', 'label' => 'Video'],
        ['value' => 'audio', 'label' => 'Audio', 'selectable' => false],
    ]);
});

it('lists options from a closure', function () {
    expect(listedField('topics')['options'])->toBe([
        ['value' => 7, 'label' => 'Seven'],
        ['value' => 'b', 'label' => 'B'],
    ])->and(listedField('plain_closure')['options'])->toBe([['value' => 'x', 'label' => 'X']]);
});

it('leaves options out when their closure throws, and still lists the rest', function () {
    expect(listedField('broken'))->toHaveKey('type', 'select')
        ->not->toHaveKey('options')
        ->and(listedBlock('fixture-slider')['repeaters'])->toHaveCount(1);
});

it('cuts a list after 250 options and gives the total', function () {
    $many = listedField('many');

    expect($many['options'])->toHaveCount(250)
        ->and($many['options'][249]['value'])->toBe(250)
        ->and($many['options_total'])->toBe(300)
        ->and(listedField('exactly_250')['options'])->toHaveCount(250)
        ->and(listedField('exactly_250'))->not->toHaveKey('options_total');
});

it('does not list a Wysiwyg\'s editor settings as options', function () {
    expect(listedField('body'))->toHaveKey('type', 'wysiwyg')->not->toHaveKey('options');
});

it('lists the options of fields in a repeater', function () {
    $fields = collect(listedBlock('fixture-options')['repeaters'][0]['fields'])->pluck('options', 'name')->all();

    expect($fields)->toBe([
        'row_select' => [['value' => 4, 'label' => 'Four']],
        'row_radios' => [['value' => 'a', 'label' => 'A']],
        'row_checkboxes' => [['value' => 1, 'label' => 'One']],
        'row_multi' => [['value' => 5, 'label' => 'Five']],
    ]);
});

it('describes a repeater like a block, also one inside a repeater', function () {
    $slides = listedBlock('fixture-slider')['repeaters'][0];
    $names = fn (array $entries) => array_column($entries, 'name');

    expect($slides)->toHaveKeys(['key', 'label', 'fields', 'media_roles', 'browsers', 'repeaters', 'nested_editors'])
        ->and($slides['key'])->toBe('slides')
        ->and($names($slides['fields']))->toBe(['caption', 'icon'])
        ->and($slides['fields'][1]['note'])->toContain('cannot be set')
        ->and($names($slides['media_roles']))->toBe(['slide_image'])
        ->and($names($slides['browsers']))->toBe(['page']);

    $buttons = $slides['repeaters'][0];

    expect($buttons['key'])->toBe('buttons')
        ->and($names($buttons['fields']))->toBe(['text'])
        ->and($names($buttons['media_roles']))->toBe(['button_icon'])
        ->and($names($buttons['browsers']))->toBe(['target']);
});
