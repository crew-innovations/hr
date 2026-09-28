<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Env;
use App\Core\Request;
use PHPUnit\Framework\TestCase;

/** Client IP detection for the office Wi-Fi check. */
final class RequestIpTest extends TestCase
{
    private function req(array $server): Request
    {
        return new Request('GET', '/', [], [], [], $server);
    }

    protected function setUp(): void
    {
        Env::set('TRUST_PROXY', 'false');
    }

    public function testDirectConnectionUsesRemoteAddress(): void
    {
        $r = $this->req(['REMOTE_ADDR' => '39.40.12.5']);
        $this->assertSame('39.40.12.5', $r->ip());
        $this->assertFalse($r->proxyDiagnostics()['warning']);
    }

    public function testHostHeadersWithSameAddressAreNotReportedAsCdn(): void
    {
        // Hostinger adds these itself, without a CDN
        $r = $this->req(['REMOTE_ADDR' => '39.40.12.5', 'HTTP_X_FORWARDED_FOR' => '39.40.12.5', 'HTTP_X_REAL_IP' => '39.40.12.5']);
        $this->assertSame('39.40.12.5', $r->ip());
        $this->assertFalse($r->proxyDiagnostics()['warning']);
    }

    public function testVisitorCannotFakeTheOfficeIp(): void
    {
        // a phone on mobile data sends a forged header; the server sees its real public address
        $r = $this->req(['REMOTE_ADDR' => '182.180.4.4', 'HTTP_X_FORWARDED_FOR' => '203.0.113.25']);
        $this->assertSame('182.180.4.4', $r->ip());
    }

    public function testInternalFrontServerIsTrustedAndUsesTheAddressItAdded(): void
    {
        // host's own internal proxy (private peer) appends the real client; a forged left entry is ignored
        $r = $this->req(['REMOTE_ADDR' => '10.0.0.7', 'HTTP_X_FORWARDED_FOR' => '203.0.113.25, 39.40.12.5']);
        $this->assertSame('39.40.12.5', $r->ip());
        $this->assertFalse($r->proxyDiagnostics()['warning']);
        $r = $this->req(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REAL_IP' => '39.40.12.5']);
        $this->assertSame('39.40.12.5', $r->ip());
    }

    public function testRealCdnIsReported(): void
    {
        $r = $this->req(['REMOTE_ADDR' => '104.16.1.1', 'HTTP_X_FORWARDED_FOR' => '39.40.12.5', 'HTTP_CF_CONNECTING_IP' => '39.40.12.5']);
        $this->assertTrue($r->proxyDiagnostics()['warning']);
        $this->assertSame('104.16.1.1', $r->ip(), 'an untrusted CDN is not believed');
    }

    public function testTrustProxySettingUsesForwardedAddress(): void
    {
        Env::set('TRUST_PROXY', 'true');
        $r = $this->req(['REMOTE_ADDR' => '104.16.1.1', 'HTTP_X_FORWARDED_FOR' => '39.40.12.5']);
        $this->assertSame('39.40.12.5', $r->ip());
        $this->assertFalse($r->proxyDiagnostics()['warning']);
        Env::set('TRUST_PROXY', 'false');
    }
}
