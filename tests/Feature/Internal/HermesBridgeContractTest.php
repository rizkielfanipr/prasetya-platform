<?php

declare(strict_types=1);

use Illuminate\Routing\Route;

/*
 * ADR-0019 §1 (phase 4): the MCP adapter mirrors the Laravel tools one to one. If a route is added, renamed, or removed
 * without the adapter (or the other way round), Hermes would see a tool that 404s or miss one. This keeps them equal.
 */
it('lists exactly the internal Hermes routes in the MCP adapter', function (): void {
    $source = (string) file_get_contents(base_path('deploy/hermes/bridge/content_studio_mcp.py'));
    preg_match_all('#\("(agent-runs|tools/[a-z_]+)", (True|False),#', $source, $matches);

    $routes = collect(app('router')->getRoutes()->getRoutes())
        ->map(fn (Route $route): string => $route->uri())
        ->filter(fn (string $uri): bool => str_starts_with($uri, 'api/internal/content/'))
        ->map(fn (string $uri): string => substr($uri, strlen('api/internal/content/')))
        ->sort()->values()->all();

    expect(collect($matches[1])->sort()->values()->all())->toBe($routes);
});

it('sends an Idempotency-Key exactly on the routes that require one', function (): void {
    $source = (string) file_get_contents(base_path('deploy/hermes/bridge/content_studio_mcp.py'));
    preg_match_all('#\("(agent-runs|tools/[a-z_]+)", True,#', $source, $matches);

    expect(collect($matches[1])->sort()->values()->all())
        ->toBe(['agent-runs', 'tools/submit_research', 'tools/submit_revision_draft', 'tools/submit_weekly_plan_draft']);
});
