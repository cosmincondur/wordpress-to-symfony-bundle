<?php

declare(strict_types=1);

namespace CosminCondur\WordPressToSymfonyBundle\Command;

use CosminCondur\WordPressToSymfonyBundle\WordPress\WordPressSync;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'wordpress:sync', aliases: ['app:wordpress:sync'], description: 'Importă articolele publicate în WordPress.')]
final class WordPressSyncCommand extends Command
{
    public function __construct(
        private readonly WordPressSync $sync,
        private readonly string $lockPath,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Verifică importul fără modificări permanente.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file = fopen($this->lockPath, 'c');
        if (!$file || !flock($file, LOCK_EX | LOCK_NB)) {
            throw new \RuntimeException('Nu pot obține acces exclusiv pentru sincronizare.');
        }
        try {
            $dryRun = $input->getOption('dry-run');
            $result = $this->sync->run($dryRun);
            $output->writeln(sprintf('%s · %d articole active · %d retrase',
                $dryRun ? 'Simulare' : 'Sincronizare completă', $result['active'], $result['hidden']));
            return Command::SUCCESS;
        } finally {
            fclose($file);
        }
    }
}
