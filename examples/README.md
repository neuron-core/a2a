# Example

`a2a.php` is the echo agent of the README's quick start, served by PHP's built-in server. From the repository root:

```bash
composer install
php -S 127.0.0.1:8000 examples/a2a.php
```

Read its card:

```bash
curl -s http://127.0.0.1:8000/.well-known/agent-card.json
```

Send it a message:

```bash
curl -s http://127.0.0.1:8000 -H 'Content-Type: application/json' -H 'A2A-Version: 1.0' \
  -d '{"jsonrpc":"2.0","id":1,"method":"SendMessage","params":{"message":{"messageId":"m-1","role":"ROLE_USER","parts":[{"text":"Hello"}]}}}'
```

Or receive the same updates as a stream:

```bash
curl -sN http://127.0.0.1:8000 -H 'Content-Type: application/json' -H 'A2A-Version: 1.0' \
  -d '{"jsonrpc":"2.0","id":1,"method":"SendStreamingMessage","params":{"message":{"messageId":"m-1","role":"ROLE_USER","parts":[{"text":"Hello"}]}}}'
```

The example keeps tasks in memory, so they are gone after each request. See "Storing tasks" in the README for a real store.
