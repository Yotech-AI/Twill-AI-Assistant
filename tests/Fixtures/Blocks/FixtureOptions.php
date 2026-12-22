<?php

namespace TwillAi\Tests\Fixtures\Blocks;

use A17\Twill\Services\Forms\Fields\Checkboxes;
use A17\Twill\Services\Forms\Fields\MultiSelect;
use A17\Twill\Services\Forms\Fields\Radios;
use A17\Twill\Services\Forms\Fields\Select;
use A17\Twill\Services\Forms\Fields\Wysiwyg;
use A17\Twill\Services\Forms\Form;
use A17\Twill\Services\Forms\InlineRepeater;
use A17\Twill\Services\Forms\Option;
use A17\Twill\Services\Forms\Options;
use A17\Twill\View\Components\Blocks\TwillBlockComponent;
use Illuminate\Contracts\View\View;
use RuntimeException;

/**
 * Every field with choices, in every form Twill takes them, plus a Wysiwyg,
 * whose "options" are its editor's settings.
 */
class FixtureOptions extends TwillBlockComponent
{
    public function getForm(): Form
    {
        return Form::make([
            Select::make()->name('variant')->label('Variant')->options(['light' => 'Light', 'dark' => 'Dark']),
            Radios::make()->name('columns')->label('Columns')->options([2 => 'Two', 4 => 'Four', 3 => 'Three']),
            Checkboxes::make()->name('extras')->label('Extras')->options([
                Option::make('video', 'Video'),
                Option::make('audio', 'Audio', false),
            ]),
            MultiSelect::make()->name('topics')->label('Topics')
                ->options(fn () => Options::fromArray([7 => 'Seven', 'b' => 'B'])),
            Select::make()->name('plain_closure')->label('Plain closure')->options(fn () => ['x' => 'X']),
            Select::make()->name('broken')->label('Broken')
                ->options(fn () => throw new RuntimeException('The API is down.')),
            Select::make()->name('many')->label('Many')->options(
                collect(range(1, 300))->mapWithKeys(fn (int $i) => [$i => "Option {$i}"])->all()
            ),
            Select::make()->name('exactly_250')->label('Exactly 250')->options(
                collect(range(1, 250))->mapWithKeys(fn (int $i) => [$i => "Option {$i}"])->all()
            ),
            Wysiwyg::make()->name('body')->label('Body')->options(['theme' => 'snow']),
            InlineRepeater::make()
                ->name('option_rows')
                ->label('Option rows')
                ->fields([
                    Select::make()->name('row_select')->label('Select')->options([4 => 'Four']),
                    Radios::make()->name('row_radios')->label('Radios')->options(['a' => 'A']),
                    Checkboxes::make()->name('row_checkboxes')->label('Checkboxes')->options([1 => 'One']),
                    MultiSelect::make()->name('row_multi')->label('Multi')->options(fn () => Options::fromArray([5 => 'Five'])),
                ]),
        ]);
    }

    public static function getBlockIdentifier(): string
    {
        return 'fixture-options';
    }

    public static function getBlockTitle(): string
    {
        return 'Fixture Options';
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
