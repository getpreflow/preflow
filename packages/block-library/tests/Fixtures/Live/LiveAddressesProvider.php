<?php

declare(strict_types=1);

namespace Preflow\BlockLibrary\Tests\Fixtures\Live;

use Preflow\Core\Container\Container;
use Preflow\Core\Container\ServiceProvider;
use Preflow\Fields\RecordAddresses;
use Preflow\Publishing\LiveContent;

/** Binds LiveAddresses as the site's RecordAddresses (as a site without Folio binds its own). */
final class LiveAddressesProvider extends ServiceProvider
{
    public function register(Container $container): void
    {
        $container->singleton(RecordAddresses::class, static fn (Container $c): RecordAddresses => new LiveAddresses($c->get(LiveContent::class)));
    }
}
