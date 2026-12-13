<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Model\Part;

use NeuronCore\A2A\Support\ProtoJson;

class DataPart implements PartInterface
{
    /**
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public mixed $data,
        public ?string $mediaType = null,
        public ?string $filename = null,
        public array $metadata = [],
    ) {
    }

    public function toArray(): array
    {
        return ['data' => $this->data] + ProtoJson::omitDefaults([
            'metadata' => $this->metadata,
            'filename' => $this->filename,
            'mediaType' => $this->mediaType,
        ]);
    }
}
