<?php

declare(strict_types=1);

// ADR-0001 required control: prohibited dependencies are checked, not just reviewed.
arch('the domain does not depend on the Duitku adapter or HTTP')
    ->expect('App\Domain')
    ->not->toUse(['App\Integrations', 'App\Http']);

arch('only the Duitku, content AI, content image, and content research adapters make outbound HTTP calls')
    ->expect('Illuminate\Support\Facades\Http')
    ->toOnlyBeUsedIn(['App\Integrations\Duitku', 'App\Integrations\ContentAi', 'App\Integrations\ContentImage', 'App\Integrations\ContentResearch']);

arch('content AI, image, and research adapters stay away from payments and orders')
    ->expect(['App\Integrations\ContentAi', 'App\Integrations\ContentImage', 'App\Integrations\ContentResearch'])
    ->not->toUse(['App\Domain\Payments', 'App\Domain\Orders', 'App\Domain\Customers', 'App\Integrations\Duitku']);

arch('models do not call gateways')
    ->expect('App\Domain\Payments\Contracts\PaymentGateway')
    ->not->toBeUsedIn(['App\Domain\Payments\Models', 'App\Domain\Orders\Models']);

arch('content studio never touches orders, payments, packages, or gateways (ADR-0011)')
    ->expect('App\Domain\Content')
    ->not->toUse(['App\Domain\Orders', 'App\Domain\Payments', 'App\Domain\Packages', 'App\Domain\Customers', 'Illuminate\Support\Facades\Http']);

// ADR-0019 section 6: Hermes can never approve, publish, archive, or change brand knowledge, campaigns, facts, or themes.
// Hermes writes only its own rows (runs, research, proposals), never through a content action: every one of those,
// including accepting or rejecting a proposal, is a person's. Minting, revoking, and cancelling stay operator-only.
arch('the Hermes surface cannot reach content writes or operator-only actions')
    ->expect(['App\Http\Controllers\Internal', 'App\Domain\Content\Hermes\Tools', 'App\Domain\Content\Hermes\Support', 'App\Domain\Content\Hermes\Actions'])
    ->not->toUse([
        'App\Domain\Content\Actions',
        'App\Domain\Content\Hermes\Actions\IssueHermesToken',
        'App\Domain\Content\Hermes\Actions\RevokeHermesToken',
        'App\Domain\Content\Hermes\Actions\CancelAgentRun',
        'App\Domain\Orders',
        'App\Domain\Payments',
    ]);

arch('controllers do not open transactions')
    ->expect('App\Http\Controllers')
    ->not->toUse('Illuminate\Support\Facades\DB');

arch('strict types everywhere')
    ->expect('App')
    ->toUseStrictTypes();

arch('no debug helpers')
    ->expect(['dd', 'dump', 'ray', 'var_dump'])
    ->not->toBeUsed();
