<?php

declare(strict_types=1);

namespace Local\Ext\Common;

final class DisplayAmount
{
    public static function format(string $integer, int $scale): string
    {
        if ($scale === 0) {
            return $integer;
        }

        $negative = str_starts_with($integer, '-');
        $digits = str_pad($negative ? substr($integer, 1) : $integer, $scale + 1, '0', STR_PAD_LEFT);

        return ($negative ? '-' : '').substr($digits, 0, -$scale).'.'.substr($digits, -$scale);
    }
}
