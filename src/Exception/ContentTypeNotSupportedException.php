<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Exception;

class ContentTypeNotSupportedException extends A2AException
{
    protected const CODE = -32005;
    protected const MESSAGE = 'Incompatible content types';
    protected const REASON = 'CONTENT_TYPE_NOT_SUPPORTED';
}
