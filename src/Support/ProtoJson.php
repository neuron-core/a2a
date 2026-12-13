<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Support;

/**
 * Reads and writes fields following the ProtoJSON rules: a field is looked up by its
 * camelCase name, then by its proto (snake_case) name, and null means "not set".
 *
 * @internal
 */
class ProtoJson
{
    protected const RFC_3339 = '/^\d{4}-\d{2}-\d{2}[Tt]\d{2}:\d{2}:\d{2}(\.\d{1,9})?([Zz]|[+-]\d{2}:\d{2})\z/';

    /**
     * @param array<string, mixed> $data
     */
    public static function value(array $data, string $field, bool $required = false): mixed
    {
        $value = $data[$field] ?? $data[static::snakeCase($field)] ?? null;

        if ($required && ($value === null || $value === '')) {
            throw static::missing($field);
        }

        return $value;
    }

    /**
     * An empty string is the default value of a proto string field, so it reads as "not set".
     *
     * @param array<string, mixed> $data
     * @return ($required is true ? string : string|null)
     */
    public static function string(array $data, string $field, bool $required = false): ?string
    {
        $value = static::value($data, $field, $required);

        if ($value === null || $value === '') {
            return null;
        }

        return \is_string($value) ? $value : throw static::wrongType($field, 'a string');
    }

    /**
     * ProtoJSON writes 32-bit integers as JSON numbers or as strings, and readers accept both.
     *
     * @param array<string, mixed> $data
     */
    public static function int(array $data, string $field): ?int
    {
        $value = static::value($data, $field);

        if (\is_string($value) && \preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        return $value === null || \is_int($value) ? $value : throw static::wrongType($field, 'an integer');
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function bool(array $data, string $field): bool
    {
        $value = static::value($data, $field) ?? false;

        return \is_bool($value) ? $value : throw static::wrongType($field, 'a boolean');
    }

    /**
     * A proto enum holding its zero value (*_UNSPECIFIED) is the same as an unset field.
     *
     * @template T of \BackedEnum
     * @param array<string, mixed> $data
     * @param class-string<T> $enum
     * @return ($required is true ? T : T|null)
     */
    public static function enum(array $data, string $field, string $enum, bool $required = false): ?\BackedEnum
    {
        $name = static::string($data, $field);

        if ($name === null || \str_ends_with($name, '_UNSPECIFIED')) {
            return $required ? throw static::missing($field) : null;
        }

        return $enum::tryFrom($name) ?? throw new \InvalidArgumentException("Field '{$field}' has an unknown value '{$name}'.");
    }

    /**
     * Timestamps are RFC 3339 strings (e.g. 2026-12-10T12:00:00.123Z) that \DateTimeImmutable can read, which is
     * how they get compared. \DateTimeImmutable alone would also take words like "now" and read a time
     * without an offset in the server's own timezone.
     *
     * @param array<string, mixed> $data
     */
    public static function timestamp(array $data, string $field): ?string
    {
        $value = static::string($data, $field);

        if ($value === null || (\preg_match(static::RFC_3339, $value) === 1 && \date_create($value) !== false)) {
            return $value;
        }

        throw static::wrongType($field, 'a timestamp');
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function map(array $data, string $field, bool $required = false): array
    {
        return static::toMap(static::value($data, $field, $required) ?? [], $field);
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>>
     */
    public static function mapList(array $data, string $field): array
    {
        return \array_map(
            fn (mixed $item): array => static::toMap($item, $field),
            static::toList(static::value($data, $field) ?? [], $field)
        );
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    public static function stringList(array $data, string $field): array
    {
        $list = static::toList(static::value($data, $field) ?? [], $field);

        return \array_filter($list, \is_string(...)) === $list ? $list : throw static::wrongType($field, 'a list of strings');
    }

    /**
     * A protobuf oneof: exactly one of the fields must be set. Returns that field.
     *
     * @template T of string
     * @param array<string, mixed> $data
     * @param list<T> $fields
     * @return T
     */
    public static function oneOf(array $data, array $fields): string
    {
        $set = \array_values(\array_filter($fields, fn (string $field): bool => static::value($data, $field) !== null));

        return \count($set) === 1 ? $set[0] : throw new \InvalidArgumentException('Exactly one of ' . \implode(', ', $fields) . ' must be set.');
    }

    /**
     * ProtoJSON leaves out fields holding their default value.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public static function omitDefaults(array $fields): array
    {
        return \array_filter($fields, fn (mixed $value): bool => !\in_array($value, [null, '', false, []], true));
    }

    /**
     * Writes a Struct or map field that is sent even when empty: an empty PHP array would be encoded as [].
     *
     * @param array<string, mixed> $map
     * @return array<string, mixed>|\stdClass
     */
    public static function object(array $map): array|\stdClass
    {
        return $map ?: new \stdClass();
    }

    /**
     * @return list<mixed>
     */
    protected static function toList(mixed $value, string $field): array
    {
        return \is_array($value) && \array_is_list($value) ? $value : throw static::wrongType($field, 'a list');
    }

    /**
     * @return array<string, mixed>
     */
    public static function toMap(mixed $value, string $field): array
    {
        if ($value instanceof \stdClass && \get_object_vars($value) === []) {
            return [];
        }

        return \is_array($value) && ($value === [] || !\array_is_list($value)) ? $value : throw static::wrongType($field, 'an object');
    }

    protected static function snakeCase(string $field): string
    {
        return \strtolower((string) \preg_replace('/[A-Z]/', '_$0', $field));
    }

    protected static function missing(string $field): \InvalidArgumentException
    {
        return new \InvalidArgumentException("Field '{$field}' is required.");
    }

    protected static function wrongType(string $field, string $expected): \InvalidArgumentException
    {
        return new \InvalidArgumentException("Field '{$field}' must be {$expected}.");
    }
}
