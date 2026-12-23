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
        $this->addOption('source', null, InputOption::VALUE_REQUIRED, 'Colecția configurată.', 'wordpress');
        $this->addOption('allow-empty', null, InputOption::VALUE_NONE, 'Permite o colecție fără articole publice.');
        $this->addOption('max-hidden-percent', null, InputOption::VALUE_REQUIRED, 'Procentul maxim de retrageri pentru o colecție negoală.', '50');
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
            $limit = filter_var($input->getOption('max-hidden-percent'), FILTER_VALIDATE_INT);
            if ($limit === false) {
                throw new \InvalidArgumentException('--max-hidden-percent necesită un număr întreg între 0 și 100.');
            }
            $source = $input->getOption('source');
            $result = $this->sync->run($dryRun, $input->getOption('allow-empty'), $limit, $source);
            $output->writeln(sprintf('%s · %s · active %d · retrase %d',
                $dryRun ? 'Simulare' : 'Sincronizare completă', $source, $result['active'], $result['hidden']));
            return Command::SUCCESS;
        } finally {
            fclose($file);
        }
    }
}
