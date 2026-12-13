<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Support;

use NeuronCore\A2A\Support\Json;
use PHPUnit\Framework\TestCase;

class JsonTest extends TestCase
{
    public function test_decode_then_encode_keeps_empty_objects_and_empty_lists(): void
    {
        $this->assertSame('{"a":{},"b":[]}', Json::encode(Json::decode('{"a":{},"b":[]}')));
    }

    public function test_nested_empty_objects_survive_a_round_trip(): void
    {
        $json = '{"a":{"b":{}},"c":[{},{"d":{}}]}';

        $this->assertSame($json, Json::encode(Json::decode($json)));
    }

    public function test_decode_turns_non_empty_objects_into_associative_arrays(): void
    {
        $this->assertSame(
            ['a' => ['b' => 1], 'c' => [1, 2]],
            Json::decode('{"a":{"b":1},"c":[1,2]}')
        );
    }

    public function test_objects_keyed_like_a_list_survive_a_round_trip(): void
    {
        $json = '{"a":{"0":"x","1":"y"},"b":["x"],"c":{"1":"x"}}';

        $this->assertSame($json, Json::encode(Json::decode($json)));
    }

    public function test_decode_keeps_an_empty_object_as_std_class(): void
    {
        $this->assertEquals(new \stdClass(), Json::decode('{}'));
    }

    public function test_encode_keeps_slashes_unicode_and_zero_fractions(): void
    {
        $this->assertSame(
            '{"url":"https://example.com/a","text":"caffè","number":1.0}',
            Json::encode(['url' => 'https://example.com/a', 'text' => 'caffè', 'number' => 1.0])
        );
    }

    public function test_encode_replaces_invalid_utf8_instead_of_failing(): void
    {
        $this->assertSame("{\"text\":\"caff\u{FFFD}\"}", Json::encode(['text' => \substr('caffè', 0, 5)]));
    }

    public function test_decode_throws_on_invalid_json(): void
    {
        $this->expectException(\JsonException::class);

        Json::decode('{"a":');
    }
}
