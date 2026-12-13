<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Model\Request;

use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Support\ProtoJson;

class ListTasksRequest
{
    /**
     * ProtoJSON also accepts an enum by its proto number, and the TaskState cases are not in proto order.
     */
    protected const STATUS_NUMBERS = [
        1 => TaskState::SUBMITTED,
        2 => TaskState::WORKING,
        3 => TaskState::COMPLETED,
        4 => TaskState::FAILED,
        5 => TaskState::CANCELED,
        6 => TaskState::INPUT_REQUIRED,
        7 => TaskState::REJECTED,
        8 => TaskState::AUTH_REQUIRED,
    ];

    public function __construct(
        public ?string $contextId = null,
        public ?TaskState $status = null,
        public ?int $pageSize = null,
        public ?string $pageToken = null,
        public ?int $historyLength = null,
        public ?string $statusTimestampAfter = null,
        public bool $includeArtifacts = false,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            contextId: ProtoJson::string($data, 'contextId'),
            status: static::status($data),
            pageSize: ProtoJson::int($data, 'pageSize'),
            pageToken: ProtoJson::string($data, 'pageToken'),
            historyLength: ProtoJson::int($data, 'historyLength'),
            statusTimestampAfter: ProtoJson::timestamp($data, 'statusTimestampAfter'),
            includeArtifacts: ProtoJson::bool($data, 'includeArtifacts'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ProtoJson::omitDefaults([
            'contextId' => $this->contextId,
            'status' => $this->status?->value,
            'pageSize' => $this->pageSize,
            'pageToken' => $this->pageToken,
            'historyLength' => $this->historyLength,
            'statusTimestampAfter' => $this->statusTimestampAfter,
            'includeArtifacts' => $this->includeArtifacts,
        ]);
    }

    /**
     * 0 is TASK_STATE_UNSPECIFIED: no filter.
     *
     * @param array<string, mixed> $data
     */
    protected static function status(array $data): ?TaskState
    {
        $number = ProtoJson::value($data, 'status');

        if (!\is_int($number)) {
            return ProtoJson::enum($data, 'status', TaskState::class);
        }

        if ($number === 0) {
            return null;
        }

        return static::STATUS_NUMBERS[$number] ?? throw new \InvalidArgumentException("Field 'status' has an unknown value '{$number}'.");
    }
}
