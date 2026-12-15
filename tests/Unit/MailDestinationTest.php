<?php

namespace Tests\Unit;

use App\Services\MailSettingsService;
use PHPUnit\Framework\TestCase;

class MailDestinationTest extends TestCase
{
    public function test_unresolved_or_mixed_public_and_private_addresses_are_blocked(): void
    {
        $service = new class extends MailSettingsService
        {
            protected function resolveHost(string $host): array
            {
                return $host === 'mixed.example.org' ? ['8.8.8.8', '::1'] : [];
            }
        };

        $this->assertTrue($service->isBlockedHost('mixed.example.org'));
        $this->assertTrue($service->isBlockedHost('missing.example.org'));
        $this->assertTrue($service->isBlockedHost('::ffff:7f00:1'));
        $this->assertTrue($service->isBlockedHost('64:ff9b::7f00:1'));
    }
}
