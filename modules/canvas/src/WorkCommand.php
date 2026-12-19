<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Flarum\Console\AbstractCommand;
use Local\Ext\Tasks\Rechecks;
use Symfony\Component\Console\Input\InputOption;

final class WorkCommand extends AbstractCommand
{
    public function __construct(private readonly Board $boards, private readonly Artwork $art, private readonly Renders $renders, private readonly Rechecks $rechecks)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('ext:canvas:work')->setDescription('Render published canvas versions and enqueue fact rechecks')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Facts per batch', '10')
            ->addOption('watch', null, InputOption::VALUE_NONE, 'Continuously process work')
            ->addOption('prune-days', null, InputOption::VALUE_REQUIRED, 'Prune derived cache older than this many days')
            ->addOption('rebuild', null, InputOption::VALUE_NONE, 'Rebuild the current published resources');
    }

    protected function fire(): int
    {
        $limit = min(100, max(1, (int) $this->input->getOption('limit')));
        if ($days = $this->input->getOption('prune-days')) {
            $this->output->writeln('Canvas cache files removed: '.$this->art->prune(max(1, (int) $days)));
        }
        $rebuild = $this->input->getOption('rebuild');
        $watch = $this->input->getOption('watch');
        $lastUpdate = 0;
        do {
            $failed = false;
            foreach ($this->boards->table('boards')->pluck('id') as $boardId) {
                if (!$this->renders->run((string) $boardId, $rebuild)) {
                    $failed = true;
                    $this->output->writeln('Canvas render failed for board '.$boardId.'.');
                }
            }
            if (!$this->renders->runArchives()) {
                $failed = true;
                $this->output->writeln('Canvas archive render failed.');
            }
            $rebuild = false;
            for ($i = 0; $i < $limit; ++$i) {
                if (!$this->boards->db->transaction(function (): bool {
                    $change = $this->boards->table('fact_changes')->orderBy('id')->lock('for update skip locked')->first();
                    if (!$change) {
                        return false;
                    }
                    $this->rechecks->notify('canvas', (string) $change->board_id, (string) $change->user_id, $change->occurred_at);
                    $this->boards->table('fact_changes')->where('id', $change->id)->delete();
                    return true;
                }, 3)) {
                    break;
                }
            }
            $this->boards->table('tickets')->where('expires_at', '<=', Board::now())->delete();
            $this->boards->table('restrictions')->where('expires_at', '<=', Board::now())->delete();
            $this->boards->table('receipts')->where('created_at', '<', Board::now(-86400))->delete();
            if (!$failed && time() - $lastUpdate >= 60) {
                \Local\Ext\Common\Operations::finished('canvas');
                $lastUpdate = time();
            }
            if ($watch) {
                sleep($failed ? 10 : 1);
            }
        } while ($watch);
        return $failed ? 1 : 0;
    }
}
