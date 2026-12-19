<?php

declare(strict_types=1);

namespace App\Console;

use App\Infrastructure\Database\DlqRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:queue:dlq:stats', description: 'Show aggregated DLQ registry statistics')]
final class DlqStatsCommand extends Command
{
    public function __construct(private readonly DlqRepository $dlq)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('queue', null, InputOption::VALUE_REQUIRED, 'Filter by functional queue name');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $queue = $input->getOption('queue');
        $rows = $this->dlq->stats(\is_string($queue) ? $queue : null);
        if ([] === $rows) {
            new SymfonyStyle($input, $output)->note('DLQ registry is empty.');

            return Command::SUCCESS;
        }
        $table = new Table($output);
        $table->setHeaders(['queue', 'total', 'dead', 'replayed', 'last_dead_at']);
        foreach ($rows as $row) {
            $table->addRow([
                $row['queue_name'], $row['total'], $row['dead'], $row['replayed'], $row['last_dead_at'],
            ]);
        }
        $table->render();

        return Command::SUCCESS;
    }
}
