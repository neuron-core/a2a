<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use NeuronCore\A2A\Contract\MessageHandlerInterface;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Http\A2AHttpHandler;
use NeuronCore\A2A\Http\HttpRequest;
use NeuronCore\A2A\Model\AgentCard\AgentCapabilities;
use NeuronCore\A2A\Model\AgentCard\AgentCard;
use NeuronCore\A2A\Model\AgentCard\AgentInterface;
use NeuronCore\A2A\Model\AgentCard\AgentSkill;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Repository\InMemoryTaskRepository;
use NeuronCore\A2A\Server\A2AServer;
use NeuronCore\A2A\Server\RequestContext;

class EchoHandler implements MessageHandlerInterface
{
    public function handle(RequestContext $context): iterable
    {
        $text = $context->message->parts[0] instanceof TextPart ? $context->message->parts[0]->text : '';

        yield $context->status(TaskState::WORKING);
        yield $context->artifact([new TextPart("You said: {$text}")]);
        yield $context->status(TaskState::COMPLETED);
    }
}

$server = new A2AServer(
    new AgentCard(
        name: 'Echo Agent',
        description: 'Repeats what you say.',
        supportedInterfaces: [new AgentInterface('http://127.0.0.1:8000')],
        version: '1.0.0',
        capabilities: new AgentCapabilities(streaming: true),
        defaultInputModes: ['text/plain'],
        defaultOutputModes: ['text/plain'],
        skills: [new AgentSkill('echo', 'Echo', 'Repeats the text it receives.', ['demo'])],
    ),
    new InMemoryTaskRepository(),
    new EchoHandler(),
);

(new A2AHttpHandler($server))->handle(HttpRequest::fromGlobals())->send();
