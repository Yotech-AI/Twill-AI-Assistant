<?php

namespace TwillAi\Tests\Fixtures\Blocks;

use A17\Twill\Services\Forms\Fields\BlockEditor;
use A17\Twill\Services\Forms\Fields\Browser;
use A17\Twill\Services\Forms\Fields\Files;
use A17\Twill\Services\Forms\Fields\Input;
use A17\Twill\Services\Forms\Fields\Medias;
use A17\Twill\Services\Forms\Form;
use A17\Twill\Services\Forms\InlineRepeater;
use A17\Twill\View\Components\Blocks\TwillBlockComponent;
use Illuminate\Contracts\View\View;
use TwillAi\Tests\Fixtures\Models\Article;

/**
 * The same image, files and link on the block itself, on the items of a
 * repeater and, through its nested editor, on a block inside a block.
 *
 * "badge" is the setup Twill trips over: a file role that also has a crop
 * config, so Twill reads its files as images too.
 */
class FixtureCard extends TwillBlockComponent
{
    public function getForm(): Form
    {
        return Form::make([
            Input::make()->name('heading')->label('Heading')->translatable(),
            ...self::attachments(),
            Files::make()->name('badge')->label('Badge'),
            BlockEditor::make()->name('card_content')->blocks(['fixture-card']),
            InlineRepeater::make()
                ->name('card_items')
                ->label('Cards')
                ->fields([
                    Input::make()->name('text')->label('Text')->translatable(),
                    ...self::attachments(),
                ]),
        ]);
    }

    /**
     * @return array<int, mixed>
     */
    protected static function attachments(): array
    {
        return [
            Medias::make()->name('photo')->label('Photo')->max(2),
            Files::make()->name('icon')->label('Icon'),
            Files::make()->name('downloads')->label('Downloads')->max(3),
            Browser::make()->name('page')->label('Page')->max(1)->modules([Article::class]),
        ];
    }

    public static function getCrops(): array
    {
        return [
            'photo' => [
                'default' => [['name' => 'default', 'ratio' => 16 / 9]],
                'mobile' => [['name' => 'mobile', 'ratio' => 1]],
            ],
            'badge' => ['default' => [['name' => 'default', 'ratio' => 1]]],
        ];
    }

    public static function getBlockIdentifier(): string
    {
        return 'fixture-card';
    }

    public static function getBlockTitle(): string
    {
        return 'Fixture Card';
    }

    public static function getBlockGroup(): string
    {
        return 'fixture';
    }

    public function render(): View
    {
        return view('twill-ai-fixtures::block');
    }
}
