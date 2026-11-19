<?php

namespace ErnestDefoe\Garrison\Console;

use ErnestDefoe\Garrison\Agent\Pairing;
use Flarum\Console\AbstractCommand;
use Flarum\Foundation\ValidationException;
use Symfony\Component\Console\Input\InputArgument;

/**
 * Pair a game host: create the agent row and mint its token.
 *
 * 🚨 A CLI command, not only an admin screen. Pairing is the one step that has
 * to work before anything else does, and somebody setting this up is already
 * in a terminal on the host — making them go and find a browser first is how
 * an install stalls. The admin UI does the same thing for people who prefer it.
 */
class PairCommand extends AbstractCommand
{
    public function __construct(
        protected Pairing $pairing
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('garrison:pair')
            ->setDescription('Pair a game host and print its agent token')
            ->addArgument('name', InputArgument::REQUIRED, 'A name for the host');
    }

    /**
     * 🚨 Returns int, and the signature is not negotiable — Flarum's
     * AbstractCommand declares `abstract protected function fire(): int`.
     * Declaring `: void` is a fatal the moment the class is loaded, which
     * happens ONLY in the console: the web request survives because Flarum
     * catches extension boot errors there, so the site keeps serving 200 while
     * every CLI command on the whole forum dies silently with exit 255 and no
     * output at all. Read the abstract rather than guessing the shape.
     */
    protected function fire(): int
    {
        // The same Pairing service as the admin panel, so the free edition's
        // host cap holds through both doors.
        try {
            [$agent, $plaintext] = $this->pairing->pair((string) $this->input->getArgument('name'));
        } catch (ValidationException $e) {
            $this->error(implode(' ', $e->getAttributes()));

            return static::FAILURE;
        }

        // AbstractCommand offers info(), comment() and error() and nothing
        // else; plain output goes through the output interface directly.
        $this->info('Paired "'.$agent->name.'" as agent '.$agent->id);
        $this->output->writeln('');
        $this->output->writeln('  Token: '.$plaintext);
        $this->output->writeln('');
        $this->comment('This is the only time the token is shown. Put it in the agent config now.');

        return static::SUCCESS;
    }
}
