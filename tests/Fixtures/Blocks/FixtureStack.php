<?php

namespace TwillAi\Tests\Fixtures\Blocks;

use A17\Twill\Services\Forms\Fields\BlockEditor;
use A17\Twill\Services\Forms\Form;
use A17\Twill\Services\Forms\InlineRepeater;
use A17\Twill\View\Components\Blocks\TwillBlockComponent;
use Illuminate\Contracts\View\View;

/**
 * A nested editor that takes the two blocks with a repeater "slides", and a
 * repeater whose items hold a nested editor.
 */
class FixtureStack extends TwillBlockComponent
{
    public function getForm(): Form
    {
        return Form::make([
            BlockEditor::make()
                ->name('stack_content')
                ->blocks(['fixture-slider', 'fixture-gallery']),
            InlineRepeater::make()
                ->name('panels')
                ->label('Panels')
                ->fields([
                    BlockEditor::make()->name('panel_content')->blocks(['fixture-text']),
                ]),
        ]);
    }

    public static function getBlockIdentifier(): string
    {
        return 'fixture-stack';
    }

    public static function getBlockTitle(): string
    {
        return 'Fixture Stack';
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
