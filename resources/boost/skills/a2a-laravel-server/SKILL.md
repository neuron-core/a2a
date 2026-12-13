---
name: a2a-laravel-server
description: Serves an AI agent from a Laravel application over the A2A protocol (version 1.0, JSON-RPC binding) with the neuron-core/a2a package. Covers the routes, the controller that bridges Laravel requests and responses, the agent card, the message handler, a database task store scoped to the agent and the caller, authentication, queued work for long tasks, and feature tests. Use when adding, changing or debugging an A2A agent endpoint in a Laravel app.
---

# A2A server in Laravel

`neuron-core/a2a` (version 2) implements the protocol: the JSON-RPC methods, the task rules, streaming over SSE and the version check. It contains no Laravel code. This skill adds the few files that connect it to a Laravel 12 or 13 app:

| File | What it does | How many |
|---|---|---|
| `app/Http/Controllers/A2AController.php` | Turns a Laravel request into the package's `HttpRequest`, and its `HttpResponse` back into a Laravel response. | One per app |
| `app/A2A/DatabaseTaskRepository.php` and a migration | Stores the tasks of every agent. A caller only sees its own tasks, of the agent it calls. | One per app |
| `app/A2A/SupportMessageHandler.php` | The agent's work: reads the message and yields task updates. | One per agent |
| `app/A2A/SupportAgent.php` | Builds the agent's server from its card, its handler and the store. | One per agent |
| `routes/api.php` | Two routes per agent: the card (GET) and the endpoint (POST). | Two lines per agent |

The examples use an agent called "Support". For another agent, rename the classes (`SupportAgent`, `SupportMessageHandler`), the route paths and names (`a2a/support`, `a2a.support`, and the route name that `card()` passes to `route()`), the store's `'agent' => 'support'` and the card's texts. Apart from the route name, leave the card's `supportedInterfaces` argument as it is.

## Rules to keep

- **A2A 1.0 only.** Every JSON-RPC request needs the header `A2A-Version: 1.0`; without it the client gets error -32009. Platforms that still call agents over A2A 0.3 cannot use this server.
- **Every JSON-RPC answer is HTTP 200**, errors included. Don't add middleware that rewrites response bodies.
- **The card stays public.** Put authentication middleware on the POST route only.
- **Tasks are scoped to the agent and the caller** (A2A spec, section 13.1). The store records both for every task, and only finds and lists the tasks that match them. An agent without authentication has one caller, `guest`: all its clients see each other's tasks. An agent whose tasks are private needs the "Authentication" section.
- **Build the server for each request**, as `SupportAgent::server()` does. Never bind it as a singleton: the store holds the caller's identity.

## 1. Install the package

```bash
composer require neuron-core/a2a:^2.0
```

The routes go in `routes/api.php`, which has no CSRF check and no session. If the file does not exist, `php artisan install:api` creates it (it also installs Sanctum). `routes/web.php` works too, but it starts a session and sets a cookie on every A2A call, and the paths must be excluded from CSRF in `bootstrap/app.php`: `$middleware->validateCsrfTokens(except: ['a2a/*']);`.

## 2. The controller

One controller serves every agent. The route tells it which agent class to use.

```php
<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use NeuronCore\A2A\Http\A2AHttpHandler;
use NeuronCore\A2A\Http\HttpRequest;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class A2AController
{
    /**
     * @param  class-string  $agent  Set by the route: the class whose server() answers this agent.
     */
    public function __invoke(Request $request, string $agent): SymfonyResponse
    {
        $response = (new A2AHttpHandler(app($agent)->server()))->handle(new HttpRequest(
            $request->getMethod(),
            $request->getPathInfo(),
            array_map(fn (array $values): string => implode(', ', $values), $request->headers->all()),
            $request->query->all(),
            $request->getContent(),
        ));

        if (is_string($response->body)) {
            return new Response($response->body, $response->status, $response->headers);
        }

        // Compressed output reaches the client only when it ends: turn it off before the headers are sent.
        ini_set('zlib.output_compression', '0');

        return new StreamedResponse(function () use ($response): void {
            // Close the server's output buffers, so each event leaves at once. Not under the CLI, where tests
            // read the stream through a buffer of their own.
            if (PHP_SAPI !== 'cli') {
                while (ob_get_level() > 0 && ob_end_flush()) {
                }
            }

            foreach ($response->body as $chunk) {
                echo $chunk;

                if (ob_get_level() > 0) {
                    ob_flush();
                }

                flush();
            }
        }, $response->status, $response->headers);
    }
}
```

## 3. The task store

Follow [references/task-store.md](references/task-store.md): it adds a migration and `App\A2A\DatabaseTaskRepository`. Then run `php artisan migrate`.

The package also has `NeuronCore\A2A\Repository\InMemoryTaskRepository`. It forgets every task when the request ends, so `GetTask`, `ListTasks`, `CancelTask` and `SubscribeToTask` cannot find them. Use it only in unit tests.

## 4. The message handler

The handler does the agent's work. It yields what happens, in order:

```php
<?php

namespace App\A2A;

use NeuronCore\A2A\Contract\MessageHandlerInterface;
use NeuronCore\A2A\Enum\TaskState;
use NeuronCore\A2A\Model\Part\PartInterface;
use NeuronCore\A2A\Model\Part\TextPart;
use NeuronCore\A2A\Server\RequestContext;

class SupportMessageHandler implements MessageHandlerInterface
{
    public function handle(RequestContext $context): iterable
    {
        yield $context->status(TaskState::WORKING);

        $question = collect($context->message->parts)
            ->map(fn (PartInterface $part): string => $part instanceof TextPart ? $part->text : '')
            ->implode("\n");

        // Call the real agent here (an LLM library, an HTTP API...).
        $answer = "You said: {$question}";

        yield $context->artifact([new TextPart($answer)]);
        yield $context->status(TaskState::COMPLETED);
    }
}
```

What the handler can yield:

- **Task updates**: `$context->status(TaskState::..., 'optional text')` and `$context->artifact([parts])`. The server stores each update and streams it to the client.
- **The end of the work**: a final state (`COMPLETED`, `FAILED`, `REJECTED`, `CANCELED`), or a state that waits for the client (`INPUT_REQUIRED`, `AUTH_REQUIRED`). The client then sends a follow-up message with the task's `taskId`. `$context->task->history` holds the conversation so far.
- **A direct answer**: exactly one `$context->reply('text')`, and nothing else. No task is created. Only allowed for the first message of a task (`$context->task->status->state === TaskState::SUBMITTED`); on a follow-up the client gets error -32006.
- **Long text in chunks**: `$context->artifact([new TextPart($chunk)], artifactId: $id, append: true, lastChunk: $isLast)`, with the same `$id` for every chunk and `append: false` on the first one.

Errors:

- Throw an `NeuronCore\A2A\Exception\A2AException` subclass (e.g. `InvalidParamsException`) before the first yield, and the client gets that error. Any other exception before the first yield answers "Internal error".
- Once something was yielded, any exception fails the task.
- Every exception that is not an A2A error is logged.
- The server stops reading right after a final state, or as soon as the task was canceled. Put cleanup code in a `finally` block.

The client chooses `contextId`, and nothing ties it to a caller. If the agent keeps its own memory per conversation, key it by the caller and the `contextId`, never by the `contextId` alone.

Work that takes more than a few seconds belongs on a queue: see [references/queued-work.md](references/queued-work.md).

## 5. The agent class

It builds the server for one request: the card, the store scoped to this agent and this caller, the handler and the logger.

```php
<?php

namespace App\A2A;

use NeuronCore\A2A\Model\AgentCard\AgentCapabilities;
use NeuronCore\A2A\Model\AgentCard\AgentCard;
use NeuronCore\A2A\Model\AgentCard\AgentInterface;
use NeuronCore\A2A\Model\AgentCard\AgentSkill;
use NeuronCore\A2A\Server\A2AServer;
use Psr\Log\LoggerInterface;

class SupportAgent
{
    public function __construct(
        protected SupportMessageHandler $handler,
        protected LoggerInterface $logger,
    ) {}

    public function server(): A2AServer
    {
        return new A2AServer(
            $this->card(),
            new DatabaseTaskRepository(['agent' => 'support', 'owner' => (string) (auth()->id() ?? 'guest')]),
            $this->handler,
            $this->logger,
        );
    }

    /**
     * How other agents discover this one: what it does, and the URL that answers it.
     */
    protected function card(): AgentCard
    {
        return new AgentCard(
            name: 'Support Agent',
            description: 'Answers questions about our products.',
            supportedInterfaces: [new AgentInterface(route('a2a.support'))],
            version: '1.0.0',
            capabilities: new AgentCapabilities(streaming: true),
            defaultInputModes: ['text/plain'],
            defaultOutputModes: ['text/plain'],
            skills: [
                new AgentSkill(
                    id: 'product-questions',
                    name: 'Product questions',
                    description: 'Answers questions about features, plans and limits.',
                    tags: ['support'],
                    examples: ['Does the Pro plan include SSO?'],
                ),
            ],
        );
    }
}
```

`route()` builds the card's URL from the request's host and scheme, and clients may cache the card for an hour. In production, make sure the app sees its public URL: configure `$middleware->trustProxies(...)` behind a proxy or load balancer (otherwise the card says `http://`), and `$middleware->trustHosts()` so a forged `Host` header cannot end up in a card.

`A2AServer` takes a 5th argument, `pollTimeout` (seconds, default 300): see "Workers and streaming" below.

## 6. The routes

In `routes/api.php`:

```php
use App\A2A\SupportAgent;
use App\Http\Controllers\A2AController;

Route::get('a2a/support/.well-known/agent-card.json', A2AController::class)->defaults('agent', SupportAgent::class);
Route::post('a2a/support', A2AController::class)->defaults('agent', SupportAgent::class)->name('a2a.support');
```

With the `/api` prefix of `routes/api.php`, the agent answers at `https://your-app.test/api/a2a/support`, and its card is at `https://your-app.test/api/a2a/support/.well-known/agent-card.json`. Give clients the card's URL, or the agent's URL to clients that add `/.well-known/agent-card.json` themselves (the A2A SDKs and the A2A TCK do). Discovery by domain looks for `https://your-app.test/.well-known/agent-card.json`. To support it, register one agent's card at that path outside the `web` group, which would start a session and set cookies on a publicly cached card. In `bootstrap/app.php`:

```php
->withRouting(
    // ...the existing web, api, commands and health arguments...
    then: function () {
        Route::get('.well-known/agent-card.json', A2AController::class)->defaults('agent', SupportAgent::class);
    },
)
```

(with `use Illuminate\Support\Facades\Route;`, `use App\A2A\SupportAgent;` and `use App\Http\Controllers\A2AController;`).

A GET route also answers HEAD. Laravel answers other methods with 405, except OPTIONS (200 with an `Allow` header).

## 7. Check it

```bash
curl -s https://your-app.test/api/a2a/support/.well-known/agent-card.json

curl -s https://your-app.test/api/a2a/support \
  -H 'Content-Type: application/json' -H 'A2A-Version: 1.0' \
  -d '{"jsonrpc":"2.0","id":1,"method":"SendMessage","params":{"message":{"messageId":"m-1","role":"ROLE_USER","parts":[{"text":"Hello"}]}}}'
```

Feature tests, in `tests/Feature/SupportAgentTest.php` (with Pest, write the same calls in `test()` closures, and `expect($response->streamedContent())->toContain(...)`):

```php
<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupportAgentTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_card_is_public(): void
    {
        $this->getJson('/api/a2a/support/.well-known/agent-card.json')
            ->assertOk()
            ->assertJsonPath('name', 'Support Agent');
    }

    public function test_the_agent_completes_a_task(): void
    {
        $this->postJson('/api/a2a/support', $this->message('SendMessage'), ['A2A-Version' => '1.0'])
            ->assertOk()
            ->assertJsonPath('result.task.status.state', 'TASK_STATE_COMPLETED');
    }

    public function test_the_agent_streams_its_updates(): void
    {
        $response = $this->postJson('/api/a2a/support', $this->message('SendStreamingMessage'), ['A2A-Version' => '1.0']);

        $this->assertStringContainsString('TASK_STATE_COMPLETED', $response->streamedContent());
    }

    protected function message(string $method): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => ['message' => ['messageId' => 'm-1', 'role' => 'ROLE_USER', 'parts' => [['text' => 'Hello']]]],
        ];
    }
}
```

If the app uses Laravel Pint, run `vendor/bin/pint` on the new files.

## Authentication

With Sanctum tokens (installed by `php artisan install:api`):

1. Add the `Laravel\Sanctum\HasApiTokens` trait to `App\Models\User`. A client gets a token from `$user->createToken('a2a')->plainTextToken` and sends it as `Authorization: Bearer <token>`.
2. Protect the POST route only:

    ```php
    Route::post('a2a/support', A2AController::class)
        ->defaults('agent', SupportAgent::class)
        ->middleware('auth:sanctum')
        ->name('a2a.support');
    ```

3. Answer clients without a valid token with HTTP 401 and a `WWW-Authenticate` header. A2A clients send `Accept: */*` or `Accept: text/event-stream`, not `application/json`, so Laravel would redirect them to a `login` route: a 500 error when the app has none. In `bootstrap/app.php`, import `Illuminate\Http\Request` and `Illuminate\Auth\AuthenticationException` if they are not imported yet, and add these two calls, keeping what is already there:

    ```php
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn (Request $request) => $request->routeIs('a2a.*') ? null : route('login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(fn (AuthenticationException $exception, Request $request) => $request->routeIs('a2a.*')
            ? response()->json(['message' => $exception->getMessage()], 401, ['WWW-Authenticate' => 'Bearer'])
            : null);
    })
    ```

    Both match the agents' POST routes by their `a2a.` name, so they also work for routes in `routes/web.php`. If the app already calls `redirectGuestsTo()`, merge the two instead of adding a second call (the last one wins): return `null` for `a2a.*` routes and keep the app's own target for the others.

4. Tell clients how to authenticate, in `SupportAgent::card()`:

    ```php
    securitySchemes: ['bearer' => ['httpAuthSecurityScheme' => ['scheme' => 'Bearer']]],
    securityRequirements: [['schemes' => ['bearer' => ['list' => []]]]],
    ```

5. In the feature tests that send messages, call `Sanctum::actingAs(User::factory()->create());` first (`Laravel\Sanctum\Sanctum`, `App\Models\User`). Add these tests:

    ```php
    public function test_a_client_without_a_token_gets_401(): void
    {
        $this->post('/api/a2a/support', [], ['A2A-Version' => '1.0', 'Accept' => 'text/event-stream'])
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer');
    }

    public function test_a_caller_cannot_read_the_tasks_of_another(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $taskId = $this->postJson('/api/a2a/support', $this->message('SendMessage'), ['A2A-Version' => '1.0'])
            ->json('result.task.id');

        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/a2a/support', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'GetTask',
            'params' => ['id' => $taskId],
        ], ['A2A-Version' => '1.0'])->assertJsonPath('error.code', -32001);
    }
    ```

`auth()->id()` in `SupportAgent::server()` then scopes the store to the caller.

## Workers and streaming

- A blocking `SendMessage`, and every stream (`SendStreamingMessage`, `SubscribeToTask`), holds one PHP worker until the work ends. Size PHP-FPM's `pm.max_children` for the open streams you expect.
- When the handler hands the work to a queue and ends in `WORKING`, the server watches the store until the task finishes, for about `pollTimeout` seconds. Then a blocking `SendMessage` answers with the task as it is, and a stream just ends. The client can call `GetTask` or `SubscribeToTask` later.
- A blocking `SendMessage` sends nothing while it waits, and proxies cut silent connections (nginx after 60 s by default): keep `pollTimeout` well below the proxy's read timeout (the store is read up to 2 seconds apart, so a wait can end up to 2 seconds after `pollTimeout`), or raise that timeout. A lower `pollTimeout` also ends streams sooner. For long work, clients should prefer `SendStreamingMessage`, or poll with `GetTask`.
- A `SendMessage` with `"configuration": {"returnImmediately": true}` in its `params` does not wait for queued work: it answers with the `WORKING` task as soon as the handler ends, and frees the worker. A synchronous handler still runs to its end first.
- While the server waits for queued work, streams send a keep-alive line at least every 2 seconds, so proxies keep them open. A handler that works synchronously sends nothing between two yields: yield progress updates, or move long calls to a queue.
- When a client leaves, a synchronous handler still runs to its end, so its work is saved, and holds the worker meanwhile. A stream stops waiting for queued work within a few seconds. A blocking `SendMessage` cannot tell that its client left, because it writes nothing until it answers: it keeps waiting until the task finishes or `pollTimeout` ends.
- Streamed responses carry `X-Accel-Buffering: no`, so nginx does not buffer them. Other proxies or CDNs in front of the app must not buffer `text/event-stream`.
- Locally, `php artisan serve` handles one request at a time: a client that sends a message while a stream is open waits. Start it with more workers: `PHP_CLI_SERVER_WORKERS=4 php artisan serve --no-reload` (not on Windows; use Herd, Sail or PHP-FPM there).
