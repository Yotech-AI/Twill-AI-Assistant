<?php

namespace TwillAi\Mcp\Tools;

use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use TwillAi\Tools\SearchFiles as SearchFilesTool;

#[IsReadOnly]
class SearchFiles extends WrappedTwillAiTool
{
    protected function delegateClass(): string
    {
        return SearchFilesTool::class;
    }
}
