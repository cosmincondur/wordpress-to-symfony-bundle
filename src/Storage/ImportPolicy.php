<?php

declare(strict_types=1);

namespace CosminCondur\WordPressToSymfonyBundle\Storage;

final readonly class ImportPolicy
{
    public function __construct(
        public string $source = 'wordpress',
        public bool $allowEmpty = false,
        public int $maxHiddenPercent = 50,
    ) {
        if (!preg_match('/^[a-z][a-z0-9_-]*$/D', $source) || $maxHiddenPercent < 0 || $maxHiddenPercent > 100) {
            throw new \InvalidArgumentException('Sursă invalidă sau procent în afara intervalului 0–100.');
        }
    }

    public function check(int $active, int $hidden, int $previous): void
    {
        if ($active === 0) {
            if (!$this->allowEmpty) {
                throw new \RuntimeException("Colecția {$this->source} este goală. Pentru a retrage $hidden articole, folosește --allow-empty.");
            }

            return;
        }
        if ($hidden * 100 > $previous * $this->maxHiddenPercent) {
            throw new \RuntimeException("Import oprit pentru {$this->source}: $hidden din $previous articole ar fi retrase. Verifică --dry-run înainte de a mări --max-hidden-percent.");
        }
    }
}
