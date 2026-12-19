<?php

declare(strict_types=1);

namespace App\Console;

use App\Infrastructure\Messaging\OutboxPublisher;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:outbox:work', description: 'Run the standalone transactional outbox publisher')]
final class OutboxWorkCommand extends Command
{
    public function __construct(private readonly OutboxPublisher $publisher)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('once', null, InputOption::VALUE_NONE, 'Process at most one claim batch and exit');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $handled = $this->publisher->run((bool) $input->getOption('once'));
        $output->writeln(\sprintf('Outbox publisher stopped; handled %d record(s).', $handled));

        return Command::SUCCESS;
    }
}
