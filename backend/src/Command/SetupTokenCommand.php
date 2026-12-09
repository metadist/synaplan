<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Setup\ProvidedSetupToken;
use App\Service\Setup\SetupStateService;
use App\Service\Setup\SetupTokenService;
use App\Service\Setup\SetupTokenSource;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prints a new setup token while this installation still waits for its first
 * administrator. The backend runs it on every start; an operator runs it to
 * get a token without restarting. Each run replaces the earlier token.
 *
 * With a usable SETUP_TOKEN in the environment nothing is generated and the
 * value is not printed: the operator already has it where they set it.
 */
#[AsCommand(
    name: 'app:setup:token',
    description: 'Print a new one-time token for the first-run setup wizard',
)]
final class SetupTokenCommand extends Command
{
    public function __construct(
        private readonly SetupStateService $setupState,
        private readonly SetupTokenService $setupToken,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->setupState->isSetupRequired()) {
            $output->writeln('Setup is not open on this installation; no token is needed.', OutputInterface::VERBOSITY_VERBOSE);

            return Command::SUCCESS;
        }

        if (SetupTokenSource::Environment === $this->setupToken->source()) {
            $this->setupToken->clear();
            $output->writeln([
                '',
                '================================================================',
                '  Setup token: the value of SETUP_TOKEN',
                '',
                '  This installation has no administrator yet. Open the setup',
                '  wizard in your browser and enter the value of the SETUP_TOKEN',
                '  environment variable of this deployment there.',
                '================================================================',
                '',
            ]);

            return Command::SUCCESS;
        }

        if ($this->setupToken->isProvidedTokenRejected()) {
            $output->writeln(sprintf(
                'SETUP_TOKEN is ignored: it needs at least %d letters and digits. A random setup token is used instead.',
                ProvidedSetupToken::MIN_LENGTH,
            ));
        }

        $token = $this->setupToken->issue();

        $output->writeln([
            '',
            '================================================================',
            '  Setup token: '.$token,
            '',
            '  This installation has no administrator yet. Open the setup',
            '  wizard in your browser and enter this token there.',
            '  New token: php bin/console app:setup:token',
            '================================================================',
            '',
        ]);

        return Command::SUCCESS;
    }
}
