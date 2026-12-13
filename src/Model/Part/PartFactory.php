<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Model\Part;

use NeuronCore\A2A\Model\File\FileWithBytes;
use NeuronCore\A2A\Model\File\FileWithUri;
use NeuronCore\A2A\Support\ProtoJson;

/**
 * @internal
 */
class PartFactory
{
    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): PartInterface
    {
        $mediaType = ProtoJson::string($data, 'mediaType');
        $filename = ProtoJson::string($data, 'filename');
        $metadata = ProtoJson::map($data, 'metadata');

        return match (ProtoJson::oneOf($data, ['text', 'raw', 'url', 'data'])) {
            'text' => new TextPart(ProtoJson::string($data, 'text') ?? '', $mediaType, $filename, $metadata),
            'raw' => new FilePart(new FileWithBytes(static::base64($data)), $mediaType, $filename, $metadata),
            'url' => new FilePart(new FileWithUri(ProtoJson::string($data, 'url') ?? ''), $mediaType, $filename, $metadata),
            'data' => new DataPart(ProtoJson::value($data, 'data'), $mediaType, $filename, $metadata),
        };
    }

    /**
     * ProtoJSON accepts both the standard and the URL-safe base64 alphabets for bytes,
     * but emits the standard one with padding, so the content is stored in that form.
     *
     * @param array<string, mixed> $data
     */
    protected static function base64(array $data): string
    {
        $bytes = \base64_decode(\strtr(ProtoJson::string($data, 'raw') ?? '', '-_', '+/'), true);

        if ($bytes === false) {
            throw new \InvalidArgumentException("Field 'raw' must be base64-encoded.");
        }

        return \base64_encode($bytes);
    }
}
