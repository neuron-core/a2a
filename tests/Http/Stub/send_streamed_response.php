<?php

declare(strict_types=1);

use NeuronCore\A2A\Http\HttpResponse;

require __DIR__ . '/../../../vendor/autoload.php';

\ob_start();
\ob_start();

$chunks = (function (): \Generator {
    yield "data: 1\n\n";
    yield 'open output buffers: ' . \ob_get_level() . "\n";
})();

(new HttpResponse(202, ['Content-Type' => 'text/event-stream'], $chunks))->send();

echo 'status: ' . \http_response_code();
