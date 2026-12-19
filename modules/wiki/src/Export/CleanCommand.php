<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\Console\AbstractCommand;

final class CleanCommand extends AbstractCommand
{
    public function __construct(private readonly ExportJobs $jobs, private readonly CoverSources $covers)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('ext:documents:clean')->setDescription('Remove orphaned document export files');
    }

    protected function fire(): int
    {
        $this->covers->clean();
        $this->jobs->cleanOrphans();
        return 0;
    }
}
