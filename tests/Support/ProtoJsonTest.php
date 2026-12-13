<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Support;

use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Support\ProtoJson;
use PHPUnit\Framework\TestCase;

class ProtoJsonTest extends TestCase
{
    public function test_reads_the_camel_case_name_first_then_the_snake_case_name(): void
    {
        $this->assertSame('camel', ProtoJson::value(['contextId' => 'camel', 'context_id' => 'snake'], 'contextId'));
        $this->assertSame('snake', ProtoJson::value(['context_id' => 'snake'], 'contextId'));
        $this->assertSame(3, ProtoJson::int(['history_length' => 3], 'historyLength'));
        $this->assertSame(['t-0'], ProtoJson::stringList(['reference_task_ids' => ['t-0']], 'referenceTaskIds'));
    }

    public function test_absent_or_null_fields_read_as_their_default(): void
    {
        $data = ['text' => null];

        $this->assertNull(ProtoJson::value($data, 'text'));
        $this->assertNull(ProtoJson::string($data, 'text'));
        $this->assertNull(ProtoJson::int($data, 'pageSize'));
        $this->assertFalse(ProtoJson::bool($data, 'includeArtifacts'));
        $this->assertNull(ProtoJson::enum($data, 'status', TaskState::class));
        $this->assertNull(ProtoJson::timestamp($data, 'timestamp'));
        $this->assertSame([], ProtoJson::map($data, 'metadata'));
        $this->assertSame([], ProtoJson::mapList($data, 'parts'));
        $this->assertSame([], ProtoJson::stringList($data, 'extensions'));
    }

    public function test_an_empty_string_reads_as_unset(): void
    {
        $data = ['contextId' => '', 'timestamp' => '', 'status' => ''];

        $this->assertNull(ProtoJson::string($data, 'contextId'));
        $this->assertNull(ProtoJson::timestamp($data, 'timestamp'));
        $this->assertNull(ProtoJson::enum($data, 'status', TaskState::class));
    }

    public function test_reads_typed_values(): void
    {
        $data = [
            'text' => 'hello',
            'pageSize' => 0,
            'append' => true,
            'state' => 'TASK_STATE_WORKING',
            'timestamp' => '2026-12-10T12:00:00.123Z',
            'parts' => [['text' => 'a'], new \stdClass()],
            'extensions' => ['https://example.com/ext'],
        ];

        $this->assertSame('hello', ProtoJson::string($data, 'text', true));
        $this->assertSame(0, ProtoJson::int($data, 'pageSize'));
        $this->assertTrue(ProtoJson::bool($data, 'append'));
        $this->assertSame(TaskState::WORKING, ProtoJson::enum($data, 'state', TaskState::class, true));
        $this->assertSame('2026-12-10T12:00:00.123Z', ProtoJson::timestamp($data, 'timestamp'));
        $this->assertSame('2026-12-10T14:00:00+02:00', ProtoJson::timestamp(['t' => '2026-12-10T14:00:00+02:00'], 't'));
        $this->assertSame([['text' => 'a'], []], ProtoJson::mapList($data, 'parts'));
        $this->assertSame(['https://example.com/ext'], ProtoJson::stringList($data, 'extensions'));
    }

    public function test_an_integer_also_reads_from_a_numeric_string(): void
    {
        $this->assertSame(10, ProtoJson::int(['pageSize' => '10'], 'pageSize'));
        $this->assertSame(-3, ProtoJson::int(['historyLength' => '-3'], 'historyLength'));
    }

    public function test_an_empty_object_reads_as_an_empty_map(): void
    {
        $this->assertSame([], ProtoJson::map(['metadata' => new \stdClass()], 'metadata'));
    }

    public function test_an_unspecified_enum_reads_as_unset(): void
    {
        $this->assertNull(ProtoJson::enum(['status' => 'TASK_STATE_UNSPECIFIED'], 'status', TaskState::class));
    }

    /**
     * @dataProvider missingRequiredFields
     */
    public function test_required_fields_must_be_set(\Closure $read): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Field 'field' is required.");

        $read();
    }

    /**
     * @return array<string, array{\Closure}>
     */
    public static function missingRequiredFields(): array
    {
        return [
            'absent' => [fn () => ProtoJson::value([], 'field', true)],
            'null' => [fn () => ProtoJson::string(['field' => null], 'field', true)],
            'empty string' => [fn () => ProtoJson::string(['field' => ''], 'field', true)],
            'absent map' => [fn () => ProtoJson::map([], 'field', true)],
            'absent enum' => [fn () => ProtoJson::enum([], 'field', TaskState::class, true)],
            'unspecified enum' => [fn () => ProtoJson::enum(['field' => 'TASK_STATE_UNSPECIFIED'], 'field', TaskState::class, true)],
        ];
    }

    /**
     * @dataProvider wrongTypes
     */
    public function test_rejects_values_of_the_wrong_type(\Closure $read, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $read();
    }

    /**
     * @return array<string, array{\Closure, string}>
     */
    public static function wrongTypes(): array
    {
        return [
            'string' => [fn () => ProtoJson::string(['f' => 1], 'f'), "Field 'f' must be a string."],
            'int' => [fn () => ProtoJson::int(['f' => '1.5'], 'f'), "Field 'f' must be an integer."],
            'bool' => [fn () => ProtoJson::bool(['f' => 'true'], 'f'), "Field 'f' must be a boolean."],
            'enum' => [fn () => ProtoJson::enum(['f' => 'working'], 'f', TaskState::class), "Field 'f' has an unknown value 'working'."],
            'timestamp' => [fn () => ProtoJson::timestamp(['f' => 'not-a-timestamp'], 'f'), "Field 'f' must be a timestamp."],
            'timestamp word' => [fn () => ProtoJson::timestamp(['f' => 'now'], 'f'), "Field 'f' must be a timestamp."],
            'timestamp without offset' => [fn () => ProtoJson::timestamp(['f' => '2023-10-27T10:00:00'], 'f'), "Field 'f' must be a timestamp."],
            'timestamp out of range' => [fn () => ProtoJson::timestamp(['f' => '2026-13-45T12:00:00Z'], 'f'), "Field 'f' must be a timestamp."],
            'map given a string' => [fn () => ProtoJson::map(['f' => 'x'], 'f'), "Field 'f' must be an object."],
            'map given a list' => [fn () => ProtoJson::map(['f' => [1, 2]], 'f'), "Field 'f' must be an object."],
            'map list given an object' => [fn () => ProtoJson::mapList(['f' => ['a' => 1]], 'f'), "Field 'f' must be a list."],
            'map list given scalars' => [fn () => ProtoJson::mapList(['f' => ['a']], 'f'), "Field 'f' must be an object."],
            'string list given numbers' => [fn () => ProtoJson::stringList(['f' => [1]], 'f'), "Field 'f' must be a list of strings."],
        ];
    }

    public function test_omit_defaults_drops_unset_values_but_keeps_zero(): void
    {
        $this->assertSame(
            ['historyLength' => 0, 'text' => 'a', 'append' => true, 'parts' => [1]],
            ProtoJson::omitDefaults([
                'contextId' => null,
                'historyLength' => 0,
                'name' => '',
                'text' => 'a',
                'lastChunk' => false,
                'append' => true,
                'metadata' => [],
                'parts' => [1],
            ])
        );
    }
}
