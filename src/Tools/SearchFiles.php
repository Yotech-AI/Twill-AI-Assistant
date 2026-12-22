<?php

namespace TwillAi\Tools;

use A17\Twill\Models\File;
use A17\Twill\Services\FileLibrary\FileService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;
use TwillAi\Tools\Concerns\HandlesToolErrors;

class SearchFiles implements Tool
{
    use HandlesToolErrors;

    public function name(): string
    {
        return 'search_files';
    }

    public function description(): Stringable|string
    {
        return 'Search the Twill file library for existing files (SVG icons, PDFs, videos) by filename. Returns file ids to use in the "files" section of a block or repeater item, for the roles list_blocks shows under "file_roles". The file library is not the media library: an id from search_media is not a file id. You can only pick existing files — you cannot upload new ones.';
    }

    public function handle(Request $request): Stringable|string
    {
        return $this->guard(function () use ($request) {
            $query = $request->offsetExists('query') ? trim((string) $request['query']) : '';
            $page = max(1, (int) ($request->offsetExists('page') ? $request['page'] : 1));
            $perPage = 12;

            $builder = File::query()->orderByDesc('id');

            if ($query !== '') {
                $builder->where('filename', 'like', "%{$query}%");
            }

            $total = (clone $builder)->count();

            $items = $builder->forPage($page, $perPage)->get()->map(function (File $file) {
                try {
                    $url = FileService::getUrl($file->uuid);
                } catch (Throwable) {
                    $url = null;
                }

                return [
                    'id' => $file->id,
                    'filename' => $file->filename,
                    'size' => $file->size,
                    'url' => $url,
                ];
            })->all();

            return [
                'page' => $page,
                'total' => $total,
                'results' => $items,
            ];
        });
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('Part of the filename. Omit to browse the latest uploads.'),
            'page' => $schema->integer()->description('Page number, 12 results per page.'),
        ];
    }
}
