<?php

namespace ErnestDefoe\Garrison\Console;

use ErnestDefoe\Garrison\Agent\Dispatcher;
use ErnestDefoe\Garrison\Agent\Gateway;
use ErnestDefoe\Garrison\Game\Artwork;
use ErnestDefoe\Garrison\Health\Heartbeat;
use ErnestDefoe\Garrison\Health\Ladder;
use ErnestDefoe\Garrison\Model\Server;
use ErnestDefoe\Garrison\Players\Tracker;
use Flarum\Console\AbstractCommand;
use Psr\Log\LoggerInterface;

/**
 * Runs the remediation ladder over every server this edition covers.
 *
 * 🚨 Signature is `fire(): int` — Flarum's AbstractCommand declares it
 * abstract with that return type, and `: void` is a fatal at class load that
 * kills the ENTIRE console with exit 255 and no output, while the web keeps
 * serving 200. Learned the hard way on this extension's first install.
 */
class HealthCommand extends AbstractCommand
{
    public function __construct(
        protected Ladder $ladder,
        protected Dispatcher $dispatcher,
        protected Artwork $artwork,
        protected Gateway $gateway,
        protected Heartbeat $heartbeat,
        protected Tracker $tracker,
        protected LoggerInterface $log
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('garrison:health')
            ->setDescription('Check reported server health and act on it');
    }

    protected function fire(): int
    {
        $done = [
            'acted' => $this->runLadder(),
            'closed' => $this->closeSilentSessions(),
            'queued artwork for' => $this->artwork->backfill(),
            'pruned console lines' => $this->pruneHourly(),
            'expired' => $this->dispatcher->expireStale(),
        ];

        // Proves the scheduler runs (this line only runs if it did) and pushes
        // the job that proves a queue worker does. See Heartbeat.
        $this->heartbeat->beat();

        foreach (array_filter($done) as $what => $count) {
            $this->info($what.': '.$count);
        }

        if (array_filter($done) === []) {
            $this->info('Nothing to do.');
        }

        return static::SUCCESS;
    }

    /**
     * 🚨 The servers this edition covers, and each one on its own.
     *
     * A server outside the free tier's cap cannot be commanded, so the ladder
     * restarting it would throw `needs_pro`. And one server's failure, of any
     * kind, must not stop the rest of the tick: the artwork, the prune, the
     * expiry and the heartbeat after it would never run again, and the admin
     * page would then report the scheduler as stalled.
     */
    protected function runLadder(): int
    {
        $acted = 0;

        Server::query()->entitled()->each(function (Server $server) use (&$acted) {
            try {
                $what = $this->ladder->evaluate($server);
            } catch (\Throwable $e) {
                $this->log->error('Garrison: health check of {server} failed: {message}', [
                    'server' => $server->ref,
                    'message' => $e->getMessage(),
                    'exception' => $e,
                ]);

                return;
            }

            if ($what !== null) {
                $this->info($server->ref.': '.$what);
                $acted++;
            }
        });

        return $acted;
    }

    /**
     * 🚨 A silent agent ends everybody's session. The agent closes sessions
     * itself when a server stops, but it cannot report its own death, and
     * every hour of that outage would otherwise count as playtime.
     */
    protected function closeSilentSessions(): int
    {
        $closed = 0;

        Server::query()->each(function (Server $server) use (&$closed) {
            if ($server->isStale()) {
                $closed += $this->tracker->closeAll($server);
            }
        });

        return $closed;
    }

    /**
     * The console table grows for ever otherwise. Once an hour is plenty: the
     * tick runs every minute, so this is the minute-zero one.
     */
    protected function pruneHourly(): int
    {
        return (int) date('i') === 0 ? $this->gateway->pruneConsole() : 0;
    }
}
