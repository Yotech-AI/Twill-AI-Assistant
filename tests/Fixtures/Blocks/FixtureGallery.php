<?php

namespace TwillAi\Tests\Fixtures\Blocks;

use A17\Twill\Services\Forms\Fields\Browser;
use A17\Twill\Services\Forms\Fields\Medias;
use A17\Twill\Services\Forms\Form;
use A17\Twill\Services\Forms\InlineRepeater;
use A17\Twill\View\Components\Blocks\TwillBlockComponent;
use Illuminate\Contracts\View\View;
use TwillAi\Tests\Fixtures\Models\Article;

/**
 * A second block with a repeater "slides", but other fields than
 * FixtureSlider's. Twill keeps one definition per repeater name for the whole
 * site, so only the parent block tells the two apart.
 */
class FixtureGallery extends TwillBlockComponent
{
    public function getForm(): Form
    {
        return Form::make([
            InlineRepeater::make()
                ->name('slides')
                ->label('Slides')
                ->fields([
                    Medias::make()->name('gallery_image')->label('Image')->max(1),
                    Browser::make()->name('credit')->label('Credit')->max(1)->modules([Article::class]),
                ]),
        ]);
    }

    public static function getCrops(): array
    {
        return [
            'gallery_image' => ['default' => [['name' => 'default', 'ratio' => 16 / 9]]],
        ];
    }

    public static function getBlockIdentifier(): string
    {
        return 'fixture-gallery';
    }

    public static function getBlockTitle(): string
    {
        return 'Fixture Gallery';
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
