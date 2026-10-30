<?php

namespace SoftminalB2B\Abilities;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A guided task (an MCP prompt): the merchant picks it in their AI client,
 * fills in a few blanks, and the client starts the conversation with the
 * steps this returns. It reads and changes nothing itself — the steps tell
 * the assistant which tools to use, so every gate, preview, PII rule and
 * audit row still applies.
 */
abstract class PromptAbility extends Ability
{
    /**
     * The instructions that open the conversation.
     *
     * @param array<string, mixed> $input The merchant's answers to the prompt's arguments.
     */
    abstract protected function steps(array $input): string;

    public function mcpType(): string
    {
        return 'prompt';
    }

    public function outputSchema(): array
    {
        return [
            'type'       => 'object',
            'properties' => [
                'messages' => ['type' => 'array', 'items' => ['type' => 'object']],
            ],
        ];
    }

    protected function execute(array $input)
    {
        return [
            'messages' => [[
                'role'    => 'user',
                'content' => ['type' => 'text', 'text' => $this->steps($input)],
            ]],
        ];
    }
}
