<?php

use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Methods\Discover;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Laravel\Mcp\Server\Middleware\ValidateOrigin;
use Laravel\Passport\Passport;
use TwillAi\Mcp\Http\Middleware\AllowAppOrigins;
use TwillAi\Mcp\Http\Middleware\ServeConnectorDiscovery;
use TwillAi\Mcp\Servers\TwillContentServer;
use TwillAi\Seo\SeoBridgeContract;
use TwillAi\Services\PromptComposer;
use TwillAi\Tests\Fixtures\FakeSeoBridge;

/*
 * The connector as a client sees it: over HTTP, with a real access token. Two
 * kinds of client exist. One opens with `initialize`, on every laravel/mcp the
 * package supports. The other speaks protocol 2026-07-28, which laravel/mcp 1.x
 * serves: it opens with `server/discover` and sends its protocol version with
 * every request, in the headers and in _meta.
 */

const MODERN_PROTOCOL = '2026-07-28';

function servesModernProtocol(): bool
{
    return class_exists(Discover::class);
}

function checksOrigins(): bool
{
    return class_exists(ValidateOrigin::class);
}

/**
 * The access token of a connector an admin approved, through the real sign-in.
 */
function connectorToken(): string
{
    [, $oauthClient] = registeredConnector();
    [$verifier, $challenge] = connectorPkce();
    $redirectUri = 'https://claude.ai/api/mcp/auth_callback';

    $code = authorizationCode(approveConnector(approvingAdmin(), $oauthClient->getKey(), $redirectUri, $challenge));

    return exchangeAuthorizationCode($oauthClient->getKey(), $redirectUri, (string) $code, $verifier, $oauthClient->plainSecret);
}

/**
 * One request from a client that opened with `initialize`.
 */
function legacyRpc(string $token, string $method, array $params = [], array $headers = []): TestResponse
{
    freshRequestState();

    return test()->postJson(mcpEndpoint(), array_filter([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => $method,
        'params' => $params,
    ]), ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json, text/event-stream', ...$headers]);
}

/**
 * One request from a client on protocol 2026-07-28. A header set to null is
 * left out.
 */
function modernRpc(string $token, string $method, array $params = [], array $headers = []): TestResponse
{
    freshRequestState();

    return test()->postJson(mcpEndpoint(), [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => $method,
        'params' => [
            ...$params,
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => MODERN_PROTOCOL,
                'io.modelcontextprotocol/clientCapabilities' => (object) [],
            ],
        ],
    ], array_filter([
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => MODERN_PROTOCOL,
        'Mcp-Method' => $method,
        'Mcp-Name' => $params['name'] ?? null,
        ...$headers,
    ], fn (?string $value) => $value !== null));
}

function expectListsBlocks(TestResponse $response): void
{
    $result = $response->assertOk()->assertJsonMissingPath('error')->json('result');

    expect($result['isError'] ?? false)->toBeFalse()
        ->and($result['content'][0]['text'] ?? '')->toContain('fixture-text');
}

it('serves a client that opens with initialize', function () {
    config()->set('app.name', 'Fixture Site');
    $token = connectorToken();

    $opened = legacyRpc($token, 'initialize', [
        'protocolVersion' => '2025-06-18',
        'capabilities' => (object) [],
        'clientInfo' => ['name' => 'Claude', 'version' => '1.0.0'],
    ])->assertOk()->assertJsonPath('result.protocolVersion', '2025-06-18');

    expect($opened->json('result.instructions'))
        ->toBe(app(PromptComposer::class)->mcpInstructions())
        ->toContain('Fixture Site');

    // What a client sends from here on: the version it agreed on and, on
    // laravel/mcp 0.x, the session it was given.
    $headers = array_filter([
        'MCP-Protocol-Version' => '2025-06-18',
        'MCP-Session-Id' => $opened->headers->get('MCP-Session-Id'),
    ]);

    expect(legacyRpc($token, 'tools/list', headers: $headers)->assertOk()->json('result.tools.*.name'))
        ->toContain('list_blocks');

    expectListsBlocks(legacyRpc($token, 'tools/call', ['name' => 'list_blocks', 'arguments' => ['module' => 'articles']], $headers));
});

it('serves a client on protocol 2026-07-28', function () {
    config()->set('app.name', 'Fixture Site');
    $token = connectorToken();

    $opened = modernRpc($token, 'server/discover')->assertOk();

    expect($opened->json('result.supportedVersions'))->toContain(MODERN_PROTOCOL)
        ->and($opened->json('result.capabilities'))->toHaveKey('tools')
        ->and($opened->json('result.instructions'))
        ->toBe(app(PromptComposer::class)->mcpInstructions())
        ->toContain('Fixture Site');

    expect(modernRpc($token, 'tools/list')->assertOk()->json('result.tools.*.name'))
        ->toContain('list_blocks');

    expectListsBlocks(modernRpc($token, 'tools/call', ['name' => 'list_blocks', 'arguments' => ['module' => 'articles']]));
})->skip(! servesModernProtocol(), 'Protocol 2026-07-28 takes laravel/mcp 1.x.');

it('lists the same tools to both kinds of client, on one page', function (bool $suite, int $count) {
    app()->instance(SeoBridgeContract::class, new FakeSeoBridge(available: $suite));
    $token = connectorToken();

    $legacy = legacyRpc($token, 'tools/list')->assertOk()->assertJsonMissingPath('result.nextCursor')->json('result.tools');

    expect($legacy)->toHaveCount($count);

    if (servesModernProtocol()) {
        $modern = modernRpc($token, 'tools/list')->assertOk()->assertJsonMissingPath('result.nextCursor')->json('result.tools');

        expect($modern)->toBe($legacy);
    }
})->with([
    'without the SEO Suite' => [false, 9],
    'with the SEO Suite' => [true, 12],
]);

it('tells clients which tools only read', function () {
    $tools = collect(legacyRpc(connectorToken(), 'tools/list')->assertOk()->json('result.tools'))->keyBy('name');

    expect($tools['list_blocks']['annotations']['readOnlyHint'] ?? false)->toBeTrue()
        ->and($tools['create_content']['annotations']['readOnlyHint'] ?? false)->toBeFalse();
});

it('answers -32020 when the headers do not match a 2026-07-28 request', function (array $headers) {
    modernRpc(connectorToken(), 'tools/call', ['name' => 'list_blocks', 'arguments' => ['module' => 'articles']], $headers)
        ->assertStatus(400)
        ->assertJsonPath('error.code', -32020);
})->with([
    'no protocol version' => [['MCP-Protocol-Version' => null]],
    'no method' => [['Mcp-Method' => null]],
    'no name' => [['Mcp-Name' => null]],
    'another tool' => [['Mcp-Name' => 'create_content']],
])->skip(! servesModernProtocol(), 'laravel/mcp checks these headers from 1.0.');

/*
 * laravel/mcp checks the Origin header from 1.2, before the token.
 */
it('accepts the apps the connector is made for, whatever Origin they send', function (?string $origin) {
    $headers = array_filter(['Origin' => $origin]);

    // Without a token first: a 403 here would tell the app nothing about how
    // to sign in.
    $challenge = test()->postJson(mcpEndpoint(), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $headers)
        ->assertStatus(401)
        ->headers->get('WWW-Authenticate');

    expect($challenge)->toContain('resource_metadata="'.url('/.well-known/oauth-protected-resource'.mcpEndpoint()).'"');

    $token = connectorToken();

    legacyRpc($token, 'tools/list', headers: $headers)->assertOk();

    if (servesModernProtocol()) {
        modernRpc($token, 'server/discover', headers: $headers)->assertOk();
    }
})->with([
    'no Origin' => [null],
    'Claude' => ['https://claude.ai'],
    'Claude on claude.com' => ['https://claude.com'],
    'ChatGPT' => ['https://chatgpt.com'],
    'Le Chat' => ['https://chat.mistral.ai'],
]);

it('refuses an unknown Origin until the site allows it', function () {
    $token = connectorToken();
    $headers = ['Origin' => 'https://app.example'];

    legacyRpc($token, 'tools/list', headers: $headers)->assertForbidden();

    config()->set('mcp.allowed_origins', ['https://app.example']);

    legacyRpc($token, 'tools/list', headers: $headers)->assertOk();
    legacyRpc($token, 'tools/list', headers: ['Origin' => 'https://claude.ai'])->assertOk();
})->skip(! checksOrigins(), 'laravel/mcp checks the Origin from 1.2.');

it('leaves the Origin rule of the site\'s own MCP server alone', function () {
    Mcp::web('mcp/app', TwillContentServer::class);

    $list = fn (array $headers = []) => test()->postJson('/mcp/app', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $headers);

    $list()->assertOk();
    $list(['Origin' => 'https://claude.ai'])->assertForbidden();
})->skip(! checksOrigins(), 'laravel/mcp checks the Origin from 1.2.');

it('names its own document in the 401 where the site points laravel/mcp elsewhere', function () {
    AddWwwAuthenticateHeader::resolveResourceMetadataUrlUsing(fn () => 'https://customers.example/resource');

    try {
        Mcp::web('mcp/app', TwillContentServer::class)->middleware('auth:twill-mcp');

        $connector = callMcp()->assertStatus(401)->headers->get('WWW-Authenticate');
        $site = test()->postJson('/mcp/app', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertStatus(401)
            ->headers->get('WWW-Authenticate');
    } finally {
        AddWwwAuthenticateHeader::resolveResourceMetadataUrlUsing(null);
    }

    expect($connector)->toContain('resource_metadata="'.url(ServeConnectorDiscovery::protectedResourcePath()).'"')
        ->and($site)->toContain('resource_metadata="https://customers.example/resource"');
})->skip(! method_exists(AddWwwAuthenticateHeader::class, 'resolveResourceMetadataUrlUsing'), 'A site can do this from laravel/mcp 1.3.');

/*
 * mcp:doctor, exit code included. The suite's Passport keys are not in
 * storage_path(), so this gives them the way PASSPORT_PRIVATE_KEY does.
 */
function doctorFindsPassportKeys(): void
{
    config()->set('passport.private_key', file_get_contents(Passport::keyPath('oauth-private.key')));
    config()->set('passport.public_key', file_get_contents(Passport::keyPath('oauth-public.key')));
}

/**
 * A middleware that does nothing, in the place of one of the connector's.
 */
function switchOff(string $middleware): void
{
    app()->instance($middleware, new class
    {
        public function handle($request, Closure $next)
        {
            return $next($request);
        }
    });
}

it('passes mcp:doctor on a correct setup', function () {
    doctorFindsPassportKeys();

    test()->artisan('mcp:doctor')
        ->expectsOutputToContain('401 → resource document → issuer → CMS approval screen')
        ->doesntExpectOutputToContain('BROKEN')
        ->assertSuccessful();
});

it('fails mcp:doctor when the discovery chain leads elsewhere', function () {
    doctorFindsPassportKeys();
    switchOff(ServeConnectorDiscovery::class);

    test()->artisan('mcp:doctor')
        ->expectsOutputToContain('BROKEN — the resource document does not name the connector issuer')
        ->assertFailed();
});

it('fails mcp:doctor, with the status, when Claude\'s Origin is refused', function () {
    doctorFindsPassportKeys();
    switchOff(AllowAppOrigins::class);

    test()->artisan('mcp:doctor')
        ->expectsOutputToContain('BROKEN')
        ->expectsOutputToContain('HTTP 403')
        ->assertFailed();
})->skip(! checksOrigins(), 'laravel/mcp checks the Origin from 1.2.');

it('fails mcp:doctor without Passport keys', function () {
    config()->set('passport.private_key', null);
    config()->set('passport.public_key', null);

    test()->artisan('mcp:doctor')
        ->expectsOutputToContain('oauth keys:  MISSING')
        ->assertFailed();
});
