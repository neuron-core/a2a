---
name: a2a-symfony-server
description: Serves an AI agent from a Symfony application over the A2A protocol (version 1.0, JSON-RPC binding) with the neuron-core/a2a package. Covers the routes, the controller that bridges Symfony requests and responses, the agent card, the message handler, a Doctrine task store scoped to the agent and the caller, token authentication, queued work with Messenger for long tasks, and functional tests. Use when adding, changing or debugging an A2A agent endpoint in a Symfony app.
---

# A2A server in Symfony

`neuron-core/a2a` (version 2) implements the protocol: the JSON-RPC methods, the task rules, streaming over SSE and the version check. It contains no Symfony code. This skill adds the few files that connect it to a Symfony 7.4 or 8.x app:

| File | What it does | How many |
|---|---|---|
| `src/Controller/A2AController.php` | Turns a Symfony request into the package's `HttpRequest`, and its `HttpResponse` back into a Symfony response. Its routes say which agent answers. | One per app, three routes per agent |
| `src/A2A/Agent.php` | Marks the classes the controller can serve. | One per app |
| `src/A2A/DatabaseTaskRepository.php` and `src/Entity/A2ATask.php` | Stores the tasks of every agent. A caller only sees its own tasks, of the agent it calls. | One per app |
| `src/A2A/SupportMessageHandler.php` | The agent's work: reads the message and yields task updates. | One per agent |
| `src/A2A/SupportAgent.php` | Builds the agent's server from its card, its handler and the store. | One per agent |

The examples use an agent called "Support". For another agent, rename the classes (`SupportAgent`, `SupportMessageHandler`), the route paths and names (`/a2a/support`, `a2a_support`, `a2a_support_slash`, `a2a_support_card`, and the route name that `card()` passes to `generate()`), the store's `'agent' => 'support'` and the card's texts. Keep every agent under `/a2a/`: the Authentication section protects that prefix. Apart from the route name, leave the card's `supportedInterfaces` argument as it is.

## Rules to keep

- **A2A 1.0 only.** Every JSON-RPC request needs the header `A2A-Version: 1.0`; without it the client gets error -32009. Platforms that still call agents over A2A 0.3 cannot use this server.
- **Every JSON-RPC answer is HTTP 200**, errors included. Don't add listeners that rewrite response bodies.
- **The card stays public.** Authentication applies to the POST routes only.
- **Tasks are scoped to the agent and the caller** (A2A spec, section 13.1). The store records both for every task, and only finds and lists the tasks that match them. An agent without authentication has one caller, `guest`: all its clients see each other's tasks. An agent whose tasks are private needs the "Authentication" section.
- **Build the server for each request**, as `SupportAgent::server()` does. Symfony services are shared, and under FrankenPHP's worker mode they outlive the request: never keep the server or the store in a property. The store holds the caller's identity.

## 1. Install the package

```bash
composer require neuron-core/a2a:^2.0 symfony/uid
```

`symfony/uid` generates the ids of tasks, artifacts and messages.

## 2. The controller

The controller finds agents through a small interface, `src/A2A/Agent.php`:

```php
<?php

namespace App\A2A;

use NeuronCore\A2A\Server\A2AServer;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag]
interface Agent
{
    public function server(): A2AServer;
}
```

One controller serves every agent. Each agent adds three routes to `__invoke()`: the card (GET), and the endpoint (POST) with and without a trailing slash. The route's `agent` default tells the controller which agent class answers.

```php
<?php

namespace App\Controller;

use App\A2A\Agent;
use App\A2A\SupportAgent;
use NeuronCore\A2A\Http\A2AHttpHandler;
use NeuronCore\A2A\Http\HttpRequest;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

class A2AController
{
    public function __construct(
        #[AutowireLocator(Agent::class)]
        protected ContainerInterface $agents,
    ) {}

    /**
     * @param  class-string<Agent>  $agent  Set by the route: the agent that answers.
     */
    #[Route('/a2a/support/.well-known/agent-card.json', name: 'a2a_support_card', methods: ['GET'], defaults: ['agent' => SupportAgent::class])]
    #[Route('/a2a/support', name: 'a2a_support', methods: ['POST'], defaults: ['agent' => SupportAgent::class])]
    #[Route('/a2a/support/', name: 'a2a_support_slash', methods: ['POST'], defaults: ['agent' => SupportAgent::class])]
    public function __invoke(Request $request, string $agent): Response
    {
        $response = (new A2AHttpHandler($this->agents->get($agent)->server()))->handle(new HttpRequest(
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
                Response::closeOutputBuffers(0, true);
            }

            foreach ($response->body as $chunk) {
                echo $chunk;
                flush();
            }
        }, $response->status, $response->headers);
    }
}
```

The default `config/routes.yaml` loads the routes of every controller in `src/Controller/`. If the app's routing does not, import this controller's attributes there.

## 3. The task store

Follow [references/task-store.md](references/task-store.md): it adds `App\A2A\DatabaseTaskRepository`, the `a2a_tasks` table and its migration.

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

        $question = implode("\n", array_map(
            fn (PartInterface $part): string => $part instanceof TextPart ? $part->text : '',
            $context->message->parts,
        ));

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

use Doctrine\DBAL\Connection;
use NeuronCore\A2A\Model\AgentCard\AgentCapabilities;
use NeuronCore\A2A\Model\AgentCard\AgentCard;
use NeuronCore\A2A\Model\AgentCard\AgentInterface;
use NeuronCore\A2A\Model\AgentCard\AgentSkill;
use NeuronCore\A2A\Server\A2AServer;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class SupportAgent implements Agent
{
    public function __construct(
        protected SupportMessageHandler $handler,
        protected Connection $connection,
        protected UrlGeneratorInterface $urls,
        protected LoggerInterface $logger,
    ) {}

    public function server(): A2AServer
    {
        return new A2AServer(
            $this->card(),
            new DatabaseTaskRepository($this->connection, ['agent' => 'support', 'owner' => 'guest']),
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
            supportedInterfaces: [new AgentInterface($this->urls->generate('a2a_support', [], UrlGeneratorInterface::ABSOLUTE_URL))],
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

The card's URL comes from the request's host and scheme, and clients may cache the card for an hour. In production, make sure the app sees its public URL: behind a proxy or load balancer, set `SYMFONY_TRUSTED_PROXIES` (e.g. `127.0.0.1,REMOTE_ADDR` or `private_ranges`), otherwise the card says `http://`; and set `SYMFONY_TRUSTED_HOSTS` (e.g. `'^agents\.example\.com$'`) so a forged `Host` header cannot end up in a card. The `framework.trusted_proxies` and `framework.trusted_hosts` options do the same.

`A2AServer` takes a 5th argument, `pollTimeout` (seconds, default 300): see "Workers and streaming" below.

The handler's errors are logged through `LoggerInterface`. Without `symfony/monolog-bundle` they go to the PHP error log (the terminal of `php -S`, PHP-FPM's log, the container's output). With it, they go where its recipe says: `var/log/<env>.log` in dev and test, `php://stderr` in prod.

## 6. The routes

The routes in `A2AController` answer at `https://your-app.test/a2a/support`, and the card is at `https://your-app.test/a2a/support/.well-known/agent-card.json`. Some clients, the A2A TCK among them, post to the agent's URL with a trailing slash, `/a2a/support/`: Symfony routes only match the exact path, hence the `a2a_support_slash` route. Give clients the card's URL, or the agent's URL to clients that add `/.well-known/agent-card.json` themselves (the A2A SDKs and the A2A TCK do). Check them with `php bin/console debug:router`.

Discovery by domain looks for `https://your-app.test/.well-known/agent-card.json`. To support it, add one more route, for one agent:

```php
#[Route('/.well-known/agent-card.json', name: 'a2a_card', methods: ['GET'], defaults: ['agent' => SupportAgent::class])]
```

A GET route also answers HEAD. Symfony answers other methods, OPTIONS included, with 405.

## 7. Check it

Locally, start the server with several workers: a client that sends a message while a stream is open would wait otherwise. Use `symfony server:start` with PHP-FPM installed, or:

```bash
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8000 -t public public/index.php
```

`public/index.php` at the end is needed: without it, PHP before 8.4 answers 404 for the card's path. `PHP_CLI_SERVER_WORKERS` does not work on Windows.

```bash
curl -s http://127.0.0.1:8000/a2a/support/.well-known/agent-card.json

curl -s http://127.0.0.1:8000/a2a/support \
  -H 'Content-Type: application/json' -H 'A2A-Version: 1.0' \
  -d '{"jsonrpc":"2.0","id":1,"method":"SendMessage","params":{"message":{"messageId":"m-1","role":"ROLE_USER","parts":[{"text":"Hello"}]}}}'
```

Functional tests, in `tests/Controller/SupportAgentTest.php` (`composer require --dev symfony/test-pack` if the app has no tests yet; the test database needs the `a2a_tasks` table, see [references/task-store.md](references/task-store.md)):

```php
<?php

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class SupportAgentTest extends WebTestCase
{
    public function test_the_card_is_public(): void
    {
        $client = static::createClient();
        $client->request('GET', '/a2a/support/.well-known/agent-card.json');

        self::assertResponseIsSuccessful();
        $this->assertSame('Support Agent', json_decode($client->getResponse()->getContent(), true)['name']);
    }

    public function test_the_agent_completes_a_task(): void
    {
        $client = static::createClient();
        $client->jsonRequest('POST', '/a2a/support', $this->message('SendMessage'), ['HTTP_A2A_VERSION' => '1.0']);

        self::assertResponseIsSuccessful();
        $this->assertSame('TASK_STATE_COMPLETED', json_decode($client->getResponse()->getContent(), true)['result']['task']['status']['state']);
    }

    public function test_the_agent_streams_its_updates(): void
    {
        $client = static::createClient();
        $client->jsonRequest('POST', '/a2a/support', $this->message('SendStreamingMessage'), ['HTTP_A2A_VERSION' => '1.0']);

        self::assertResponseIsSuccessful();
        // A stream's body is only readable from the internal response.
        $this->assertStringContainsString('TASK_STATE_COMPLETED', $client->getInternalResponse()->getContent());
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

Run them with `php bin/phpunit tests/Controller/SupportAgentTest.php` (or `vendor/bin/phpunit`).

## Authentication

Each client gets a token, kept in the environment, and sends it as `Authorization: Bearer <token>`. The client's name becomes the caller, so each client only sees its own tasks. This needs no database table and no `User` entity: A2A callers are usually other agents.

1. Install the security bundle, if the app does not have it: `composer require symfony/security-bundle`.

2. Check tokens in `src/Security/A2AClientTokenHandler.php`:

    ```php
    <?php

    namespace App\Security;

    use Symfony\Component\DependencyInjection\Attribute\Autowire;
    use Symfony\Component\Security\Core\Exception\BadCredentialsException;
    use Symfony\Component\Security\Core\User\InMemoryUser;
    use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
    use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

    class A2AClientTokenHandler implements AccessTokenHandlerInterface
    {
        /**
         * @param  array<string, string>  $clients  The token of each client, by client name: the name is the caller.
         */
        public function __construct(
            #[Autowire(env: 'json:A2A_CLIENTS')]
            protected array $clients,
        ) {}

        public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
        {
            foreach ($this->clients as $client => $token) {
                if (hash_equals($token, $accessToken)) {
                    return new UserBadge($client, fn (string $identifier): InMemoryUser => new InMemoryUser($identifier, null));
                }
            }

            throw new BadCredentialsException('Invalid credentials.');
        }
    }
    ```

3. List the clients. In `.env`, an empty list: `A2A_CLIENTS='{}'`. On each server, the real list, in `.env.local` or as a real environment variable: `A2A_CLIENTS='{"billing-agent":"<token>","crm":"<token>"}'`. Make each token with `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`. Symfony only reads tokens made of letters, digits and `-._~+/`, and only with the scheme spelled `Bearer`. A client that sends `bearer <token>` gets 401, as if it sent no token. Never name a client `guest`. Every environment must define `A2A_CLIENTS`, or every A2A route, the card included, answers 500. With Symfony's secrets vault, delete the `.env` line: a value in `.env` hides the vault's.

4. In `config/packages/security.yaml`, add a stateless firewall for the A2A routes before `main` (the first firewall that matches wins), and an `access_control` rule before the app's own rules (the first rule that matches wins):

    ```yaml
    security:
        firewalls:
            # dev: ...
            a2a:
                pattern: ^/a2a/
                stateless: true
                access_token:
                    token_handler: App\Security\A2AClientTokenHandler
            # main: ...

        access_control:
            - { path: ^/a2a/, methods: [POST], roles: IS_AUTHENTICATED }
            # ...the app's own rules
    ```

    - Use `IS_AUTHENTICATED`, not `ROLE_USER`: the clients have no roles.
    - With the domain-level card of section 6, use `pattern: ^/(a2a/|\.well-known/agent-card\.json$)`. A card outside this firewall loses its public cache headers.
    - If the app defines several user providers, add `provider:` with one of them to the `a2a` firewall, or the container does not compile.
    - If a later rule requires a role for every path (e.g. `{ path: ^/, roles: ROLE_USER }`), add `{ path: ^/a2a/, roles: PUBLIC_ACCESS }` right after the POST rule (with the domain-level card, `path: ^/(a2a/|\.well-known/agent-card\.json$)`), so the cards stay public.
    - The cards stay public for requests without a token. A request with a wrong token gets 401 on the card too: the firewall checks every token it sees.

5. Answer clients without a token with HTTP 401 and `WWW-Authenticate: Bearer`. Symfony 8.2 and later already do. On older versions (check with `composer show symfony/security-bundle`) they get an HTML error page without that header: add `src/Security/BearerEntryPoint.php`,

    ```php
    <?php

    namespace App\Security;

    use Symfony\Component\HttpFoundation\Request;
    use Symfony\Component\HttpFoundation\Response;
    use Symfony\Component\Security\Core\Exception\AuthenticationException;
    use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

    class BearerEntryPoint implements AuthenticationEntryPointInterface
    {
        public function start(Request $request, ?AuthenticationException $authException = null): Response
        {
            return new Response('', Response::HTTP_UNAUTHORIZED, ['WWW-Authenticate' => 'Bearer']);
        }
    }
    ```

    and `entry_point: App\Security\BearerEntryPoint` to the `a2a` firewall. A wrong token gets 401 with `WWW-Authenticate: Bearer error="invalid_token"` on every version.

6. Scope the store to the caller, in `SupportAgent`: add `protected Security $security` to the constructor (`Symfony\Bundle\SecurityBundle\Security`), and build the store with

    ```php
    new DatabaseTaskRepository($this->connection, ['agent' => 'support', 'owner' => $this->security->getUser()?->getUserIdentifier() ?? 'guest']),
    ```

7. Tell clients how to authenticate, in `SupportAgent::card()`:

    ```php
    securitySchemes: ['bearer' => ['httpAuthSecurityScheme' => ['scheme' => 'Bearer']]],
    securityRequirements: [['schemes' => ['bearer' => ['list' => []]]]],
    ```

8. Give the tests two clients, in `.env.test`: `A2A_CLIENTS='{"client-a":"token-a","client-b":"token-b"}'`. In the tests that send messages, call `$client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer token-a');` after `createClient()`. Add these tests:

    ```php
        public function test_a_client_without_a_token_gets_401(): void
        {
            $client = static::createClient();
            $client->request('POST', '/a2a/support', server: ['HTTP_A2A_VERSION' => '1.0', 'HTTP_ACCEPT' => 'text/event-stream'], content: '{}');

            self::assertResponseStatusCodeSame(401);
            self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
        }

        public function test_a_caller_cannot_read_the_tasks_of_another(): void
        {
            $client = static::createClient();
            $client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer token-a');
            $client->jsonRequest('POST', '/a2a/support', $this->message('SendMessage'), ['HTTP_A2A_VERSION' => '1.0']);
            $taskId = json_decode($client->getResponse()->getContent(), true)['result']['task']['id'];

            $client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer token-b');
            $client->jsonRequest('POST', '/a2a/support', [
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'GetTask',
                'params' => ['id' => $taskId],
            ], ['HTTP_A2A_VERSION' => '1.0']);

            $this->assertSame(-32001, json_decode($client->getResponse()->getContent(), true)['error']['code']);
        }
    ```

    Send tokens, not `loginUser()`: these clients are in no user provider, so it cannot log them in. To check by hand, add `-H 'Authorization: Bearer <token>'` to the POST of section 7.

An app whose callers are its own users, with a Doctrine `User` entity, can check tokens it stores per user instead: write a token handler that finds the user, and build the store with `'owner' => ($user = $this->security->getUser()) instanceof User ? (string) $user->getId() : 'guest'` (`App\Entity\User`). An email can change, an id cannot.

## Workers and streaming

- A blocking `SendMessage`, and every stream (`SendStreamingMessage`, `SubscribeToTask`), holds one PHP worker until the work ends. Size PHP-FPM's `pm.max_children` (or FrankenPHP's worker count) for the open streams you expect.
- When the handler hands the work to a queue and ends in `WORKING`, the server watches the store until the task finishes, for about `pollTimeout` seconds. Then a blocking `SendMessage` answers with the task as it is, and a stream just ends. The client can call `GetTask` or `SubscribeToTask` later.
- A blocking `SendMessage` sends nothing while it waits, and proxies cut silent connections (nginx after 60 s by default): keep `pollTimeout` well below the proxy's read timeout (the store is read up to 2 seconds apart, so a wait can end up to 2 seconds after `pollTimeout`), or raise that timeout. A lower `pollTimeout` also ends streams sooner. For long work, clients should prefer `SendStreamingMessage`, or poll with `GetTask`.
- A `SendMessage` with `"configuration": {"returnImmediately": true}` in its `params` does not wait for queued work: it answers with the `WORKING` task as soon as the handler ends, and frees the worker. A synchronous handler still runs to its end first.
- While the server waits for queued work, streams send a keep-alive line at least every 2 seconds, so proxies keep them open. A handler that works synchronously sends nothing between two yields: yield progress updates, or move long calls to a queue.
- When a client leaves, a synchronous handler still runs to its end, so its work is saved, and holds the worker meanwhile. A stream stops waiting for queued work within a few seconds. A blocking `SendMessage` cannot tell that its client left, because it writes nothing until it answers: it keeps waiting until the task finishes or `pollTimeout` ends.
- Streamed responses carry `X-Accel-Buffering: no`, so nginx does not buffer them. Other proxies or CDNs in front of the app must not buffer `text/event-stream`.
