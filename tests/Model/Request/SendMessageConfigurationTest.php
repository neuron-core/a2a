<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Model\Request;

use NeuronCore\A2A\Model\Request\SendMessageConfiguration;
use NeuronCore\A2A\Support\Json;
use NeuronCore\A2A\Tests\Support\AssertsWireJson;
use PHPUnit\Framework\TestCase;

class SendMessageConfigurationTest extends TestCase
{
    use AssertsWireJson;

    public function test_round_trips_proto_json(): void
    {
        $json = '{"acceptedOutputModes":["text/plain"],"historyLength":0,"returnImmediately":true}';

        $configuration = SendMessageConfiguration::fromArray(Json::decode($json));

        $this->assertSame(0, $configuration->historyLength);
        $this->assertWireJson($json, $configuration->toArray());
    }

    public function test_reads_snake_case_fields(): void
    {
        $configuration = SendMessageConfiguration::fromArray([
            'accepted_output_modes' => ['application/json'],
            'history_length' => 2,
            'return_immediately' => true,
        ]);

        $this->assertSame(['application/json'], $configuration->acceptedOutputModes);
        $this->assertSame(2, $configuration->historyLength);
        $this->assertTrue($configuration->returnImmediately);
    }

    public function test_defaults_when_empty_and_ignores_push_notification_config(): void
    {
        $configuration = SendMessageConfiguration::fromArray(Json::decode('{"taskPushNotificationConfig":{"url":"https://example.com/hook"}}'));

        $this->assertSame([], $configuration->acceptedOutputModes);
        $this->assertNull($configuration->historyLength);
        $this->assertFalse($configuration->returnImmediately);
        $this->assertSame([], $configuration->toArray());
    }

    /**
     * @dataProvider invalidConfigurations
     */
    public function test_rejects_invalid_input(string $json): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SendMessageConfiguration::fromArray(Json::decode($json));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidConfigurations(): array
    {
        return [
            'non-integer history length' => ['{"historyLength":"two"}'],
            'string return immediately' => ['{"returnImmediately":"yes"}'],
            'non-string output modes' => ['{"acceptedOutputModes":[1]}'],
        ];
    }
}
