<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Flarum\Foundation\ErrorHandling\HandledError;

final class NativeError
{
    public function handle(ApiError $error): HandledError
    {
        $details = $error->pointer === null ? [] : ['source' => ['pointer' => $error->pointer]];
        if ($error->meta !== []) {
            $details['meta'] = $error->meta;
        }

        return (new HandledError($error, $error->reason, $error->status))->withDetails($details === [] ? [] : [$details]);
    }
}
