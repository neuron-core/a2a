<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Enum;

use NeuronCore\A2A\Enum\Role;
use PHPUnit\Framework\TestCase;

class RoleTest extends TestCase
{
    public function test_values_are_the_proto_enum_names(): void
    {
        $this->assertSame(['ROLE_USER', 'ROLE_AGENT'], \array_column(Role::cases(), 'value'));
    }
}
