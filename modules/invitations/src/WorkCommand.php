<?php

declare(strict_types=1);

namespace Local\Ext\Invitations;

use Flarum\Console\AbstractCommand;
use Symfony\Component\Console\Input\InputOption;

final class WorkCommand extends AbstractCommand
{
    public function __construct(private readonly Rewards $rewards)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('ext:invitations:work')->setDescription('Confirm invited registrations and pay due rewards')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum invitations per batch', '50');
    }

    protected function fire(): int
    {
        $result = $this->rewards->work(max(1, min(100, (int) $this->input->getOption('limit'))));
        $this->output->writeln(sprintf('Confirmed %d, paid %d, deferred %d, blocked %d', ...array_values($result)));

        \Local\Ext\Common\Operations::finished('invitations');
        return 0;
    }
}
