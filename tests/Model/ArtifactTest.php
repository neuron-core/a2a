<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Model;

use NeuronCore\A2A\Model\Artifact;
use NeuronCore\A2A\Support\Json;
use NeuronCore\A2A\Tests\Support\AssertsWireJson;
use PHPUnit\Framework\TestCase;

class ArtifactTest extends TestCase
{
    use AssertsWireJson;

    public function test_round_trips_proto_json(): void
    {
        $json = '{
            "artifactId": "a-1",
            "parts": [{"url": "https://example.com/out.png", "mediaType": "image/png"}, {"raw": "aGVsbG8="}],
            "name": "Output",
            "description": "The processed image",
            "metadata": {"pages": 1, "extra": {}},
            "extensions": ["https://example.com/ext"]
        }';

        $this->assertWireJson($json, Artifact::fromArray(Json::decode($json))->toArray());
    }

    public function test_reads_snake_case_fields(): void
    {
        $artifact = Artifact::fromArray(['artifact_id' => 'a-1', 'parts' => [['text' => 'done']]]);

        $this->assertWireJson('{"artifactId":"a-1","parts":[{"text":"done"}]}', $artifact->toArray());
    }

    public function test_requires_at_least_one_part(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('An artifact must have at least one part.');

        new Artifact('a-1', []);
    }

    /**
     * @dataProvider invalidArtifacts
     */
    public function test_rejects_invalid_input(string $json): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Artifact::fromArray(Json::decode($json));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidArtifacts(): array
    {
        return [
            'missing artifact id' => ['{"parts":[{"text":"done"}]}'],
            'missing parts' => ['{"artifactId":"a-1"}'],
            'empty parts' => ['{"artifactId":"a-1","parts":[]}'],
            'invalid part' => ['{"artifactId":"a-1","parts":[{"text":"a","url":"https://example.com"}]}'],
            'non-string name' => ['{"artifactId":"a-1","parts":[{"text":"a"}],"name":1}'],
        ];
    }
}
