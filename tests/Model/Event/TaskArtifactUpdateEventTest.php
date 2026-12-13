<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Model\Event;

use NeuronCore\A2A\Model\Artifact;
use NeuronCore\A2A\Model\Event\TaskArtifactUpdateEvent;
use NeuronCore\A2A\Model\Part\DataPart;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Support\Json;
use NeuronCore\A2A\Tests\Support\AssertsWireJson;
use PHPUnit\Framework\TestCase;

class TaskArtifactUpdateEventTest extends TestCase
{
    use AssertsWireJson;

    public function test_omits_append_and_last_chunk_when_false(): void
    {
        $event = new TaskArtifactUpdateEvent('t-1', 'c-1', new Artifact('a-1', [new TextPart('chunk')]));

        $this->assertWireJson(
            '{"taskId":"t-1","contextId":"c-1","artifact":{"artifactId":"a-1","parts":[{"text":"chunk"}]}}',
            $event->toArray()
        );
    }

    public function test_emits_the_optional_fields_when_set(): void
    {
        $event = new TaskArtifactUpdateEvent('t-1', 'c-1', new Artifact('a-1', [new TextPart('end')]), true, true, ['seq' => 3]);

        $this->assertWireJson(
            '{"taskId":"t-1","contextId":"c-1","artifact":{"artifactId":"a-1","parts":[{"text":"end"}]},"append":true,"lastChunk":true,"metadata":{"seq":3}}',
            $event->toArray()
        );
    }

    /**
     * @dataProvider events
     */
    public function test_round_trips_through_its_array_form(TaskArtifactUpdateEvent $event): void
    {
        $this->assertSame(\serialize($event), \serialize(TaskArtifactUpdateEvent::fromArray($event->toArray())));
    }

    /**
     * @return array<string, array{TaskArtifactUpdateEvent}>
     */
    public static function events(): array
    {
        $artifact = new Artifact('a-1', [new TextPart('end'), new DataPart(['rows' => 3])], 'Report', 'The final report', ['seq' => 3], ['https://example.com/ext']);

        return [
            'minimal' => [new TaskArtifactUpdateEvent('t-1', 'c-1', new Artifact('a-1', [new TextPart('chunk')]))],
            'full' => [new TaskArtifactUpdateEvent('t-1', 'c-1', $artifact, true, true, ['seq' => 3])],
        ];
    }

    /**
     * @dataProvider invalidEvents
     */
    public function test_refuses_an_event_without_task_id_or_artifact(string $json): void
    {
        $this->expectException(\InvalidArgumentException::class);

        TaskArtifactUpdateEvent::fromArray(Json::decode($json));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidEvents(): array
    {
        return [
            'missing task id' => ['{"contextId":"c-1","artifact":{"artifactId":"a-1","parts":[{"text":"x"}]}}'],
            'missing artifact' => ['{"taskId":"t-1","contextId":"c-1"}'],
            'append not a boolean' => ['{"taskId":"t-1","artifact":{"artifactId":"a-1","parts":[{"text":"x"}]},"append":"yes"}'],
        ];
    }
}
