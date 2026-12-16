# A2A server for PHP

Expose an AI agent written in PHP to other agents over the [A2A protocol](https://a2a-protocol.org/latest/specification/) (Agent2Agent), version 1.0.

A2A is how agents talk to each other across applications, companies and vendors. A client agent reads your agent's **card** (what it can do and where to reach it), sends it **messages**, and follows the **tasks** they start, by polling or by streaming. This package implements the server side: the JSON-RPC methods, the task rules, streaming over server-sent events, and the version check. You bring the agent and a place to store tasks.

- Framework-free. Plain PHP 8.1+, and one dependency: `psr/log` (interfaces only).
- Tested against the official [A2A TCK](https://github.com/a2aproject/a2a-tck) over JSON-RPC: no failures, and all 66 MUST requirements it runs pass (see [Testing against the TCK](#testing-against-the-tck) for the rest). Known deviations from the spec are listed under [Known limits](#known-limits).
- Laravel and Symfony apps get a ready-made integration as a skill for AI coding agents (see [Laravel](#laravel) and [Symfony](#symfony)).

Upgrading from 1.x? Read [UPGRADE-2.0.md](UPGRADE-2.0.md).

## Contents

- [Install](#install)
- [Quick start](#quick-start)
- [The message handler](#the-message-handler)
- [Storing tasks](#storing-tasks)
- [Serving over HTTP](#serving-over-http)
- [Long work and streaming](#long-work-and-streaming)
- [Calling other agents](#calling-other-agents)
- [Errors and logging](#errors-and-logging)
- [What is supported](#what-is-supported)
- [Known limits](#known-limits)
- [Testing against the TCK](#testing-against-the-tck)

## Install

```bash
composer require neuron-core/a2a
```

## Quick start

An echo agent in one file, served by PHP's built-in server. Save it as `server.php` (the same agent is in [examples/a2a.php](examples/a2a.php)):

```php
<?php

require __DIR__ . '/vendor/autoload.php';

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
```

Run it and talk to it:

```bash
php -S 127.0.0.1:8000 server.php
```

```bash
curl -s http://127.0.0.1:8000/.well-known/agent-card.json
```

```bash
curl -s http://127.0.0.1:8000 -H 'Content-Type: application/json' -H 'A2A-Version: 1.0' \
  -d '{"jsonrpc":"2.0","id":1,"method":"SendMessage","params":{"message":{"messageId":"m-1","role":"ROLE_USER","parts":[{"text":"Hello"}]}}}'
```

Use `"method":"SendStreamingMessage"` (and `curl -N`) to receive the same updates as server-sent events, one at a time.

`InMemoryTaskRepository` forgets every task when the request ends, so `GetTask`, `ListTasks`, `CancelTask` and `SubscribeToTask` will not find them. A real agent needs a store: see [Storing tasks](#storing-tasks).

## The message handler

The handler is your agent. The server calls it once per message, and the handler yields what happens, in order. The server stores each update and streams it to the client.

```php
public function handle(RequestContext $context): iterable
{
    yield $context->status(TaskState::WORKING, 'Looking it up...');

    $answer = $this->agent->answer($context->message);   // your AI code

    yield $context->artifact([new TextPart($answer)]);
    yield $context->status(TaskState::COMPLETED);
}
```

- **`$context->message`** is the message the client sent. **`$context->task`** is its task, with the message already in its history: for a follow-up, the history holds every message of this task so far (not those of earlier tasks with the same `contextId`). If your agent keeps memory per conversation, key it by the caller and the `contextId`: the client chooses the `contextId`.
- **Finish** in a final state (`COMPLETED`, `FAILED`, `REJECTED`, `CANCELED`), or in a state that waits for the client (`INPUT_REQUIRED`, `AUTH_REQUIRED`). The client then answers with a follow-up message that carries the task's id, and the handler runs again.
- **Answer without a task**: yield one `$context->reply('text')` and nothing else. Only for a message the client sent without a task id (its task is still `SUBMITTED`); on a follow-up the client gets error -32006.
- **Stream long text** in chunks of one artifact: `$context->artifact([new TextPart($chunk)], artifactId: $id, append: true, lastChunk: $isLast)`, with the same `$id` each time and `append: false` on the first chunk. The stored task joins the chunks' text into one part.
- **Clean up** in a `finally` block: the server stops reading right after a final state, or as soon as the task was canceled.

The doc block of `MessageHandlerInterface` has the complete rules.

## Storing tasks

The server keeps tasks in your store, an implementation of `TaskRepositoryInterface`:

```php
public function save(Task $task): bool;
public function claim(Task $task, Task $waiting): bool;
public function find(string $taskId): ?Task;
public function list(ListTasksRequest $request): ListTasksResponse;
public function generateTaskId(): string;
public function generateContextId(): string;
```

- **`save()` never changes a finished task.** If the stored copy is already completed, failed, canceled or rejected, it writes nothing and returns `false`. With several PHP workers, the check and the write must happen together: in one conditional `UPDATE`, or in a transaction that locks the row.
- **`claim()` lets only one answer resume a waiting task.** When the client answers a task in `INPUT_REQUIRED` or `AUTH_REQUIRED`, the server stores it as `WORKING` with `claim()`, passing the copy it read as `$waiting`. Write it only if the stored task still has that status, same state and same timestamp, and return `false` otherwise: of two answers sent at the same moment, only one runs the handler, and the other gets error -32004. The check and the write must happen together, as in `save()`.
- **`list()`** filters by context, state and time, sorts by status time (newest first), and pages with an opaque `pageToken`. `InMemoryTaskRepository` shows the exact behaviour expected.
- **Each caller sees only its own tasks.** The A2A spec requires it for every task operation. Give your store the caller's identity (and the agent's, if several agents share it), and filter `find()` and `list()` by them.
- **Store tasks as JSON** with `NeuronCore\A2A\Support\Json`: `Json::encode($task->toArray())`, and read them back with `Task::fromArray(Json::decode($json))`. Plain `json_decode($json, true)` turns an empty `{}` into `[]`, which breaks some fields.

Examples: the database stores of the [Laravel skill](resources/boost/skills/a2a-laravel-server/references/task-store.md) and the [Symfony skill](resources/mate/skills/a2a-symfony-server/references/task-store.md) (MySQL, MariaDB, PostgreSQL or SQLite; scoped by agent and caller), and, for the locking only, the file store used by the TCK tests, [tests/Tck/FileTaskRepository.php](tests/Tck/FileTaskRepository.php) (not scoped to a caller, and not part of the installed package).

## Serving over HTTP

`A2AHttpHandler` serves the card on GET (at any path that ends in `/.well-known/agent-card.json`) and JSON-RPC on POST. It reads an `HttpRequest` and returns an `HttpResponse`:

- **Plain PHP**: `(new A2AHttpHandler($server))->handle(HttpRequest::fromGlobals())->send();`
- **A framework**: build `new HttpRequest($method, $path, $headers, $query, $body)` from the framework's request. `$headers` maps each header name to one string: join repeated values with `", "`. Then turn the `HttpResponse` into the framework's response: `status` and `headers`, and a `body` that is either a string or, for streams, an iterable of strings to send and flush one by one. For streams, also turn off `zlib.output_compression` and close PHP's output buffers first, as `HttpResponse::send()` does, or the events arrive all together at the end.

What clients see:

- They must send the header `A2A-Version: 1.0` with every JSON-RPC request. The card is never version-checked.
- Every JSON-RPC answer has HTTP status 200, errors included.
- The card is sent with `Cache-Control: public, max-age=3600` and an `ETag`: clients may keep an old card for up to an hour after you change it.
- A message part that declares a media type missing from the card's `defaultInputModes` (and from every skill's `inputModes`) is refused with error -32005. List every type you accept.

### Authentication

The spec requires every task operation to be authorized. The package does not authenticate callers: put your authentication in front of the POST endpoint only (the card stays public), build the store with the authenticated caller, and declare the scheme in the card with `securitySchemes` and `securityRequirements`. The Authentication sections of the [Laravel skill](resources/boost/skills/a2a-laravel-server/SKILL.md#authentication) (Sanctum) and of the [Symfony skill](resources/mate/skills/a2a-symfony-server/SKILL.md#authentication) (a token per client) do all of this.

### Laravel

The package ships a skill for AI coding agents, [`a2a-laravel-server`](resources/boost/skills/a2a-laravel-server/SKILL.md). It writes the controller, the routes, a database task store scoped to each caller, authentication, queued work and tests into a Laravel 12 or 13 app.

- With [Laravel Boost](https://laravel.com/docs/boost): run `php artisan boost:install` and select `neuron-core/a2a` when it asks which packages' skills to install.
- With other agents: `npx skills add neuron-core/a2a --skill a2a-laravel-server`. It installs the skill from the repository's default branch, while Boost installs the copy that matches your installed version.
- Or read the skill and follow it by hand: it is plain Markdown.

### Symfony

The package ships a skill for AI coding agents, [`a2a-symfony-server`](resources/mate/skills/a2a-symfony-server/SKILL.md). It writes the controller, the routes, a Doctrine task store scoped to each caller, token authentication, queued work with Messenger and tests into a Symfony 7.4 or 8.x app.

- With [Symfony AI Mate](https://symfony.com/doc/current/ai/components/mate.html): run `composer require --dev symfony/ai-mate` and let Composer trust `symfony/ai-mate-composer-plugin` when it asks (or run `composer config allow-plugins.symfony/ai-mate-composer-plugin true`), then `vendor/bin/mate init` and `vendor/bin/mate discover`. The skill is installed as `mate-a2a-symfony-server`, from your installed version, and every later `composer install` or `update` refreshes it. Mate also installs it in Laravel apps that use Mate: hide it there with `vendor/bin/mate skills:disable mate-a2a-symfony-server`.
- With other agents: `npx skills add neuron-core/a2a --skill a2a-symfony-server`, from the repository's default branch. Use one of the two ways, not both, or the agent gets two copies.
- Or read the skill and follow it by hand: it is plain Markdown.

Without `--skill`, `npx skills add neuron-core/a2a` asks which skill to install, but installs both when a coding agent runs it, or with `-y`.

## Long work and streaming

- Every blocking `SendMessage`, and every open stream, holds one PHP worker until the work ends. Plan the number of workers (e.g. PHP-FPM's `pm.max_children`) for the streams you expect.
- For long work, the handler can hand it to a queue: yield `WORKING`, dispatch a job, and return. The job has no caller, so it reads and saves the task through a store that is not scoped to a caller, and gives each new status a fresh UTC timestamp to the millisecond, such as `2026-01-01T12:00:00.000Z`: `claim()` tells statuses apart by it. The queued work of the [Laravel skill](resources/boost/skills/a2a-laravel-server/references/queued-work.md) and of the [Symfony skill](resources/mate/skills/a2a-symfony-server/references/queued-work.md) shows a complete job.
- The server watches the store and sends the client every change the job saves, for about `pollTimeout` seconds (up to 2 more): the 5th argument of `A2AServer`, 300 by default. Then a blocking `SendMessage` answers with the task as it is (still `WORKING`), and a stream ends. The client can call `GetTask` or `SubscribeToTask` later. A `SendMessage` with `returnImmediately: true` does not wait: it answers with the `WORKING` task as soon as the handler ends.
- While it waits, a stream sends a keep-alive comment at least every 2 seconds, so proxies keep it open. A blocking `SendMessage` sends nothing until it answers: keep `pollTimeout` well below your proxy's read timeout (60 seconds by default on nginx), or raise that timeout. A lower `pollTimeout` also ends streams sooner.
- Streamed responses carry `X-Accel-Buffering: no`, so nginx does not buffer them. Other proxies and CDNs must not buffer `text/event-stream` either.
- To stop work that runs elsewhere when a client cancels the task, also implement `CancelableHandlerInterface` on the handler.

## Calling other agents

`A2AClient` calls an A2A 1.0 agent over JSON-RPC, built with this package or not. Read the agent's card, then build the client from it:

```php
use NeuronCore\A2A\Client\A2AClient;
use NeuronCore\A2A\Client\AgentCardReader;
use NeuronCore\A2A\Enum\Role;
use NeuronCore\A2A\Model\Message;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Model\Request\SendMessageRequest;

$headers = ['Authorization' => "Bearer {$token}"];
$card = (new AgentCardReader())->read('https://agent.example.com', $headers);
$client = A2AClient::fromCard($card, $headers);

$request = new SendMessageRequest(new Message(\bin2hex(\random_bytes(16)), Role::USER, [new TextPart('Hello')]));

$result = $client->sendMessage($request);   // a Task, or a Message when the agent answers without a task
```

To receive each update as it happens, stream the message instead of sending it:

```php
foreach ($client->sendStreamingMessage($request) as $update) {
    // the Task first, then TaskStatusUpdateEvent and TaskArtifactUpdateEvent objects; or a single Message
}
```

- **The card**: `read()` takes the card's URL, or the agent's URL, to which it adds `/.well-known/agent-card.json`. `fromCard()` calls the first interface of the card that speaks JSON-RPC and A2A 1.x, and sends its `tenant`, if it has one, with every request. Without a card: `new A2AClient('https://agent.example.com/a2a', $headers)`.
- **The other methods**: `getTask($taskId, $historyLength)`, `listTasks(new ListTasksRequest(...))`, `cancelTask($taskId)`, `subscribeToTask($taskId)` (a stream, like `sendStreamingMessage()`) and `getExtendedAgentCard()`.
- **Headers**: the `$headers` you pass are added to every request: authentication, or `A2A-Extensions`. The client sends `A2A-Version: 1.0` itself.
- **Errors**: an error the agent answers is thrown as the matching exception of `NeuronCore\A2A\Exception` (e.g. `TaskNotFoundException`), with the agent's message; a code this package does not know becomes an `InternalErrorException`. When the agent cannot be reached, answers an HTTP status other than 200, or answers something that is not valid A2A, you get a `NeuronCore\A2A\Client\TransportException`: its code is the HTTP status, or 0 when no answer arrived, or when the agent then sent nothing for longer than the timeout or the connection was lost.
- **Streams**: the request is sent when you call the method, so an error before the stream starts is thrown by the call itself; an error during the stream is thrown by the loop. Leaving the loop early closes the connection once the stream is released: a `foreach` over the call itself does this; if you keep the stream in a variable, `unset()` it.
- **The transport**: by default, `StreamTransport` uses PHP's own HTTP streams, so no extension is needed except `ext-openssl` for https. It ignores the `http_proxy` and `https_proxy` environment variables, does not follow redirects, and gives up after 330 seconds without data: more than the 300 seconds an agent of this package may wait before it answers a blocking `SendMessage`. To change it, pass `new StreamTransport(timeout: 60.0)` to `new AgentCardReader()` and as the 3rd argument of `fromCard()` or `new A2AClient()`. To use another HTTP client (Guzzle, Symfony HttpClient, your framework's), implement `TransportInterface`, one `send()` method, and pass it in the same places: return a stream's body as an iterable of chunks, yielded as they arrive.

## Errors and logging

- Throw any exception from `NeuronCore\A2A\Exception` (they all extend `A2AException`) before the handler's first update, and the client gets that A2A error.
- Any other exception before the first update answers a generic "Internal error", so internal details never leak. After the first update, any exception fails the task.
- Pass a PSR-3 logger as the 4th argument of `A2AServer` to receive unexpected failures: every exception that is not an A2A error, and any exception after the handler's first update. Without one, they go to PHP's error log. An A2A error raised before the first update reaches only the client: one you throw, or -32006 when the handler's first yield is invalid (for example a reply to a follow-up).

## What is supported

| Method | |
|---|---|
| `SendMessage`, `SendStreamingMessage` | yes |
| `GetTask`, `ListTasks`, `CancelTask` | yes |
| `SubscribeToTask` | yes |
| `GetExtendedAgentCard` | partly: with `capabilities.extendedAgentCard` it answers the public card again (the spec requires authentication for it); without it, error -32004 |
| Push notification methods | no: they answer error -32003 |

`SendStreamingMessage` and `SubscribeToTask` need `capabilities.streaming: true` in the card; otherwise they answer error -32004.

Only the JSON-RPC binding is supported: no gRPC, no HTTP+JSON. Agent card signing is not supported. The same goes for `A2AClient`, which calls every method above except the push notification ones.

## Known limits

- **A2A 1.0 only.** A request without `A2A-Version: 1.0` gets error -32009: the spec says such a client speaks 0.3. Clients that still speak 0.3 (some platforms' built-in A2A clients, at the time of writing) cannot use this server.
- **`returnImmediately` does not interrupt the handler.** A `SendMessage` with `returnImmediately: true` answers as soon as the handler ends, without waiting for queued work, so a handler that queues its work answers at once. A handler that works synchronously still runs to its end first: PHP cannot keep working after it answers. Without `returnImmediately`, a `SendMessage` waits for a final or waiting state for about `pollTimeout` seconds, then answers with the task as it is, while the spec says it must wait for such a state.
- **A busy handler writes nothing.** Between two yields, a stream sends no keep-alive. A handler that computes for minutes without yielding can be cut by a proxy: yield progress updates, or use a queue.
- **A worker that dies leaves the task `WORKING`.** If PHP stops in the middle of a task (out of memory, a timeout, a deploy), the task stays `WORKING`, and follow-up messages are refused, until a client cancels it.

## Testing against the TCK

The package is tested against the [A2A TCK](https://github.com/a2aproject/a2a-tck) (JSON-RPC). The script starts the agent in `tests/Tck` and fails unless the MUST requirements that do not pass (manual checks, requirements the TCK has no test for, and tests it skips) are exactly those listed in `tests/Tck/expected-must-nonpass.txt`. In the current run, 66 MUST requirements pass and none fails. Of the other 49, 7 are manual checks, 17 have no TCK test, and 25 are skipped for features and card settings this setup does not use (push notifications, gRPC, HTTP+JSON, the extended card, streaming turned off, required extensions). A TCK pass is not full conformance: see [Known limits](#known-limits). Prepare a TCK checkout with [uv](https://docs.astral.sh/uv/) as described at the top of `tests/Tck/run.sh`, then:

```bash
TCK_DIR=/path/to/a2a-tck tests/Tck/run.sh
```

## License

MIT. See [LICENSE](LICENSE).
