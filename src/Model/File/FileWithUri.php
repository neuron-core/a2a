<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Model\File;

class FileWithUri implements FileInterface
{
    public function __construct(
        public string $uri,
    ) {
    }

    public function toArray(): array
    {
        return ['url' => $this->uri];
    }
}
