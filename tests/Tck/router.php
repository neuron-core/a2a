<?php

declare(strict_types=1);

/**
 * Router for the PHP built-in server: php -S 127.0.0.1:8000 tests/Tck/router.php
 * Serves the agent card and the JSON-RPC endpoint at the root. Set A2A_TCK_TASKS to choose where tasks are stored.
 */

use NeuronCore\A2A\Http\A2AHttpHandler;
use NeuronCore\A2A\Http\HttpRequest;
use NeuronCore\A2A\Model\AgentCard\AgentCapabilities;
use NeuronCore\A2A\Model\AgentCard\AgentCard;
use NeuronCore\A2A\Model\AgentCard\AgentInterface;
use NeuronCore\A2A\Model\AgentCard\AgentSkill;
use NeuronCore\A2A\Server\A2AServer;
use NeuronCore\A2A\Tests\Tck\FileTaskRepository;
use NeuronCore\A2A\Tests\Tck\TckMessageHandler;

require __DIR__ . '/../../vendor/autoload.php';

/**
 * The TCK leaves subscriptions to tasks that never finish, and each one holds a worker of the built-in
 * server until it times out. The built-in server also hands two connections opened at the same moment to
 * one worker now and then, which serves them one after the other: when the TCK opens two subscriptions at
 * once and drops the first one, the second must still answer within its 10 s window. Hence the 5 s poll timeout.
 * No logger is given: failures go to PHP's error log, which the built-in server writes to its stderr (server.log).
 */
$server = new A2AServer(
    new AgentCard(
        name: 'TCK agent',
        description: 'Answers the A2A TCK test messages.',
        supportedInterfaces: [new AgentInterface('http://' . ($_SERVER['HTTP_HOST'] ?? '127.0.0.1'))],
        version: '1.0.0',
        capabilities: new AgentCapabilities(streaming: true),
        defaultInputModes: ['text/plain', 'application/json'],
        defaultOutputModes: ['text/plain', 'application/json'],
        skills: [new AgentSkill('tck', 'TCK', 'Behaves as the messageId prefix of the TCK asks.', ['tck'])],
    ),
    new FileTaskRepository(\getenv('A2A_TCK_TASKS') ?: \sys_get_temp_dir() . '/a2a-tck-tasks'),
    new TckMessageHandler(),
    pollTimeout: 5.0,
);

(new A2AHttpHandler($server))->handle(HttpRequest::fromGlobals())->send();
