<?php

/*
 * Garrison — run your game servers from the forum the players already live in.
 */

use ErnestDefoe\Garrison\Access\ServerPolicy;
use ErnestDefoe\Garrison\Api\Controller\AgentPollController;
use ErnestDefoe\Garrison\Api\Controller\FetchIconController;
use ErnestDefoe\Garrison\Api\Controller\ListServersController;
use ErnestDefoe\Garrison\Api\Controller\QueueCommandController;
use ErnestDefoe\Garrison\Api\Controller\UploadIconController;
use ErnestDefoe\Garrison\Api\ForumMachinery;
use ErnestDefoe\Garrison\Api\Resource\AgentResource;
use ErnestDefoe\Garrison\Api\Resource\CommandResource;
use ErnestDefoe\Garrison\Api\Resource\ConsoleLineResource;
use ErnestDefoe\Garrison\Api\Resource\IdentityResource;
use ErnestDefoe\Garrison\Api\Resource\IncidentResource;
use ErnestDefoe\Garrison\Api\Resource\ScheduleResource;
use ErnestDefoe\Garrison\Api\Resource\ServerResource;
use ErnestDefoe\Garrison\Console\HealthCommand;
use ErnestDefoe\Garrison\Console\PairCommand;
use ErnestDefoe\Garrison\GarrisonServiceProvider;
use ErnestDefoe\Garrison\Listener\ForgetDeletedUser;
use ErnestDefoe\Garrison\Model\ConsoleLine;
use ErnestDefoe\Garrison\Model\Server;
use ErnestDefoe\Garrison\Notification\ServerIncidentBlueprint;
use ErnestDefoe\Garrison\Search\ConsoleLineSearcher;
use ErnestDefoe\Garrison\Search\ConsoleServerFilter;
use ErnestDefoe\Garrison\Search\ConsoleSinceFilter;
use Flarum\Api\Resource\ForumResource;
use Flarum\Extend;
use Flarum\Search\Database\DatabaseSearchDriver;
use Flarum\User\Event\Deleted as UserDeleted;
use Illuminate\Console\Scheduling\Event;

return [
    (new Extend\ServiceProvider())->register(GarrisonServiceProvider::class),

    new Extend\Locales(__DIR__.'/resources/locale'),

    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js')
        ->css(__DIR__.'/less/admin.less'),

    /*
     * 🚨 The pages are registered on the PHP side as well as in the JS router:
     * without this, loading /garrison or /garrison/s/1 directly (a refresh, a
     * shared link, the link in every alert email) is a bare 404.
     */
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->jsDirectory(__DIR__.'/js/dist/forum')
        ->css(__DIR__.'/less/forum.less')
        ->route('/garrison', 'garrison')
        ->route('/garrison/s/{id}', 'garrison.server'),

    /*
     * Every minute: the point of the health ladder is the gap between a server
     * breaking and somebody noticing, and it already waits three readings.
     */
    (new Extend\Console())
        ->command(PairCommand::class)
        ->command(HealthCommand::class)
        ->schedule(HealthCommand::class, function (Event $event): void {
            $event->everyMinute()->withoutOverlapping();
        }),

    // The agent authenticates with a bearer token and has no session to
    // forge, so its ONE route is exempt from CSRF (the middleware stays on).
    (new Extend\Csrf())->exemptRoute('garrison.agent.poll'),

    /*
     * The JSON:API resources: hosts, servers, incidents, schedules, linked
     * identities, a command's outcome and a server's console. The routes
     * below are what is not a resource: the agent's long-poll, the forum's
     * per-actor server list, queueing a command, and a server's image.
     */
    new Extend\ApiResource(AgentResource::class),
    new Extend\ApiResource(CommandResource::class),
    new Extend\ApiResource(ConsoleLineResource::class),
    new Extend\ApiResource(ServerResource::class),
    new Extend\ApiResource(IncidentResource::class),
    new Extend\ApiResource(ScheduleResource::class),
    new Extend\ApiResource(IdentityResource::class),

    (new Extend\ApiResource(ForumResource::class))
        ->fields(ForumMachinery::class),

    (new Extend\Routes('api'))
        ->post('/garrison/agent/poll', 'garrison.agent.poll', AgentPollController::class)
        ->get('/garrison/servers', 'garrison.servers', ListServersController::class)
        ->post('/garrison/servers/{id}/command', 'garrison.command', QueueCommandController::class)
        ->post('/garrison/admin/servers/{id}/icon', 'garrison.admin.icon', UploadIconController::class)
        ->post('/garrison/admin/servers/{id}/fetch-icon', 'garrison.admin.fetchIcon', FetchIconController::class),

    (new Extend\SearchDriver(DatabaseSearchDriver::class))
        ->addSearcher(ConsoleLine::class, ConsoleLineSearcher::class)
        ->addFilter(ConsoleLineSearcher::class, ConsoleServerFilter::class)
        ->addFilter(ConsoleLineSearcher::class, ConsoleSinceFilter::class),

    // Five permissions, read in one place. See ServerPolicy.
    (new Extend\Policy())
        ->modelPolicy(Server::class, ServerPolicy::class),

    (new Extend\Event())
        ->listen(UserDeleted::class, ForgetDeletedUser::class),

    (new Extend\View())
        ->namespace('ernestdefoe-garrison', __DIR__.'/views'),

    /*
     * 🚨 Alert AND email by default. This goes only to people who hold
     * `garrison.manage`, and an alert that waits in a dropdown until somebody
     * next opens the forum reproduces the outage-nobody-noticed this product
     * exists to fix. Anybody who disagrees has a checkbox.
     */
    (new Extend\Notification())
        ->type(ServerIncidentBlueprint::class, ['alert', 'email']),

    /*
     * Page Builder is the one widget host with a server half. The closure runs
     * only when it is enabled, so its classes are never loaded without it.
     */
    (new Extend\Conditional())
        ->whenExtensionEnabled('ernestdefoe-page-builder', fn () => [
            new \Ernestdefoe\PageBuilder\Extend\PageBuilderBlock(\ErnestDefoe\Garrison\Widget\ServerStatusBlock::class),
        ]),
];
