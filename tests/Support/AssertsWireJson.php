<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Support;

use NeuronCore\A2A\Support\Json;

trait AssertsWireJson
{
    /**
     * Compares encoded JSON text, so key names, omitted fields and {} versus [] all count.
     *
     * @param array<string, mixed> $actual
     */
    protected function assertWireJson(string $expectedJson, array $actual): void
    {
        $this->assertSame(Json::encode(Json::decode($expectedJson)), Json::encode($actual));
    }
}
