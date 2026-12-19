<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\Console\AbstractCommand;
use Symfony\Component\Console\Input\InputOption;

final class WorkCommand extends AbstractCommand
{
    public function __construct(private readonly ExportJobs $jobs, private readonly PdfWorker $worker, private readonly PublicationWorker $plans, private readonly IssueWorker $issues)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('ext:documents:exports')->setDescription('Check publication plans, release signed proofs and render queued publication PDFs')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum jobs per invocation', '3');
    }

    protected function fire(): int
    {
        $this->jobs->clean();
        $checked = $this->plans->due() + $this->issues->due();
        $this->output->writeln("Checked {$checked} publication plan(s).");
        $limit = max(1, min(20, (int) $this->input->getOption('limit')));
        for ($count = 0; $count < $limit && ($job = $this->jobs->claim()); $count++) $this->worker->run($job);
        $this->output->writeln("Processed {$count} PDF job(s).");
        \Local\Ext\Common\Operations::finished('exports');
        return 0;
    }
}
