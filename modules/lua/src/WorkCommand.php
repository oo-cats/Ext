<?php

declare(strict_types=1);

namespace Local\Ext\Lua;

use Flarum\Console\AbstractCommand;
use Local\Ext\Lua\V2\Bindings;
use Local\Ext\Lua\V2\Events;
use Local\Ext\Lua\V2\Jobs;
use Symfony\Component\Console\Input\InputOption;

final class WorkCommand extends AbstractCommand
{
    public function __construct(
        private readonly Workflow $workflow, private readonly Runner $runner, private readonly Events $events,
        private readonly Jobs $jobs, private readonly Bindings $bindings,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('ext:lua:work')->setDescription('Apply confirmed Ext Lua plans and dispatch due scripts')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum worker turns', '20');
    }

    protected function fire(): int
    {
        $limit = min(200, max(1, (int) $this->input->getOption('limit')));
        $this->events->dispatch($limit);
        if (!$this->runner->available()) {
            $this->output->writeln('<error>Ext Lua runner is unavailable.</error>');

            return 1;
        }
        $this->events->schedule();
        $count = $this->jobs->work($limit);
        if ($count < $limit && $this->bindings->gate()->background) {
            $count += $this->workflow->work($limit - $count);
        }
        $this->output->writeln('Ext Lua worker turns: '.$count);

        return 0;
    }
}
