<?php

declare(strict_types=1);

namespace NeuronCore\A2A\Tests\Model\AgentCard;

use NeuronCore\A2A\Model\AgentCard\AgentCapabilities;
use NeuronCore\A2A\Model\AgentCard\AgentCard;
use NeuronCore\A2A\Model\AgentCard\AgentCardSignature;
use NeuronCore\A2A\Model\AgentCard\AgentExtension;
use NeuronCore\A2A\Model\AgentCard\AgentInterface;
use NeuronCore\A2A\Model\AgentCard\AgentProvider;
use NeuronCore\A2A\Model\AgentCard\AgentSkill;
use NeuronCore\A2A\Support\Json;
use NeuronCore\A2A\Tests\Support\AssertsWireJson;
use PHPUnit\Framework\TestCase;

class AgentCardTest extends TestCase
{
    use AssertsWireJson;

    public function test_always_emits_the_required_fields(): void
    {
        $card = new AgentCard(
            name: 'Agent',
            description: 'Does things',
            supportedInterfaces: [new AgentInterface('https://agent.example.com/a2a')],
            version: '1.0.0',
            capabilities: new AgentCapabilities(),
            defaultInputModes: [],
            defaultOutputModes: [],
            skills: [],
        );

        $this->assertWireJson('{
            "name": "Agent",
            "description": "Does things",
            "supportedInterfaces": [{"url": "https://agent.example.com/a2a", "protocolBinding": "JSONRPC", "protocolVersion": "1.0"}],
            "version": "1.0.0",
            "capabilities": {"streaming": false, "pushNotifications": false, "extendedAgentCard": false},
            "defaultInputModes": [],
            "defaultOutputModes": [],
            "skills": []
        }', $card->toArray());
    }

    public function test_emits_the_optional_fields_when_set(): void
    {
        $card = new AgentCard(
            name: 'Agent',
            description: 'Does things',
            supportedInterfaces: [new AgentInterface('https://agent.example.com/a2a')],
            version: '1.0.0',
            capabilities: new AgentCapabilities(streaming: true, extensions: [new AgentExtension('https://example.com/ext')]),
            defaultInputModes: ['text/plain'],
            defaultOutputModes: ['text/plain', 'application/json'],
            skills: [new AgentSkill('echo', 'Echo', 'Repeats the input', ['utility'])],
            provider: new AgentProvider('Example Inc.', 'https://example.com'),
            documentationUrl: 'https://example.com/docs',
            securitySchemes: ['bearer' => ['httpAuthSecurityScheme' => ['scheme' => 'Bearer']]],
            securityRequirements: [['schemes' => ['bearer' => ['list' => []]]]],
            signatures: [new AgentCardSignature('eyJhbGciOiJFUzI1NiJ9', 'c2lnbmF0dXJl')],
            iconUrl: 'https://example.com/icon.png',
        );

        $this->assertWireJson('{
            "name": "Agent",
            "description": "Does things",
            "supportedInterfaces": [{"url": "https://agent.example.com/a2a", "protocolBinding": "JSONRPC", "protocolVersion": "1.0"}],
            "version": "1.0.0",
            "capabilities": {
                "streaming": true,
                "pushNotifications": false,
                "extendedAgentCard": false,
                "extensions": [{"uri": "https://example.com/ext"}]
            },
            "defaultInputModes": ["text/plain"],
            "defaultOutputModes": ["text/plain", "application/json"],
            "skills": [{"id": "echo", "name": "Echo", "description": "Repeats the input", "tags": ["utility"]}],
            "provider": {"organization": "Example Inc.", "url": "https://example.com"},
            "documentationUrl": "https://example.com/docs",
            "securitySchemes": {"bearer": {"httpAuthSecurityScheme": {"scheme": "Bearer"}}},
            "securityRequirements": [{"schemes": {"bearer": {"list": []}}}],
            "signatures": [{"protected": "eyJhbGciOiJFUzI1NiJ9", "signature": "c2lnbmF0dXJl"}],
            "iconUrl": "https://example.com/icon.png"
        }', $card->toArray());
    }

    /**
     * @dataProvider cards
     */
    public function test_round_trips_through_its_array_form(AgentCard $card): void
    {
        $this->assertSame(\serialize($card), \serialize(AgentCard::fromArray($card->toArray())));
    }

    /**
     * @return array<string, array{AgentCard}>
     */
    public static function cards(): array
    {
        return [
            'minimal' => [new AgentCard(
                name: 'Agent',
                description: 'Does things',
                supportedInterfaces: [new AgentInterface('https://agent.example.com/a2a')],
                version: '1.0.0',
                capabilities: new AgentCapabilities(),
                defaultInputModes: [],
                defaultOutputModes: [],
                skills: [],
            )],
            'full' => [new AgentCard(
                name: 'Agent',
                description: 'Does things',
                supportedInterfaces: [
                    new AgentInterface('https://agent.example.com/a2a', tenant: 'acme'),
                    new AgentInterface('https://agent.example.com/rest', 'HTTP+JSON'),
                ],
                version: '1.0.0',
                capabilities: new AgentCapabilities(true, true, true, [new AgentExtension('https://example.com/ext', 'Tracing', true, ['level' => 'debug'])]),
                defaultInputModes: ['text/plain'],
                defaultOutputModes: ['text/plain', 'application/json'],
                skills: [new AgentSkill('echo', 'Echo', 'Repeats the input', ['utility'], ['say hi'], ['text/plain'], ['text/plain'])],
                provider: new AgentProvider('Example Inc.', 'https://example.com'),
                documentationUrl: 'https://example.com/docs',
                securitySchemes: ['bearer' => ['httpAuthSecurityScheme' => ['scheme' => 'Bearer']]],
                securityRequirements: [['schemes' => ['bearer' => ['list' => []]]]],
                signatures: [new AgentCardSignature('eyJhbGciOiJFUzI1NiJ9', 'c2lnbmF0dXJl', ['kid' => 'key-1'])],
                iconUrl: 'https://example.com/icon.png',
            )],
        ];
    }

    public function test_reads_a_card_as_protobuf_writes_it_with_every_default_left_out_and_unknown_fields_ignored(): void
    {
        $card = AgentCard::fromArray(Json::decode('{
            "name": "Agent",
            "supportedInterfaces": [{"url": "https://agent.example.com/a2a", "protocolBinding": "JSONRPC", "protocolVersion": "1.0"}],
            "version": "1.0.0",
            "capabilities": {},
            "skills": [{"id": "echo", "name": "Echo"}],
            "provider": {},
            "addedInALaterVersion": {"ignored": true}
        }'));

        $this->assertEquals(new AgentCard(
            name: 'Agent',
            description: '',
            supportedInterfaces: [new AgentInterface('https://agent.example.com/a2a')],
            version: '1.0.0',
            capabilities: new AgentCapabilities(),
            defaultInputModes: [],
            defaultOutputModes: [],
            skills: [new AgentSkill('echo', 'Echo', '', [])],
        ), $card);
    }

    public function test_writes_back_the_empty_objects_protobuf_writes_for_empty_security_schemes_requirements_and_signature_headers(): void
    {
        $json = '{
            "name": "Agent",
            "description": "Does things",
            "supportedInterfaces": [{"url": "https://agent.example.com/a2a", "protocolBinding": "JSONRPC", "protocolVersion": "1.0"}],
            "version": "1.0.0",
            "capabilities": {"streaming": false, "pushNotifications": false, "extendedAgentCard": false},
            "defaultInputModes": [],
            "defaultOutputModes": [],
            "skills": [{"id": "echo", "name": "Echo", "description": "Repeats the input", "tags": [], "securityRequirements": [{}]}],
            "securitySchemes": {"bearer": {"httpAuthSecurityScheme": {"scheme": "Bearer"}}, "none": {}},
            "securityRequirements": [{"schemes": {"bearer": {"list": ["read"]}}}, {}],
            "signatures": [{"protected": "eyJhbGciOiJFUzI1NiJ9", "signature": "c2lnbmF0dXJl", "header": {}}]
        }';

        $this->assertWireJson($json, AgentCard::fromArray(Json::decode($json))->toArray());
    }

    public function test_reads_a_null_security_scheme_as_an_empty_one(): void
    {
        $card = AgentCard::fromArray(Json::decode('{"securitySchemes": {"none": null}}'));

        $this->assertWireJson('{"none": {}}', $card->toArray()['securitySchemes']);
    }

    /**
     * @dataProvider invalidCards
     */
    public function test_refuses_fields_of_the_wrong_json_type(string $json): void
    {
        $this->expectException(\InvalidArgumentException::class);

        AgentCard::fromArray(Json::decode($json));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidCards(): array
    {
        return [
            'name not a string' => ['{"name": 5}'],
            'interfaces not a list' => ['{"supportedInterfaces": {"url": "https://agent.example.com"}}'],
            'interface without url' => ['{"supportedInterfaces": [{"protocolBinding": "JSONRPC"}]}'],
            'capabilities not an object' => ['{"capabilities": true}'],
            'streaming not a boolean' => ['{"capabilities": {"streaming": "yes"}}'],
            'extension params not an object' => ['{"capabilities": {"extensions": [{"uri": "u", "params": [1]}]}}'],
            'input modes not strings' => ['{"defaultInputModes": [1]}'],
            'skill without id' => ['{"skills": [{"name": "Echo"}]}'],
            'provider not an object' => ['{"provider": "Example Inc."}'],
            'security schemes not an object' => ['{"securitySchemes": ["bearer"]}'],
            'a security scheme not an object' => ['{"securitySchemes": {"bearer": "Bearer"}}'],
            'signature header not an object' => ['{"signatures": [{"protected": "p", "signature": "s", "header": "h"}]}'],
        ];
    }
}
