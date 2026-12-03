<?php

declare(strict_types=1);

namespace App\Domain\Pipeline\Contracts;

interface DnsResolverInterface
{
    /**
     * Resolve a hostname to a list of IPv4 and/or IPv6 addresses.
     *
     * @return list<string>
     */
    public function resolve(string $host): array;
}
