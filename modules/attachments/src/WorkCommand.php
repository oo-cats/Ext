<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Flarum\Console\AbstractCommand;
use Symfony\Component\Console\Input\InputOption;

final class WorkCommand extends AbstractCommand
{
    public function __construct(private readonly Cleanup $cleanup)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('ext:attachments:work')->setDescription('Collect expired attachments and unreferenced originals')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum records per phase', '100');
    }

    protected function fire(): int
    {
        $result = $this->cleanup->work(max(1, min(500, (int) $this->input->getOption('limit'))));
        $this->output->writeln(sprintf('Expired %d attachments, collected %d originals, deferred %d',
            $result['attachments'], $result['originals'], $result['deferred']));

        return 0;
    }
}
