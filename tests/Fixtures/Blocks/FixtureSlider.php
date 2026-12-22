<?php

namespace TwillAi\Tests\Fixtures\Blocks;

use A17\Twill\Services\Forms\Columns;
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
 * A repeater whose items hold an image, a link, a file and a repeater of their
 * own. The image and the link sit in Columns, as a designer would lay them out.
 * FixtureGallery has a repeater of the same name with other fields.
 */
class FixtureSlider extends TwillBlockComponent
{
    public function getForm(): Form
    {
        return Form::make([
            InlineRepeater::make()
                ->name('slides')
                ->label('Slides')
                ->fields([
                    Input::make()->name('caption')->label('Caption')->translatable(),
                    Columns::make()
                        ->left([Medias::make()->name('slide_image')->label('Image')->max(1)])
                        ->right([Browser::make()->name('page')->label('Page')->max(1)->modules([Article::class])]),
                    Files::make()->name('icon')->label('Icon'),
                    InlineRepeater::make()
                        ->name('buttons')
                        ->label('Buttons')
                        ->fields([
                            Input::make()->name('text')->label('Text')->translatable(),
                            Medias::make()->name('button_icon')->label('Icon')->max(1),
                            Browser::make()->name('target')->label('Target')->max(1)->modules([Article::class]),
                        ]),
                ]),
        ]);
    }

    public static function getCrops(): array
    {
        return [
            'slide_image' => ['default' => [['name' => 'default', 'ratio' => 16 / 9]]],
            'button_icon' => ['default' => [['name' => 'default', 'ratio' => 16 / 9]]],
        ];
    }

    public static function getBlockIdentifier(): string
    {
        return 'fixture-slider';
    }

    public static function getBlockTitle(): string
    {
        return 'Fixture Slider';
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
