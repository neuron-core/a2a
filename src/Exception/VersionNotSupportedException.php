<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Exception;

class VersionNotSupportedException extends A2AException
{
    protected const CODE = -32009;
    protected const MESSAGE = 'Version not supported';
    protected const REASON = 'VERSION_NOT_SUPPORTED';
}
