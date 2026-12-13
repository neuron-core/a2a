<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Support;

/**
 * Custom stores keep a task lossless as JSON with Json::encode($task->toArray()) and
 * Task::fromArray(Json::decode($json)): plain json_decode($json, true) turns an empty {} into [].
 */
class Json
{
    /**
     * Objects become associative arrays, except those PHP would turn into a list (empty, or keyed "0", "1", ...):
     * they stay \stdClass, otherwise PHP would encode them back as a JSON array and break Struct/map fields.
     *
     * @throws \JsonException
     */
    public static function decode(string $json): mixed
    {
        return static::preserveObjects(\json_decode($json, false, 512, \JSON_THROW_ON_ERROR));
    }

    /**
     * Invalid UTF-8 (e.g. text cut by substr() in the middle of a character) becomes U+FFFD:
     * an agent's answer must always reach the client, never fail as a whole.
     *
     * @throws \JsonException
     */
    public static function encode(mixed $value): string
    {
        return \json_encode(
            $value,
            \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE
            | \JSON_PRESERVE_ZERO_FRACTION
        );
    }

    protected static function preserveObjects(mixed $value): mixed
    {
        if (!$value instanceof \stdClass && !\is_array($value)) {
            return $value;
        }

        $members = \array_map(static::preserveObjects(...), (array) $value);

        return $value instanceof \stdClass && \array_is_list($members) ? (object) $members : $members;
    }
}
