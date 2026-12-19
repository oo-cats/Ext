<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Flarum\Console\AbstractCommand;
use Symfony\Component\Console\Input\InputOption;

final class WorkCommand extends AbstractCommand
{
    public function __construct(private readonly Achievements $achievements)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('ext:achievements:work')->setDescription('Evaluate due achievements and pay queued rewards')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum payments and reminders per run', '20')
            ->addOption('scan-limit', null, InputOption::VALUE_REQUIRED, 'Members per scan, default --limit. Set 0 to drain queued work')
            ->addOption('recheck-limit', null, InputOption::VALUE_REQUIRED, 'Maximum rechecks per run, default 3 times --limit');
    }

    protected function fire(): int
    {
        $limit = max(1, min(100, (int) $this->input->getOption('limit')));
        $scan = $this->input->getOption('scan-limit');
        $recheck = $this->input->getOption('recheck-limit');
        $result = $this->achievements->work($limit, $scan === null ? null : max(0, min(100, (int) $scan)),
            $recheck === null ? null : max(1, min(1000, (int) $recheck)));
        $this->output->writeln(sprintf('Evaluated %d, rechecked %d, paid %d, blocked %d', $result['evaluated'], $result['rechecked'], $result['paid'], $result['blocked']));

        \Local\Ext\Common\Operations::finished('achievements');
        return 0;
    }
}
