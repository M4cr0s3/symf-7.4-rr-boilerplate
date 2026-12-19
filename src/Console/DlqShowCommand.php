<?php

declare(strict_types=1);

namespace App\Console;

use App\Infrastructure\Database\DlqRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:queue:dlq:show', description: 'Show an archived DLQ message by its original message_id')]
final class DlqShowCommand extends Command
{
    public function __construct(private readonly DlqRepository $dlq)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('message_id', InputArgument::REQUIRED, 'Original message UUID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var string $messageId */
        $messageId = $input->getArgument('message_id');
        $record = $this->dlq->find($messageId);
        if (null === $record) {
            new SymfonyStyle($input, $output)->error('DLQ message was not found.');

            return Command::FAILURE;
        }
        $output->writeln(json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    }
}
