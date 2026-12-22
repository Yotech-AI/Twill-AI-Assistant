<?php

use A17\Twill\Models\File;
use TwillAi\Mcp\Servers\TwillContentServer;
use TwillAi\Mcp\Tools\SearchFiles;

/**
 * search_files as a connected AI app calls it. The tool itself is covered in
 * TwillAi/SearchFilesTest.
 */
it('finds a file by part of its name over MCP', function () {
    File::create(['uuid' => 'files/1/arrow.svg', 'filename' => 'arrow.svg', 'size' => 2048]);
    File::create(['uuid' => 'files/2/brochure.pdf', 'filename' => 'brochure.pdf', 'size' => 4096]);

    TwillContentServer::tool(SearchFiles::class, ['query' => 'arrow'])
        ->assertOk()->assertHasNoErrors()
        ->assertSee('arrow.svg')
        ->assertDontSee('brochure.pdf');

    TwillContentServer::tool(SearchFiles::class, ['page' => 2])
        ->assertOk()->assertHasNoErrors()
        ->assertDontSee('arrow.svg');
});
