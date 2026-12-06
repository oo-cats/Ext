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
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum count per batch', '20');
    }

    protected function fire(): int
    {
        $result = $this->achievements->work(max(1, min(100, (int) $this->input->getOption('limit'))));
        $this->output->writeln(sprintf('Evaluated %d, rechecked %d, paid %d, blocked %d', $result['evaluated'], $result['rechecked'], $result['paid'], $result['blocked']));

        return 0;
    }
}
