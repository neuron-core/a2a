<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Exception;

class ExtensionSupportRequiredException extends A2AException
{
    protected const CODE = -32008;
    protected const MESSAGE = 'Extension support required';
    protected const REASON = 'EXTENSION_SUPPORT_REQUIRED';
}
