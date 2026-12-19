<?php

declare(strict_types=1);

namespace App\Console;

use App\Console\Concerns\InteractsWithDlqSafety;
use App\Infrastructure\Messaging\DlqService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:queue:dlq:retry-all', description: 'Replay a bounded batch of dead messages for one queue')]
final class DlqRetryAllCommand extends Command
{
    use InteractsWithDlqSafety;

    public function __construct(private readonly DlqService $dlq)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('queue', InputArgument::REQUIRED, 'Functional queue name')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Batch limit (1-100)', '10')
            ->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Operator identity for the audit log')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Skip interactive confirmation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $limit = filter_var($input->getOption('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if (false === $limit) {
            $io->error('--limit must be between 1 and 100.');

            return Command::INVALID;
        }
        /** @var string $queue */
        $queue = $input->getArgument('queue');
        if (!$this->isConfirmed($input, $output, \sprintf('Replay at most %d dead messages for queue %s?', $limit, $queue))) {
            return Command::FAILURE;
        }
        $result = $this->dlq->retryAll($queue, $limit, $this->actor($input));
        $io->writeln(\sprintf('Replay requested: %d; failed to request: %d.', $result['retried'], \count($result['failed'])));
        foreach ($result['failed'] as $messageId => $reason) {
            $io->writeln(\sprintf('  %s: %s', $messageId, $reason));
        }

        return [] === $result['failed'] ? Command::SUCCESS : Command::FAILURE;
    }
}
