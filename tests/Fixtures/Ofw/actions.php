<?php declare(strict_types=1);

use Osumi\OsumiFramework\Plugins\OWebsocketAction;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Ofw\CounterComponent;
use Osumi\OsumiFramework\Plugins\Tests\Fixtures\Ofw\BrokenComponent;

OWebsocketAction::register('counter', CounterComponent::class);
OWebsocketAction::register('private-counter', CounterComponent::class, true);
OWebsocketAction::register('broken', BrokenComponent::class);
