<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Model\AgentCard;

use NeuronCore\A2A\Model\AgentCard\AgentSkill;
use PHPUnit\Framework\TestCase;

class AgentSkillTest extends TestCase
{
    public function test_always_emits_tags(): void
    {
        $this->assertSame(
            ['id' => 'echo', 'name' => 'Echo', 'description' => 'Repeats the input', 'tags' => []],
            (new AgentSkill('echo', 'Echo', 'Repeats the input', []))->toArray()
        );
    }

    public function test_emits_the_optional_fields_when_set(): void
    {
        $skill = new AgentSkill(
            id: 'echo',
            name: 'Echo',
            description: 'Repeats the input',
            tags: ['utility'],
            examples: ['say hi'],
            inputModes: ['text/plain'],
            outputModes: ['text/plain'],
            securityRequirements: [['schemes' => ['bearer' => ['list' => ['read']]]]],
        );

        $this->assertSame([
            'id' => 'echo',
            'name' => 'Echo',
            'description' => 'Repeats the input',
            'tags' => ['utility'],
            'examples' => ['say hi'],
            'inputModes' => ['text/plain'],
            'outputModes' => ['text/plain'],
            'securityRequirements' => [['schemes' => ['bearer' => ['list' => ['read']]]]],
        ], $skill->toArray());
    }

    /**
     * @dataProvider skills
     */
    public function test_round_trips_through_its_array_form(AgentSkill $skill): void
    {
        $this->assertSame(\serialize($skill), \serialize(AgentSkill::fromArray($skill->toArray())));
    }

    /**
     * @return array<string, array{AgentSkill}>
     */
    public static function skills(): array
    {
        return [
            'minimal' => [new AgentSkill('echo', 'Echo', 'Repeats the input', [])],
            'full' => [new AgentSkill(
                id: 'echo',
                name: 'Echo',
                description: 'Repeats the input',
                tags: ['utility'],
                examples: ['say hi'],
                inputModes: ['text/plain'],
                outputModes: ['text/plain'],
                securityRequirements: [['schemes' => ['bearer' => ['list' => ['read']]]]],
            )],
        ];
    }

    public function test_missing_fields_read_as_their_default(): void
    {
        $this->assertEquals(new AgentSkill('echo', '', '', []), AgentSkill::fromArray(['id' => 'echo']));
    }

    public function test_a_skill_without_id_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Field 'id' is required.");

        AgentSkill::fromArray(['name' => 'Echo']);
    }
}
