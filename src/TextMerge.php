<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

final class TextMerge
{
    /** Returns null if overlapping changes need a decision from the author. */
    public static function merge(string $base, string $candidate, string $published): ?string
    {
        if ($candidate === $base) {
            return $published;
        }
        if ($published === $base || $candidate === $published) {
            return $candidate;
        }

        $files = $paths = [];
        try {
            foreach ([$candidate, $base, $published] as $content) {
                $file = tmpfile();
                if ($file === false) {
                    throw new ApiError('revision_merge_unavailable', 503);
                }
                $files[] = $file;
                if (fwrite($file, $content) !== strlen($content) || !fflush($file)) {
                    throw new ApiError('revision_merge_unavailable', 503);
                }
                $paths[] = stream_get_meta_data($file)['uri'];
            }
            $process = new Process(['git', 'merge-file', '--stdout', '--', ...$paths], timeout: 5);
            $status = $process->run();
            if ($status === 0) {
                return $process->getOutput();
            }
            if ($status > 0 && $status <= 127 && $process->getErrorOutput() === '') {
                return null;
            }
            throw new ApiError('revision_merge_unavailable', 503);
        } catch (ProcessTimedOutException) {
            throw new ApiError('revision_merge_unavailable', 503);
        } finally {
            foreach ($files as $file) {
                fclose($file);
            }
        }
    }
}
