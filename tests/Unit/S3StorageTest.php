<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\S3Storage;
use PHPUnit\Framework\TestCase;

/** AWS SigV4 presigned-URL signing, checked against AWS's published example. */
final class S3StorageTest extends TestCase
{
    public function testMatchesTheAwsPresignedGetExample(): void
    {
        // From AWS docs: "Example: GET Object" (Signature Version 4, query parameters).
        $url = S3Storage::buildPresignedUrl(
            'GET', 'https', 'examplebucket.s3.amazonaws.com', '/test.txt',
            'AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
            'us-east-1', 86400, '20130524T000000Z'
        );
        $this->assertStringContainsString('X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404', $url);
        $this->assertStringContainsString('X-Amz-Credential=AKIAIOSFODNN7EXAMPLE%2F20130524%2Fus-east-1%2Fs3%2Faws4_request', $url);
        $this->assertStringStartsWith('https://examplebucket.s3.amazonaws.com/test.txt?', $url);
    }
}
