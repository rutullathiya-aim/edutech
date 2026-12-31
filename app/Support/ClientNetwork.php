<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\IpUtils;

class ClientNetwork
{
    /**
     * Get the network a client IP belongs to, for use in rate-limit keys.
     *
     * IPv4 addresses are returned whole. An IPv6 connection usually owns a whole /64 block,
     * so one device could use a fresh address for every request; IPv6 addresses are
     * therefore cut down to their /64 network (the last 8 bytes are zeroed).
     */
    public static function fromIp(?string $ip): string
    {
        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return 'unknown';
        }

        return IpUtils::anonymize($ip, 0, 8);
    }
}
