<?php

declare(strict_types=1);

namespace Local\Ext\Bounties;

use Flarum\Console\AbstractCommand;
use Symfony\Component\Console\Input\InputOption;

final class WorkCommand extends AbstractCommand
{
    public function __construct(private readonly Bounties $bounties)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('ext:bounties:work')->setDescription('Refund expired bounties')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum bounties per batch', '100');
    }

    protected function fire(): int
    {
        $result = $this->bounties->work(max(1, min(200, (int) $this->input->getOption('limit'))));
        $this->bounties->remind(max(1, min(200, (int) $this->input->getOption('limit'))));
        $this->output->writeln(sprintf('Refunded %d, failed %d', $result['refunded'], $result['failed']));

        \Local\Ext\Common\Operations::finished('bounties');
        return 0;
    }
}
