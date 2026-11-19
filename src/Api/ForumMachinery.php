<?php

namespace ErnestDefoe\Garrison\Api;

use ErnestDefoe\Garrison\Access\ServerPolicy;
use ErnestDefoe\Garrison\Health\Heartbeat;
use Flarum\Api\Context;
use Flarum\Api\Schema;

/**
 * 🚨 Whether Garrison's machinery is running at all, for `garrison.manage`.
 *
 * A forum with no scheduler runs none of Garrison and looks entirely normal;
 * one with no queue worker loses every notification in silence. The admin
 * panel reads this from the forum payload so it can say which is missing. It
 * is a few cached settings reads, and nobody else is sent it.
 */
class ForumMachinery
{
    public function __construct(
        protected Heartbeat $heartbeat
    ) {
    }

    /** @return array<int, Schema\Arr> */
    public function __invoke(): array
    {
        return [
            Schema\Arr::make('garrisonMachinery')
                ->visible(fn (object $forum, Context $context) => ServerPolicy::allows($context->getActor(), 'manage'))
                ->get(fn () => $this->heartbeat->report()),
        ];
    }
}
