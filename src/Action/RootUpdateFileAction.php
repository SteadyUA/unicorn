<?php

namespace SteadyUa\Unicorn\Action;

use Composer\IO\IOInterface;
use Composer\Json\JsonManipulator;
use RuntimeException;

/**
 * Writes links (require / require-dev / conflict) to the monorepo root composer.json.
 */
class RootUpdateFileAction extends AbstractAction
{
    private string $file;

    /** @var array<string, array{section: string, constraint: string}> */
    private array $changes;

    /**
     * @param array<string, array{section: string, constraint: string}> $changes package name => link
     */
    public function __construct(string $file, array $changes)
    {
        $this->file = $file;
        $this->changes = $changes;
    }

    public function exec(IOInterface $io): void
    {
        if ($this->changes) {
            $list = [];
            foreach ($this->changes as $name => $change) {
                $list[] = "$name ({$change['section']}: {$change['constraint']})";
            }
            $io->write('<info>updating monorepo root:</info> ' . implode(', ', $list));

            $manipulator = new JsonManipulator(file_get_contents($this->file));
            foreach ($this->changes as $name => $change) {
                if (!$manipulator->addLink($change['section'], $name, $change['constraint'])) {
                    throw new RuntimeException('Could not update ' . $this->file);
                }
            }
            file_put_contents($this->file, $manipulator->getContents());
        }

        parent::exec($io);
    }
}
