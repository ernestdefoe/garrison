<?php

namespace ErnestDefoe\Garrison;

use ErnestDefoe\Garrison\Health\HealthText;
use ErnestDefoe\Garrison\Model\Server;
use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Locale\TranslatorInterface;

/**
 * Every Garrison service is built by the container from its constructor.
 * This only hands the Server model its two collaborators, the way core hands
 * its own models theirs (User::setHasher, User::setGate): Eloquent builds
 * models, so they cannot take them in a constructor.
 */
class GarrisonServiceProvider extends AbstractServiceProvider
{
    public function boot(Entitled $entitled, TranslatorInterface $translator): void
    {
        Server::setEntitled($entitled);
        Server::setHealthText(new HealthText($translator));
    }
}
