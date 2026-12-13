<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Model\Part;

use NeuronCore\A2A\Model\File\FileWithBytes;
use NeuronCore\A2A\Model\File\FileWithUri;
use NeuronCore\A2A\Model\Part\FilePart;
use PHPUnit\Framework\TestCase;

class FilePartTest extends TestCase
{
    public function test_bytes_are_emitted_as_raw(): void
    {
        $part = new FilePart(new FileWithBytes(\base64_encode('hello')), 'text/plain', 'hello.txt');

        $this->assertSame(
            ['raw' => 'aGVsbG8=', 'filename' => 'hello.txt', 'mediaType' => 'text/plain'],
            $part->toArray()
        );
    }

    public function test_uri_is_emitted_as_url(): void
    {
        $part = new FilePart(new FileWithUri('https://example.com/image.png'), metadata: ['size' => 10]);

        $this->assertSame(
            ['url' => 'https://example.com/image.png', 'metadata' => ['size' => 10]],
            $part->toArray()
        );
    }
}
