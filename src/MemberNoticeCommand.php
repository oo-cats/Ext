<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Flarum\Console\AbstractCommand;
use Symfony\Component\Console\Input\InputOption;

final class MemberNoticeCommand extends AbstractCommand
{
    public function __construct(private readonly MemberNotices $notices)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('ext:notices:work')->setDescription('Deliver queued Ext bell notifications')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum notices per batch', '100');
    }

    protected function fire(): int
    {
        $limit = max(1, min(500, (int) $this->input->getOption('limit')));
        $this->output->writeln(sprintf('Processed %d Ext notifications', $this->notices->work($limit)));

        \Local\Ext\Common\Operations::finished('notices');
        return 0;
    }
}
