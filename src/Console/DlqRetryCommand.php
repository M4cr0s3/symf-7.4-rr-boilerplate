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

#[AsCommand(name: 'app:queue:dlq:retry', description: 'Replay one DLQ message through the transactional outbox')]
final class DlqRetryCommand extends Command
{
    use InteractsWithDlqSafety;

    public function __construct(private readonly DlqService $dlq)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('message_id', InputArgument::REQUIRED, 'Original message UUID')
            ->addOption('actor', null, InputOption::VALUE_REQUIRED, 'Operator identity for the audit log')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Skip interactive confirmation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        /** @var string $messageId */
        $messageId = $input->getArgument('message_id');
        if (!$this->isConfirmed($input, $output, \sprintf('Replay message %s with its original message_id?', $messageId))) {
            return Command::FAILURE;
        }
        try {
            $record = $this->dlq->retry($messageId, $this->actor($input));
        } catch (\Throwable $error) {
            $io->error($error->getMessage());

            return Command::FAILURE;
        }
        $io->success(\sprintf('Replay requested for %s (%s); the outbox publisher will deliver it.', $record->messageId, $record->queueName));

        return Command::SUCCESS;
    }
}
