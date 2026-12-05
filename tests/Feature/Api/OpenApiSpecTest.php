<?php

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/*
| docs/openapi.json is the contract integrators read. These tests fail as soon as
| a route, its method or its required ability drifts from the document.
*/

function openApiSpec(): array
{
    return json_decode((string) file_get_contents(base_path('docs/openapi.json')), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * @return array<string, list<string>> "GET /v1/accounts" => ["accounts:read"]
 */
function apiRoutesWithAbilities(): array
{
    $operations = [];

    /** @var RoutingRoute $route */
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/')) {
            continue;
        }

        $abilities = [];

        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'abilities:')) {
                $abilities = [...$abilities, ...explode(',', substr($middleware, strlen('abilities:')))];
            }
        }

        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $operations[$method.' /'.substr($route->uri(), strlen('api/'))] = $abilities;
        }
    }

    ksort($operations);

    return $operations;
}

it('documents exactly the API routes, with the ability each one requires', function () {
    $documented = [];

    foreach (openApiSpec()['paths'] as $path => $operations) {
        foreach ($operations as $method => $operation) {
            $documented[strtoupper($method).' '.$path] = $operation['security'][0]['bearerAuth'] ?? [];
        }
    }

    ksort($documented);

    expect($documented)->toBe(apiRoutesWithAbilities())->not->toBeEmpty();
});

it('protects every API route with a token and an ability', function () {
    foreach (apiRoutesWithAbilities() as $operation => $abilities) {
        expect($abilities)->not->toBeEmpty("{$operation} has no ability");
    }

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (str_starts_with($route->uri(), 'api/')) {
            expect($route->gatherMiddleware())->toContain('auth:sanctum', 'throttle:api');
        }
    }
});

it('resolves every reference in the document', function () {
    $spec = openApiSpec();
    $json = json_encode($spec, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

    preg_match_all('~"\$ref":"#/components/(\w+)/(\w+)"~', $json, $matches, PREG_SET_ORDER);

    expect($matches)->not->toBeEmpty();

    foreach ($matches as [, $section, $name]) {
        expect($spec['components'][$section])->toHaveKey($name);
    }
});
