<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Support;

use NeuronCore\A2A\Support\Uuid;
use PHPUnit\Framework\TestCase;

class UuidTest extends TestCase
{
    public function test_generates_different_version_4_uuids(): void
    {
        $uuid = Uuid::v4();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid);
        $this->assertNotSame($uuid, Uuid::v4());
    }
}
