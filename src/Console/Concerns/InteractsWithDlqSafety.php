<?php

declare(strict_types=1);

namespace App\Console\Concerns;

use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

trait InteractsWithDlqSafety
{
    protected function isConfirmed(InputInterface $input, OutputInterface $output, string $question, string $forceOption = 'force'): bool
    {
        if ($input->getOption($forceOption)) {
            return true;
        }
        if (!$input->isInteractive()) {
            $output->writeln('<error>Refusing a dangerous operation in non-interactive mode without --force.</error>');

            return false;
        }
        $helper = $this->getHelper('question');
        if (!$helper instanceof QuestionHelper) {
            return false;
        }

        return (bool) $helper->ask($input, $output, new ConfirmationQuestion($question.' [y/N] ', false));
    }

    protected function actor(InputInterface $input): string
    {
        $actor = $input->getOption('actor');
        if (\is_string($actor) && '' !== trim($actor)) {
            return trim($actor);
        }
        $env = getenv('OPERATOR_NAME') ?: getenv('USER') ?: getenv('USERNAME') ?: 'console';

        return (string) $env;
    }
}
