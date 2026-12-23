<?php

declare(strict_types=1);

namespace CosminCondur\WordPressToSymfonyBundle\Command;

use CosminCondur\WordPressToSymfonyBundle\Storage\PostgreSQLStorage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'wordpress:purge-hidden', description: 'Numără sau șterge definitiv articolele retrase ale unei surse.')]
final class PurgeHiddenCommand extends Command
{
    public function __construct(private readonly PostgreSQLStorage $storage)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('source', InputArgument::REQUIRED, 'Numele sursei din PostgreSQL.');
        $this->addOption('execute', null, InputOption::VALUE_NONE, 'Șterge definitiv toate articolele retrase din sursă.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $execute = $input->getOption('execute');
        $count = $this->storage->purgeHidden($input->getArgument('source'), $execute);
        $output->writeln(sprintf('%s · articole retrase %d', $execute ? 'Ștergere definitivă' : 'Simulare', $count));

        return Command::SUCCESS;
    }
}
