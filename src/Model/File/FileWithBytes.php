<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Model\File;

class FileWithBytes implements FileInterface
{
    /**
     * @param string $bytes The file content, base64-encoded as it travels on the wire.
     */
    public function __construct(
        public string $bytes,
    ) {
    }

    public function toArray(): array
    {
        return ['raw' => $this->bytes];
    }
}
