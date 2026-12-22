<?php

namespace TwillAi\Mcp\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the AI apps the connector is made for through laravel/mcp's Origin
 * check, on the connector's endpoint only.
 *
 * laravel/mcp 1.2 and up refuses a request whose Origin is not the site
 * itself, localhost or in mcp.allowed_origins, before it looks at the token. A
 * hosted app such as Claude may send its own origin, and a 403 there tells it
 * nothing about signing in. The check still refuses every other origin, and a
 * host that needs one more lists it in mcp.allowed_origins.
 *
 * Global middleware, so it runs before the check, and before the GET and
 * DELETE routes laravel/mcp registers next to the endpoint, which have the same
 * check and no middleware of ours. laravel/mcp 0.5 and 0.9 have no such check
 * and never read this value.
 */
class AllowAppOrigins
{
    /** The hosted apps the README names: Claude, ChatGPT and Mistral Le Chat. */
    public const ORIGINS = [
        'https://claude.ai',
        'https://claude.com',
        'https://chatgpt.com',
        'https://chat.mistral.ai',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (trim($request->decodedPath(), '/') === ServeConnectorDiscovery::resourcePath()) {
            config(['mcp.allowed_origins' => array_values(array_unique([
                ...(array) config('mcp.allowed_origins', []),
                ...self::ORIGINS,
            ]))]);
        }

        return $next($request);
    }
}
