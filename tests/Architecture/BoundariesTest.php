<?php

declare(strict_types=1);

// ADR-0001 required control: prohibited dependencies are checked, not just reviewed.
arch('the domain does not depend on the Duitku adapter or HTTP')
    ->expect('App\Domain')
    ->not->toUse(['App\Integrations', 'App\Http']);

arch('only the Duitku, content AI, and content research adapters make outbound HTTP calls')
    ->expect('Illuminate\Support\Facades\Http')
    ->toOnlyBeUsedIn(['App\Integrations\Duitku', 'App\Integrations\ContentAi', 'App\Integrations\ContentResearch']);

arch('content AI and research adapters stay away from payments and orders')
    ->expect(['App\Integrations\ContentAi', 'App\Integrations\ContentResearch'])
    ->not->toUse(['App\Domain\Payments', 'App\Domain\Orders', 'App\Domain\Customers', 'App\Integrations\Duitku']);

arch('models do not call gateways')
    ->expect('App\Domain\Payments\Contracts\PaymentGateway')
    ->not->toBeUsedIn(['App\Domain\Payments\Models', 'App\Domain\Orders\Models']);

arch('content studio never touches orders, payments, packages, or gateways (ADR-0011)')
    ->expect('App\Domain\Content')
    ->not->toUse(['App\Domain\Orders', 'App\Domain\Payments', 'App\Domain\Packages', 'App\Domain\Customers', 'Illuminate\Support\Facades\Http']);

// ADR-0019 section 6: Hermes can never approve, publish, archive, or change brand knowledge, campaigns, facts, or themes.
arch('the Hermes surface cannot reach status or brand-write actions')
    ->expect(['App\Http\Controllers\Internal', 'App\Domain\Content\Hermes\Tools'])
    ->not->toUse([
        'App\Domain\Content\Actions\MarkContentReady',
        'App\Domain\Content\Actions\MarkContentPublished',
        'App\Domain\Content\Actions\ArchiveContent',
        'App\Domain\Content\Actions\ReturnContentToDraft',
        'App\Domain\Content\Actions\UpdateBrandProfile',
        'App\Domain\Content\Actions\SaveBrandKnowledge',
        'App\Domain\Content\Actions\SaveCampaign',
        'App\Domain\Content\Actions\SavePillar',
        'App\Domain\Content\Actions\AddContentFact',
        'App\Domain\Content\Actions\RetireContentFact',
        'App\Domain\Content\Actions\SelectCopyModel',
        'App\Domain\Content\Hermes\Actions',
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
