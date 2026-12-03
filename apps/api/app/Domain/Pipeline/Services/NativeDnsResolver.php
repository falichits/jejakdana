<?php

declare(strict_types=1);

namespace App\Domain\Pipeline\Services;

use App\Domain\Pipeline\Contracts\DnsResolverInterface;

class NativeDnsResolver implements DnsResolverInterface
{
    /**
     * Resolve a hostname using system host lookup and DNS A/AAAA records.
     *
     * @return list<string>
     */
    public function resolve(string $host): array
    {
        $normalized = strtolower(rtrim(trim($host), '.'));
        if ($normalized === '') {
            return [];
        }

        $unbracketed = trim($normalized, '[]');
        if (filter_var($unbracketed, FILTER_VALIDATE_IP) !== false) {
            return [$unbracketed];
        }

        $ipv4 = [];
        $ipv6 = [];

        set_error_handler(static fn (): bool => true);
        try {
            $hostByName = gethostbynamel($normalized);
            if (is_array($hostByName)) {
                foreach ($hostByName as $ip) {
                    if (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                        $ipv4[] = $ip;
                    }
                }
            }

            $recordsA = dns_get_record($normalized, DNS_A);
            if (is_array($recordsA)) {
                foreach ($recordsA as $record) {
                    if (isset($record['ip']) && is_string($record['ip'])) {
                        $ipv4[] = $record['ip'];
                    }
                }
            }

            $recordsAaaa = dns_get_record($normalized, DNS_AAAA);
            if (is_array($recordsAaaa)) {
                foreach ($recordsAaaa as $record) {
                    if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                        $ipv6[] = $record['ipv6'];
                    }
                }
            }
        } finally {
            restore_error_handler();
        }

        // Order IPv4 before IPv6 so dual-stack hosts resolve cleanly on IPv4-only Docker bridges.
        return array_values(array_unique([...$ipv4, ...$ipv6]));
    }
}
