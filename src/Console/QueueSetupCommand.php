<?php

declare(strict_types=1);

namespace App\Console;

use App\Infrastructure\Messaging\RabbitTopology;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:queue:setup', description: 'Declare RabbitMQ exchanges, queues, retry lanes and DLQs')]
final class QueueSetupCommand extends Command
{
    public function __construct(private readonly RabbitTopology $topology)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->topology->declare();
        $output->writeln('<info>RabbitMQ topology declared.</info>');

        return Command::SUCCESS;
    }
}
