<?php

declare(strict_types=1);

namespace App\Console;

use App\Infrastructure\Observability\DebugTrap;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:debug:trap', description: 'Send a redacted diagnostic value to Buggregator Trap (development only)')]
final class DebugTrapCommand extends Command
{
    public function __construct(private readonly DebugTrap $trap)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('message', InputArgument::OPTIONAL, 'Safe diagnostic message', 'api-skeleton diagnostic probe');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->trap->isAvailable()) {
            $output->writeln('<comment>Trap is disabled, unavailable in this image, or forbidden in production.</comment>');

            return Command::SUCCESS;
        }
        $sent = $this->trap->dump(['message' => (string) $input->getArgument('message'), 'example_token' => 'redacted-test'], 'console');
        $output->writeln($sent ? '<info>Diagnostic value sent to Trap.</info>' : '<error>Trap delivery failed.</error>');

        return $sent ? Command::SUCCESS : Command::FAILURE;
    }
}
