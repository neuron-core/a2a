<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Model\Part;

use NeuronCore\A2A\Model\File\FileWithBytes;
use NeuronCore\A2A\Model\File\FileWithUri;
use NeuronCore\A2A\Model\Part\DataPart;
use NeuronCore\A2A\Model\Part\FilePart;
use NeuronCore\A2A\Model\Part\PartFactory;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Support\Json;
use NeuronCore\A2A\Tests\Support\AssertsWireJson;
use PHPUnit\Framework\TestCase;

class PartFactoryTest extends TestCase
{
    use AssertsWireJson;

    /**
     * @dataProvider protoJsonParts
     */
    public function test_round_trips_proto_json(string $json, string $expectedClass): void
    {
        $part = PartFactory::fromArray(Json::decode($json));

        $this->assertInstanceOf($expectedClass, $part);
        $this->assertWireJson($json, $part->toArray());
    }

    /**
     * @return array<string, array{string, class-string}>
     */
    public static function protoJsonParts(): array
    {
        return [
            'text' => ['{"text":"hello","metadata":{"k":{}},"filename":"a.txt","mediaType":"text/plain"}', TextPart::class],
            'empty text' => ['{"text":""}', TextPart::class],
            'raw' => ['{"raw":"aGVsbG8=","filename":"hello.txt","mediaType":"text/plain"}', FilePart::class],
            'empty raw' => ['{"raw":""}', FilePart::class],
            'url' => ['{"url":"https://example.com/a.png","mediaType":"image/png"}', FilePart::class],
            'empty url' => ['{"url":""}', FilePart::class],
            'data object' => ['{"data":{"a":{},"b":[]},"mediaType":"application/json"}', DataPart::class],
            'data list' => ['{"data":[1,"two",{}]}', DataPart::class],
            'data string' => ['{"data":"x"}', DataPart::class],
            'data number' => ['{"data":3.0}', DataPart::class],
            'data boolean' => ['{"data":false}', DataPart::class],
        ];
    }

    public function test_raw_content_is_kept_as_the_base64_string(): void
    {
        $part = PartFactory::fromArray(['raw' => 'aGVsbG8=']);

        $this->assertInstanceOf(FilePart::class, $part);
        $this->assertInstanceOf(FileWithBytes::class, $part->file);
        $this->assertSame('aGVsbG8=', $part->file->bytes);
        $this->assertSame('hello', \base64_decode($part->file->bytes));
    }

    /**
     * @dataProvider nonStandardBase64
     */
    public function test_stores_raw_content_in_the_standard_base64_alphabet_with_padding(string $raw, string $expected): void
    {
        $this->assertSame(['raw' => $expected], PartFactory::fromArray(['raw' => $raw])->toArray());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function nonStandardBase64(): array
    {
        return [
            'url-safe alphabet' => ['-_8=', '+/8='],
            'missing padding' => ['dGNraw', 'dGNraw=='],
            'whitespace' => ['dGNr aw==', 'dGNraw=='],
        ];
    }

    public function test_reads_url_content_as_a_file_with_uri(): void
    {
        $part = PartFactory::fromArray(['url' => 'https://example.com/a.png']);

        $this->assertInstanceOf(FilePart::class, $part);
        $this->assertInstanceOf(FileWithUri::class, $part->file);
        $this->assertSame('https://example.com/a.png', $part->file->uri);
    }

    public function test_reads_snake_case_fields(): void
    {
        $part = PartFactory::fromArray(['text' => 'hi', 'media_type' => 'text/plain']);

        $this->assertSame(['text' => 'hi', 'mediaType' => 'text/plain'], $part->toArray());
    }

    /**
     * @dataProvider partsWithoutExactlyOneContent
     */
    public function test_requires_exactly_one_of_text_raw_url_or_data(string $json): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Exactly one of text, raw, url, data must be set.');

        PartFactory::fromArray(Json::decode($json));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function partsWithoutExactlyOneContent(): array
    {
        return [
            'none' => ['{"mediaType":"text/plain"}'],
            'text and data' => ['{"text":"a","data":{}}'],
            'raw and url' => ['{"raw":"YQ==","url":"https://example.com/a"}'],
            'legacy kind only' => ['{"kind":"text"}'],
        ];
    }

    /**
     * @dataProvider invalidParts
     */
    public function test_rejects_invalid_content(string $json): void
    {
        $this->expectException(\InvalidArgumentException::class);

        PartFactory::fromArray(Json::decode($json));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidParts(): array
    {
        return [
            'raw that is not base64' => ['{"raw":"not base64!"}'],
            'non-string text' => ['{"text":1}'],
            'non-string url' => ['{"url":["https://example.com"]}'],
            'non-string media type' => ['{"text":"a","mediaType":5}'],
            'non-object metadata' => ['{"text":"a","metadata":"x"}'],
        ];
    }
}
