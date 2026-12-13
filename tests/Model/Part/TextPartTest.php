<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Model\Part;

use NeuronCore\A2A\Model\Part\TextPart;
use PHPUnit\Framework\TestCase;

class TextPartTest extends TestCase
{
    public function test_only_the_text_is_emitted_by_default(): void
    {
        $this->assertSame(['text' => 'Hello World'], (new TextPart('Hello World'))->toArray());
    }

    public function test_emits_the_optional_fields_when_set(): void
    {
        $part = new TextPart('# Title', 'text/markdown', 'notes.md', ['lang' => 'en']);

        $this->assertSame(
            ['text' => '# Title', 'metadata' => ['lang' => 'en'], 'filename' => 'notes.md', 'mediaType' => 'text/markdown'],
            $part->toArray()
        );
    }
}
