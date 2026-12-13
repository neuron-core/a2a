# Upgrading from 1.x to 2.0

Version 1.x used the A2A 0.3 method names, with its own parameters and task states. Version 2.0 speaks A2A 1.0, the first stable version of the protocol. What clients send and receive changed, so clients built against 1.x need updating, and almost every public API of this package changed too. This guide lists each change and what to do about it.

## Requirements

- PHP 8.2 or newer (1.x needed 8.1).
- One new dependency: `psr/log`, which only contains interfaces.

## The protocol

- **A2A 1.0 only.** Every JSON-RPC request must carry the header `A2A-Version: 1.0` (or the query parameter `A2A-Version=1.0`). A request without it gets error -32009: the spec says such a client speaks 0.3. The agent card is always served, whatever the version.
- **New method names**, plus two new methods for streaming:

  | 1.x | 2.0 (A2A 1.0) |
  |---|---|
  | `message/send` | `SendMessage` |
  | (none) | `SendStreamingMessage` |
  | `tasks/get` | `GetTask` |
  | `tasks/list` | `ListTasks` |
  | `tasks/cancel` | `CancelTask` |
  | (none) | `SubscribeToTask` |
  | `agent/getAuthenticatedExtendedCard` | `GetExtendedAgentCard` |

- **A new JSON format** (ProtoJSON): enums are written as `TASK_STATE_COMPLETED` and `ROLE_USER`, parts have no `kind` field, and every message has a `messageId`.
- **New parameters and results:**

  | | 1.x | 2.0 |
  |---|---|---|
  | `SendMessage` params | `taskId`, `messages: [...]`, `config` | `message` (one message, carrying `taskId` and `contextId`), `configuration`, `metadata` |
  | `SendMessage` result | the task | `{"task": ...}`, or `{"message": ...}` for a direct reply |
  | `GetTask`, `CancelTask` params | `taskId` | `id` (`GetTask` also takes `historyLength`) |
  | `ListTasks` params | `contextId`, `limit`, `offset` | `contextId`, `status`, `statusTimestampAfter`, `pageSize`, `pageToken`, `historyLength`, `includeArtifacts` |
  | `ListTasks` result | `tasks`, `total` | `tasks`, `nextPageToken`, `pageSize`, `totalSize` |
  | Task states | `queued`, `running`, `completed`, ... | `TASK_STATE_SUBMITTED`, `TASK_STATE_WORKING`, `TASK_STATE_COMPLETED`, ... |
  | Invalid JSON | HTTP 400 | HTTP 200 with error -32700 |
  | Unknown task, missing parameter | -32601 | each A2A error has its own code, e.g. -32001 for an unknown task |
- Push notifications, gRPC and the HTTP+JSON binding are not supported. The push notification methods answer error -32003.

## Building the server

In 1.x you extended `A2AServer`. In 2.0 you create it from its parts:

```php
// 1.x
class MyAgent extends A2AServer
{
    protected function taskRepository(): TaskRepositoryInterface { return new MyTaskRepository(); }
    protected function messageHandler(): MessageHandlerInterface { return new MyMessageHandler(); }
    protected function agentCard(): AgentCard { return new AgentCard(/* ... */); }
}

$server = new MyAgent();

// 2.0
$server = new A2AServer(
    new AgentCard(/* ... */),
    new MyTaskRepository(),
    new MyMessageHandler(),
    $logger,          // optional: any PSR-3 logger. Without one, failures go to PHP's error log.
);
```

- `A2AServer` is no longer abstract, and its protected hooks are gone: `handleMessageSend()`, `handleTasksGet()`, `handleTasksList()`, `handleTasksCancel()`, `handleGetAgentCard()`, `getTaskRepository()` and `getMessageHandler()`.
- `getAgentCard()` returns the `AgentCard` object, not an array.
- `handleRequest()` returns a `\Generator` for the two streaming methods. `A2AHttpHandler` turns it into server-sent events.
- `A2AServer` takes a 5th argument, `pollTimeout` (seconds, default 300): how long a request may wait for a task that another process is working on.

## The message handler

In 1.x the handler received the task and returned it finished. In 2.0 it yields what happens, one update at a time, so that streams can show progress:

```php
// 1.x
public function handle(Task $task, array $messages): Task
{
    // ... build and return the completed task
}

// 2.0
public function handle(RequestContext $context): iterable
{
    yield $context->status(TaskState::WORKING);
    yield $context->artifact([new TextPart('The answer')]);
    yield $context->status(TaskState::COMPLETED);
}
```

- `$context->message` is the message the client sent. `$context->task` is its task, with the message already in its history.
- Yield `$context->reply('text')` instead, and nothing else, to answer a message that starts a new task (one the client sent without a `taskId`) without creating a task. On a follow-up it fails with error -32006.
- The doc block of `MessageHandlerInterface` lists every rule (final states, follow-ups, errors, cancellation).
- To stop work that runs elsewhere when a client cancels the task, also implement `CancelableHandlerInterface`.

## The task repository

```php
// 1.x
public function save(Task $task): void;
public function findAll(array $filters = [], ?int $limit = null, ?int $offset = null): array;
public function count(array $filters = []): int;

// 2.0
public function save(Task $task): bool;
public function claim(Task $task, Task $waiting): bool;
public function list(ListTasksRequest $request): ListTasksResponse;
```

- `save()` must refuse to change a task that is already finished (completed, failed, canceled or rejected) and return `false`. When several PHP workers share the store, the check and the write must happen together (one conditional `UPDATE`, or a transaction that locks the row).
- `claim()` is new. The server calls it to store a task the client answered, now `WORKING`. Write the task only if the stored copy still has the status of `$waiting`, the copy the server read (same state and same timestamp), and return `false` otherwise, so that of two answers sent at the same moment only one runs the handler. With several PHP workers, check and write together, as in `save()`.
- `list()` replaces `findAll()` and `count()`. It filters by context, state and time, sorts by status time (newest first), and pages with an opaque `pageToken` instead of an offset. It refuses an unreadable `pageToken` by throwing `InvalidParamsException`.
- `find()`, `generateTaskId()` and `generateContextId()` did not change.
- Store a task as `Json::encode($task->toArray())` and read it back with `Task::fromArray(Json::decode($json))`, with `NeuronCore\A2A\Support\Json`. Do not use `serialize()`, nor plain `json_decode($json, true)`: it turns an empty `{}` into `[]`.
- **Tasks stored by 1.x cannot be read by 2.0**, whether serialized or saved as JSON: the states, the parts and `TaskStatus` changed. Empty the task table, or move it aside, before you deploy 2.0. Until you do, `GetTask` and `ListTasks` on old tasks answer -32603.
- The A2A spec requires each caller to see only its own tasks. Scope your store to the caller (see `InMemoryTaskRepository` for the rest of the contract, and the Laravel and Symfony skills for a database store that does both).

## HTTP

The HTTP interfaces became two small classes:

```php
// 1.x
$handler = new A2AHttpHandler($server, $agentCardProvider);
$handler->handle($request, $response);   // your HttpRequestInterface and HttpResponseInterface adapters

// 2.0
$response = (new A2AHttpHandler($server))->handle(HttpRequest::fromGlobals());
$response->send();
```

- `HttpRequestInterface` and `HttpResponseInterface` are removed. Build an `HttpRequest` from your framework's request (method, path, headers, query, body), and turn the returned `HttpResponse` (status, headers, body) into your framework's response. A streamed body is an iterable of strings.
- `AgentCardProviderInterface` is removed: the card is passed to the server's constructor.
- The card is served on GET (and HEAD) at any path that ends in `/.well-known/agent-card.json`, with an `ETag`.

## Laravel

The Laravel integration is removed from the package: `A2AServiceProvider`, `A2A::route()`, `A2AController`, `LaravelHttpRequest`, `LaravelHttpResponse`, `make:a2a` and its stubs. The package no longer depends on any framework.

Do this **before** `composer require neuron-core/a2a:^2.0`. Composer runs `php artisan package:discover` during the update, and a single leftover `A2A::route()` line makes every artisan command, and every request, fail.

1. Remove every `A2A::route()` call, and its `use` line, from your routes files.
2. Remove `NeuronCore\A2A\Laravel\A2AServiceProvider` from `config/app.php` (a leftover entry there breaks the app) and from `bootstrap/providers.php`.
3. Delete the classes `make:a2a` generated (server, handler, repository, card provider), or rewrite them: they extend the 1.x `A2AServer` and implement the 1.x interfaces.
4. Upgrade the package, then install the skill below.

Its replacement is a skill for AI coding agents, `a2a-laravel-server`, shipped in `resources/boost/skills`. It writes the controller, the routes, a database task store and tests into your app. With Laravel Boost, run `php artisan boost:install` and select `neuron-core/a2a`. You can also read `resources/boost/skills/a2a-laravel-server/SKILL.md` and follow it by hand.

## Models

| Class | 1.x | 2.0 |
|---|---|---|
| `AgentCard` | `protocolVersion`, `url`, `preferredTransport`, `additionalInterfaces`, `provider` (required), `streaming`, `pushNotifications`, `stateTransitionHistory`, `extensions`, `skills` (optional) | `supportedInterfaces: [new AgentInterface($url), ...]`, `capabilities: new AgentCapabilities(streaming: true, extensions: [...])`, `defaultInputModes`, `defaultOutputModes`, `skills` (required); `provider` is optional; `security` is now `securityRequirements`; `stateTransitionHistory` is removed |
| `AgentInterface` | `url`, `transport` (required) | `url`, `protocolBinding` (default `'JSONRPC'`), `protocolVersion`, `tenant` |
| `AgentSkill` | `tags` optional, `security` | `tags` required, `securityRequirements` |
| `AgentExtension` | `id`, `data` | `uri`, `description`, `required`, `params` |
| `Message` | `new Message('user', $parts)` | `new Message($messageId, Role::USER, $parts, $contextId, $taskId)`; at least one part |
| `TaskStatus` | `message` was a part | `message` is an optional `Message`; new `timestamp` |
| `TaskState` | `QUEUED`, `RUNNING`, ...; values like `'completed'` | `SUBMITTED` (was `QUEUED`), `WORKING` (was `RUNNING`); the other cases keep their names. Every value changed, e.g. `'completed'` is now `'TASK_STATE_COMPLETED'` |
| `Artifact` | `id` | `artifactId`, plus `name`, `description`, `extensions`; at least one part |
| `TextPart`, `FilePart`, `DataPart` | `mimeType` on `FilePart` (required) and `DataPart` (`'application/json'` by default) | `mediaType` (no default), `filename` and `metadata` on every part |
| `FileWithBytes`, `FileWithUri` | `fileName`, `mimeType` | only the bytes or the URI: the name and media type moved to `FilePart` |
| `Task` | `history`, `artifacts` and `metadata` could be `null` | they are arrays, empty by default |
| `JsonRpcRequest` | `params` of any type | `params` is an array; `fromArray()` validates the request and throws `InvalidRequestException` |

Every model has `toArray()` for the A2A 1.0 JSON format. Tasks, task statuses, messages, artifacts and requests also have `fromArray()`; parts are read with `PartFactory::fromArray()`. Build `AgentCard` with named arguments: the order of its arguments changed completely.

Request and result classes follow the 1.0 messages: `MessageSendParams` became `SendMessageRequest` (with `message`, `configuration` and `metadata` instead of `taskId`, `messages` and `config`), `ListTasksParams` became `ListTasksRequest`, and `ListTasksResult` became `ListTasksResponse`. `RequestParser` is removed: requests are read with `SendMessageRequest::fromArray()` and `ListTasksRequest::fromArray()`.

## Errors

Each A2A error has its own exception under `NeuronCore\A2A\Exception`, all extending `A2AException`. Throw one from a handler before its first update, and the client gets that error. Any other exception is logged, and the client gets a generic "Internal error", so internal details never leak.
