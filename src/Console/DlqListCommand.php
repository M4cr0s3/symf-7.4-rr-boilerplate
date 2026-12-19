<?php

declare(strict_types=1);

namespace App\Console;

use App\Infrastructure\Database\DlqRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:queue:dlq:list', description: 'List messages in the DLQ registry for a queue')]
final class DlqListCommand extends Command
{
    public function __construct(private readonly DlqRepository $dlq)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('queue', InputArgument::REQUIRED, 'Functional queue name')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum rows (1-200)', '50');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = filter_var($input->getOption('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200]]);
        if (false === $limit) {
            new SymfonyStyle($input, $output)->error('--limit must be between 1 and 200.');

            return Command::INVALID;
        }
        /** @var string $queue */
        $queue = $input->getArgument('queue');
        $rows = $this->dlq->listByQueue($queue, $limit);
        if ([] === $rows) {
            new SymfonyStyle($input, $output)->note(\sprintf('No messages for queue %s.', $queue));

            return Command::SUCCESS;
        }

        $io = new SymfonyStyle($input, $output);
        $io->table(
            ['message_id', 'message_type', 'attempts', 'failure_class', 'last_dead_at', 'deaths', 'status'],
            array_map(static fn (array $row): array => array_values($row), $rows),
        );

        return Command::SUCCESS;
    }
}
