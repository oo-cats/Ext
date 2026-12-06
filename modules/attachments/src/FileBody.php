<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Laminas\Diactoros\CallbackStream;
use Laminas\Diactoros\Stream;

/** Use Flarum's streaming emitter with a seekable local file. */
final class FileBody extends CallbackStream
{
    private readonly Stream $file;

    /** @param resource $stream */
    public function __construct($stream)
    {
        $this->file = new Stream($stream);
        parent::__construct($this->file->getContents(...));
    }

    public function isSeekable(): bool { return $this->file->isSeekable(); }
    public function seek(int $offset, int $whence = SEEK_SET): void { $this->file->seek($offset, $whence); }
    public function rewind(): void { $this->file->rewind(); }
    public function isReadable(): bool { return $this->file->isReadable(); }
    public function read(int $length): string { return $this->file->read($length); }
    public function eof(): bool { return $this->file->eof(); }
}
