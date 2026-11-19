<?php

namespace ErnestDefoe\Garrison\Tests;

use ErnestDefoe\Garrison\Agent\Dispatcher;
use PHPUnit\Framework\TestCase;

/**
 * Which abilities each verb needs, and that the agent and forum agree on the
 * verb set.
 *
 * 🚨 The old shape of this check was an ordered chain with a `garrison.manage`
 * early return, and twice its ORDER was the bug (provisioning refused
 * administrators; player.verify was unreachable for members). It is a table
 * now (Dispatcher::abilitiesFor + ServerPolicy, where manage implies every
 * ability), so there is no order to get wrong; these pin the table.
 */
class DispatcherOrderTest extends TestCase
{
    public function testDestroyingAndProvisioningNeedManage(): void
    {
        foreach ([...Dispatcher::DESTRUCTIVE, 'provision.install', 'provision.templates'] as $verb) {
            $this->assertSame(['manage'], Dispatcher::abilitiesFor($verb), $verb);
        }
    }

    public function testConsoleAndConfigNeedTheirOwnAbilityOnTopOfTheBaseOne(): void
    {
        $this->assertSame(['viewDetail', 'console'], Dispatcher::abilitiesFor('console.tail'));
        $this->assertSame(['control', 'console'], Dispatcher::abilitiesFor('console.send'));
        $this->assertSame(['viewDetail', 'config'], Dispatcher::abilitiesFor('config.get'));
        $this->assertSame(['control', 'config'], Dispatcher::abilitiesFor('config.set'));
        $this->assertSame(['control'], Dispatcher::abilitiesFor('server.restart'));
        $this->assertSame(['viewDetail'], Dispatcher::abilitiesFor('backup.list'));
    }

    /**
     * Every verb the forum will queue has to be one the AGENT implements.
     * The two halves repeat the set on purpose — see Dispatcher's docblock —
     * and a verb in one and not the other is a control that can only ever
     * fail.
     */
    public function testEveryQueueableVerbIsInTheAgentsSet(): void
    {
        $agentVerbs = $this->agentVerbs();

        foreach (Dispatcher::QUEUEABLE as $verb) {
            $this->assertContains(
                $verb,
                $agentVerbs,
                "the forum will queue {$verb}, which the agent does not implement"
            );
        }
    }

    public function testDestructiveAndMutatingVerbsAreQueueable(): void
    {
        foreach ([...Dispatcher::MUTATING, ...Dispatcher::DESTRUCTIVE] as $verb) {
            $this->assertContains(
                $verb,
                Dispatcher::QUEUEABLE,
                "{$verb} is classified but not queueable, so its classification does nothing"
            );
        }
    }

    /**
     * Reads the closed verb set out of the agent's own source.
     *
     * 🚨 The two halves of this product are written in different languages and
     * cannot share a constant, so the only way to keep them in step is to read
     * one from the other. The alternative is a second hand-maintained list,
     * which is the thing that drifts.
     *
     * @return array<int, string>
     */
    private function agentVerbs(): array
    {
        $source = (string) file_get_contents(__DIR__.'/../agent/internal/protocol/protocol.go');

        preg_match_all('/Verb\s*=\s*"([a-z.]+)"/', $source, $matches);

        $this->assertNotEmpty($matches[1], 'no verbs were found in the agent source');

        return $matches[1];
    }
}
