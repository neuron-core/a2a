<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Exception;

class PushNotificationNotSupportedException extends A2AException
{
    protected const CODE = -32003;
    protected const MESSAGE = 'Push notifications are not supported';
    protected const REASON = 'PUSH_NOTIFICATION_NOT_SUPPORTED';
}
