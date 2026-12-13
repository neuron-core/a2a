<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Server\Stub;

use NeuronCore\A2A\Contract\MessageHandlerInterface;
use NeuronCore\A2A\Server\RequestContext;

class ScriptedHandler implements MessageHandlerInterface
{
    /**
     * @var list<RequestContext>
     */
    public array $contexts = [];

    /**
     * @param (\Closure(RequestContext): iterable<mixed>)|null $script What the handler yields; nothing when null.
     */
    public function __construct(
        protected ?\Closure $script = null,
    ) {
    }

    public function handle(RequestContext $context): iterable
    {
        $this->contexts[] = $context;

        return $this->script === null ? [] : ($this->script)($context);
    }
}
