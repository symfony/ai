<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Agent\Command;

use Symfony\AI\Agent\Exception\RuntimeException;
use Symfony\AI\Agent\MessageStore\ManagedMessageStoreInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Agent\MessageStore\TraceableMessageStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * @author Guillaume Loulier <personal@guillaumeloulier.fr>
 */
#[AsCommand(name: 'ai:message-store:drop', description: 'Drop the required infrastructure for the message store')]
final class DropMessageStoreCommand extends Command
{
    /**
     * @param ServiceProviderInterface<MessageStoreInterface> $stores
     */
    public function __construct(
        private readonly ServiceProviderInterface $stores,
    ) {
        parent::__construct();
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('store')) {
            $suggestions->suggestValues(array_keys($this->stores->getProvidedServices()));
        }
    }

    protected function configure(): void
    {
        $this
            ->addArgument('store', InputArgument::REQUIRED, 'Name of the store to drop')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Force dropping the message store even if it contains messages')
            ->setHelp(<<<EOF
The <info>%command.name%</info> command drop the message store:

    <info>php %command.full_name% <store></info>
EOF
            )
        ;
    }

    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        $storeName = $input->getArgument('store');
        if (!$this->stores->has($storeName)) {
            throw new RuntimeException(\sprintf('The "%s" message store does not exist.', $storeName));
        }

        $store = $this->stores->get($storeName);
        if ($store instanceof TraceableMessageStore) {
            $store = $store->getDecoratedStore();
        }
        if (!$store instanceof ManagedMessageStoreInterface) {
            throw new RuntimeException(\sprintf('The "%s" message store does not support to be dropped.', $storeName));
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$input->getOption('force')) {
            $io->warning('The --force option is required to drop the message store.');

            return Command::FAILURE;
        }

        $storeName = $input->getArgument('store');

        $store = $this->stores->get($storeName);
        \assert($store instanceof ManagedMessageStoreInterface);

        try {
            $store->drop();
            $io->success(\sprintf('The "%s" message store was dropped successfully.', $storeName));
        } catch (\Exception $e) {
            throw new RuntimeException(\sprintf('An error occurred while dropping the "%s" message store: ', $storeName).$e->getMessage(), previous: $e);
        }

        return Command::SUCCESS;
    }
}
