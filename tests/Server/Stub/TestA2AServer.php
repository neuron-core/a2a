<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Server\Stub;

use NeuronCore\A2A\Contract\MessageHandlerInterface;
use NeuronCore\A2A\Contract\TaskRepositoryInterface;
use NeuronCore\A2A\Model\AgentCard\AgentCapabilities;
use NeuronCore\A2A\Model\AgentCard\AgentCard;
use NeuronCore\A2A\Model\AgentCard\AgentInterface;
use NeuronCore\A2A\Model\AgentCard\AgentSkill;
use NeuronCore\A2A\Repository\InMemoryTaskRepository;
use NeuronCore\A2A\Server\A2AServer;
use NeuronCore\A2A\Server\TaskPoller;

/**
 * Polls without sleeping and records reported failures instead of logging them.
 */
class TestA2AServer extends A2AServer
{
    public readonly RecordingLogger $logger;

    public function __construct(
        TaskRepositoryInterface $repository = new InMemoryTaskRepository(),
        MessageHandlerInterface $handler = new ScriptedHandler(),
        AgentCapabilities $capabilities = new AgentCapabilities(streaming: true),
        float $pollTimeout = 0.0,
    ) {
        $this->logger = new RecordingLogger();

        parent::__construct(
            new AgentCard(
                name: 'Test Agent',
                description: 'An agent for tests.',
                supportedInterfaces: [new AgentInterface('http://localhost')],
                version: '1.0.0',
                capabilities: $capabilities,
                defaultInputModes: ['text/plain', 'application/json'],
                defaultOutputModes: ['text/plain'],
                skills: [new AgentSkill('vision', 'Vision', 'Describes images.', ['image'], inputModes: ['image/png'])],
            ),
            $repository,
            $handler,
            $this->logger,
            $pollTimeout,
        );
    }

    /**
     * @return list<\Throwable>
     */
    public function reported(): array
    {
        return \array_map(fn (array $record): \Throwable => $record['context']['exception'], $this->logger->records);
    }

    protected function poller(TaskRepositoryInterface $repository, float $timeout): TaskPoller
    {
        return new RecordingTaskPoller($repository, $timeout);
    }
}
