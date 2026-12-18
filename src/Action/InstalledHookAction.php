<?php

namespace SteadyUa\Unicorn\Action;

use Composer\IO\IOInterface;
use Composer\Package\CompletePackageInterface;
use Composer\Package\PackageInterface;
use SteadyUa\Unicorn\Utils;
use Throwable;

/**
 * The first step of a chain: once all the next steps have succeeded (their backups are removed too),
 * runs the post-uni-install script of the reinstalled packages that define it,
 * e.g. to signal a long-running process to restart. It does not run if the chain fails.
 *
 * Its failure does not undo the chain: some packages may have already signalled the restart.
 * The command reports the failure instead.
 */
class InstalledHookAction extends AbstractAction
{
    public const SCRIPT = 'post-uni-install';

    private Utils $utils;

    /** @var array<string, CompletePackageInterface> */
    private array $packages = [];

    private bool $failed = false;

    /**
     * @param PackageInterface[] $packages the reinstalled packages
     */
    public function __construct(Utils $utils, array $packages)
    {
        $this->utils = $utils;
        foreach ($packages as $package) {
            if ($package instanceof CompletePackageInterface && isset($package->getScripts()[self::SCRIPT])) {
                $this->packages[$package->getName()] = $package;
            }
        }
    }

    public function exec(IOInterface $io): void
    {
        parent::exec($io);

        if (empty($this->packages)) {
            return;
        }
        $io->write('<info>running scripts (' . self::SCRIPT . '):</info> ' . implode(' ', array_keys($this->packages)));
        try {
            $this->failed = $this->utils->runScripts([self::SCRIPT], $this->packages) > 0;
        } catch (Throwable $e) {
            $this->failed = true;
            $io->writeError('<error>' . $e->getMessage() . '</error>');
        }
        if ($this->failed) {
            $io->writeError('<error>The packages are installed, but ' . self::SCRIPT . ' failed.</error>');
        }
    }

    public function isFailed(): bool
    {
        return $this->failed;
    }
}
