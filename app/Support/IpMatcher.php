<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Matches an IP address against a list of addresses / CIDR ranges (IPv4 and IPv6).
 */
final class IpMatcher
{
    /** @return list<string> normalised, valid entries from free text (one per line / comma separated) */
    public static function parseList(?string $text): array
    {
        $entries = preg_split('/[\s,;]+/', (string) $text) ?: [];
        $valid = [];
        foreach ($entries as $entry) {
            $entry = trim($entry);
            if ($entry !== '' && self::isValidEntry($entry)) {
                $valid[] = $entry;
            }
        }
        return array_values(array_unique($valid));
    }

    public static function isValidEntry(string $entry): bool
    {
        if (str_contains($entry, '/')) {
            [$ip, $bits] = explode('/', $entry, 2);
            if (!ctype_digit($bits) || !filter_var($ip, FILTER_VALIDATE_IP)) {
                return false;
            }
            $max = str_contains($ip, ':') ? 128 : 32;
            return (int) $bits >= 0 && (int) $bits <= $max;
        }
        return (bool) filter_var($entry, FILTER_VALIDATE_IP);
    }

    /** @param list<string> $list */
    public static function matches(string $ip, array $list): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        foreach ($list as $entry) {
            if (!str_contains($entry, '/')) {
                if (@inet_pton($entry) === $packed) {
                    return true;
                }
                continue;
            }
            [$net, $bits] = explode('/', $entry, 2);
            $netPacked = @inet_pton($net);
            if ($netPacked === false || strlen($netPacked) !== strlen($packed)) {
                continue;
            }
            $bits = (int) $bits;
            $bytes = intdiv($bits, 8);
            $rem = $bits % 8;
            if (substr($packed, 0, $bytes) !== substr($netPacked, 0, $bytes)) {
                continue;
            }
            if ($rem === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $rem)) & 0xFF;
            if ((ord($packed[$bytes]) & $mask) === (ord($netPacked[$bytes]) & $mask)) {
                return true;
            }
        }
        return false;
    }
}
