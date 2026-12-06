<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Flarum\Console\AbstractCommand;
use Symfony\Component\Console\Input\InputOption;

final class RolloverCommand extends AbstractCommand
{
    public function __construct(private readonly Periods $periods)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('ext:canvas:rollover')->setDescription('Archive canvas versions that reached their scheduled boundary')
            ->addOption('watch', null, InputOption::VALUE_NONE, 'Check once per minute in a standalone process');
    }

    protected function fire(): int
    {
        $watch = $this->input->getOption('watch');
        do {
            $closed = $this->periods->rolloverDue();
            if ($closed || !$watch) {
                $this->output->writeln('Canvas versions archived: '.$closed);
            }
            if ($watch) {
                sleep(60);
            }
        } while ($watch);
        return 0;
    }
}
