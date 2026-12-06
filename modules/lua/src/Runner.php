<?php

declare(strict_types=1);

namespace Local\Ext\Lua;

final class Runner
{
    private const FRAME_LIMIT = 262144;

    private function binary(): string
    {
        return getenv('EXT_LUA_RUNNER') ?: __DIR__.'/../runtime/.build/ext-lua-runner';
    }

    public function available(): bool
    {
        return getenv('EXT_LUA_DISABLED') !== '1' && function_exists('proc_open')
            && is_file($this->binary()) && is_executable($this->binary());
    }

    public function execute(array $input, callable $call, float $seconds, bool $typed = false): mixed
    {
        if (!$this->available()) {
            throw new Failure('runtime_unavailable', 503);
        }

        $process = @proc_open([$this->binary()], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', '/dev/null', 'a'],
        ], $pipes, sys_get_temp_dir(), []);
        if (!is_resource($process)) {
            throw new Failure('runtime_unavailable', 503);
        }

        $deadline = hrtime(true) + (int) ($seconds * 1_000_000_000);
        $buffer = '';
        $id = 0;
        $apiFailure = null;
        try {
            stream_set_blocking($pipes[0], false);
            stream_set_blocking($pipes[1], false);
            $this->write($pipes[0], $input, $deadline);
            while (true) {
                $message = $this->read($pipes[1], $buffer, $deadline, $typed);
                if (($message['type'] ?? null) === 'result' && array_key_exists('value', $message)) {
                    return $message['value'];
                }
                if (($message['type'] ?? null) === 'error') {
                    $reason = $message['error'] ?? '';
                    if ($reason === 'api_error' && $apiFailure !== null) {
                        throw $apiFailure;
                    }
                    throw new Failure(in_array($reason, [
                        'syntax_error', 'script_error', 'instruction_limit', 'memory_limit', 'protocol_error',
                        'isolation_failed', 'serialization_error', 'call_limit',
                    ], true) ? $reason : 'runtime_error');
                }
                if (($message['type'] ?? null) !== 'call' || ($message['id'] ?? null) !== ++$id
                    || !is_string($message['name'] ?? null) || !is_array($message['args'] ?? null)
                    || !array_is_list($message['args'])) {
                    throw new Failure('runtime_protocol_error', 503);
                }
                try {
                    $response = ['id' => $id, 'ok' => true, 'value' => $call($message['name'], $message['args'], $deadline)];
                } catch (Failure $failure) {
                    if ($typed) {
                        throw $failure;
                    }
                    $apiFailure = $failure;
                    $response = ['id' => $id, 'ok' => false, 'error' => $failure->reason];
                }
                $this->write($pipes[0], $response, $deadline);
            }
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_terminate($process, 9);
            proc_close($process);
        }
    }

    private function write($stream, array $message, int $deadline): void
    {
        $encoded = self::encode($message)."\n";
        if (strlen($encoded) > self::FRAME_LIMIT) {
            throw new Failure('runtime_payload_too_large');
        }
        $offset = 0;
        while ($offset < strlen($encoded)) {
            $this->wait($stream, true, $deadline);
            $written = fwrite($stream, substr($encoded, $offset, 8192));
            if ($written === false || ($written === 0 && feof($stream))) {
                throw new Failure('runtime_disconnected', 503);
            }
            $offset += $written;
        }
    }

    private function read($stream, string &$buffer, int $deadline, bool $typed): array
    {
        while (($newline = strpos($buffer, "\n")) === false) {
            $this->wait($stream, false, $deadline);
            $data = fread($stream, 8192);
            if ($data === false || ($data === '' && feof($stream))) {
                throw new Failure('runtime_disconnected', 503);
            }
            $buffer .= $data;
            if (strlen($buffer) > self::FRAME_LIMIT) {
                throw new Failure('runtime_payload_too_large');
            }
        }

        try {
            $decoded = json_decode(substr($buffer, 0, $newline), !$typed, 24, JSON_THROW_ON_ERROR);
            if ($typed && $decoded instanceof \stdClass) {
                $decoded = (array) $decoded;
            }
        } catch (\JsonException) {
            throw new Failure('runtime_protocol_error', 503);
        }
        $buffer = substr($buffer, $newline + 1);

        return is_array($decoded) ? $decoded : throw new Failure('runtime_protocol_error', 503);
    }

    private function wait($stream, bool $writing, int $deadline): void
    {
        $remaining = intdiv($deadline - hrtime(true), 1000);
        if ($remaining <= 0) {
            throw new Failure('runtime_timeout', 503);
        }
        $read = $writing ? [] : [$stream];
        $write = $writing ? [$stream] : [];
        $except = [];
        $ready = @stream_select($read, $write, $except, intdiv($remaining, 1_000_000), $remaining % 1_000_000);
        if ($ready !== 1) {
            throw new Failure($ready === 0 ? 'runtime_timeout' : 'runtime_disconnected', 503);
        }
    }

    public static function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
