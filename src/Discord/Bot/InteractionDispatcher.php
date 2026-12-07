<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot;

use Nebrix\Core\Container;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Routes a verified interaction to its command or component handler.
 * Only interactions from the configured server are answered; a failing
 * handler gets a neutral answer (details go to the log only).
 */
final class InteractionDispatcher
{
    public function __construct(
        private readonly Container $container,
        private readonly BotContext $context,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function dispatch(Interaction $interaction): InteractionResponse
    {
        if ($interaction->type === Interaction::PING) {
            return InteractionResponse::pong();
        }
        if ($interaction->userId === '' || $this->context->guildId() === '' || $interaction->guildId !== $this->context->guildId()) {
            return InteractionResponse::message($this->context->t($interaction, 'This bot only works on our Discord server.'));
        }

        try {
            return match ($interaction->type) {
                Interaction::COMMAND => $this->command($interaction),
                Interaction::COMPONENT, Interaction::MODAL => $this->component($interaction),
                default => InteractionResponse::message($this->context->t($interaction, 'This action is not available.')),
            };
        } catch (Throwable $exception) {
            $this->logger->error('Discord interaction failed', [
                'type' => $interaction->type,
                'command' => $interaction->commandName(),
                'custom_id' => $interaction->customId(),
                'error' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);

            return InteractionResponse::message($this->context->t($interaction, 'Something went wrong. Please try again later.'));
        }
    }

    /**
     * Enabled command handlers by command name.
     *
     * @return array<string, CommandHandler>
     */
    public function commands(): array
    {
        $commands = [];
        foreach (BotHandlers::commands() as $class) {
            $handler = $this->container->get($class);
            if ($handler instanceof CommandHandler && $handler->enabled()) {
                $commands[(string) ($handler->definition()['name'] ?? '')] = $handler;
            }
        }
        unset($commands['']);

        return $commands;
    }

    private function command(Interaction $interaction): InteractionResponse
    {
        $handler = $this->commands()[$interaction->commandName()] ?? null;
        if ($handler === null) {
            return InteractionResponse::message($this->context->t($interaction, 'This command is not available.'));
        }

        return $handler->handle($interaction);
    }

    private function component(Interaction $interaction): InteractionResponse
    {
        $prefix = explode(':', $interaction->customId(), 2)[0];
        foreach (BotHandlers::components() as $class) {
            $handler = $this->container->get($class);
            if ($handler instanceof ComponentHandler && $handler->prefix() === $prefix) {
                return $handler->handle($interaction);
            }
        }

        return InteractionResponse::message($this->context->t($interaction, 'This action is not available.'));
    }
}
