<?php

declare(strict_types=1);

namespace Local\Ext\Invitations;

use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use SensitiveParameter;

final class InvitationCode
{
    private ?string $key = null;

    public function __construct(private readonly ConnectionInterface $db) {}

    public function available(): bool
    {
        return extension_loaded('sodium') && $this->key() !== '';
    }

    /** @return array{0: string, 1: string} */
    public function issue(): array
    {
        $key = $this->requireKey();
        $raw = random_bytes(16);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return [hash('sha256', $raw, true), $nonce.sodium_crypto_secretbox($raw, $nonce, $key)];
    }

    public function reveal(#[SensitiveParameter] string $secret): string
    {
        $key = $this->requireKey();
        $size = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if (strlen($secret) !== $size + SODIUM_CRYPTO_SECRETBOX_MACBYTES + 16) {
            throw new ApiError('invitation_code_unavailable', 503);
        }
        $raw = sodium_crypto_secretbox_open(substr($secret, $size), substr($secret, 0, $size), $key);
        if ($raw === false) {
            throw new ApiError('invitation_code_unavailable', 503);
        }

        return self::encode($raw);
    }

    public static function digest(#[SensitiveParameter] string $value): string
    {
        if (strlen($value) > 64) {
            Input::bad('data/attributes/extInvitationCode', 'invitation_invalid');
        }
        $value = trim($value, " \t\r\n");
        if (!preg_match('/^iv1_([A-Za-z0-9_-]{22})$/D', $value, $matches)) {
            Input::bad('data/attributes/extInvitationCode', 'invitation_invalid');
        }
        $raw = base64_decode(strtr($matches[1], '-_', '+/').'==', true);
        if ($raw === false || self::encode($raw) !== $value) {
            Input::bad('data/attributes/extInvitationCode', 'invitation_invalid');
        }

        return hash('sha256', $raw, true);
    }

    private static function encode(#[SensitiveParameter] string $raw): string
    {
        return 'iv1_'.rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function requireKey(): string
    {
        if (!$this->available()) {
            throw new ApiError('invitation_code_unavailable', 503);
        }

        return $this->key;
    }

    private function key(): string
    {
        return $this->key ??= $this->loadKey();
    }

    private function loadKey(): string
    {
        $secret = (string) $this->db->table('settings')->where('key', 'local-ext.signing-key')->value('value');

        return strlen($secret) === 64 && ctype_xdigit($secret)
            ? hash_hkdf('sha256', hex2bin($secret), 32, 'local-ext.invitation.secretbox.v1') : '';
    }
}
