<?php

declare(strict_types=1);

namespace NotificationCompass\Console;

use Illuminate\Console\Command;
use NotificationCompass\Definitions\NotificationDefinition;
use NotificationCompass\Definitions\NotificationDefinitionRegistry;
use NotificationCompass\Resolution\UnknownNotificationBehavior;

final class ValidateNotificationConfiguration extends Command
{
    protected $signature = 'notificationcompass:validate';

    protected $description = 'Check registered notification definitions and delivery defaults';

    public function handle(NotificationDefinitionRegistry $registry): int
    {
        $errors = [];
        $unknown = config('notificationcompass.unknown_notifications');
        if (! is_string($unknown) || UnknownNotificationBehavior::tryFrom($unknown) === null) {
            $errors[] = 'unknown_notifications must be allow, deny or throw.';
        }

        if (! is_bool(config('notificationcompass.default'))) {
            $errors[] = 'default must be a boolean.';
        }

        foreach ((array) config('notificationcompass.channels') as $channel => $default) {
            if (! is_string($channel) || ! is_bool($default)) {
                $errors[] = "channels.{$channel} must map a channel name to a boolean.";
            }
        }

        foreach ((array) config('notificationcompass.definitions') as $key => $attributes) {
            if (! is_array($attributes)) {
                $errors[] = "[{$key}] Expected a definition array.";
                continue;
            }

            foreach (['mandatory', 'requires_context', 'opt_in', 'configurable'] as $option) {
                if (array_key_exists($option, $attributes) && ! is_bool($attributes[$option])) {
                    $errors[] = "[{$key}] {$option} must be a boolean.";
                }
            }
        }

        $classes = [];
        foreach ($registry->all() as $definition) {
            $class = $definition->notificationClass;
            if ($class !== null) {
                if (! class_exists($class) && ! interface_exists($class)) {
                    $errors[] = "[{$definition->key}] Notification class [{$class}] does not exist.";
                } else {
                    foreach ($classes as $registered => $key) {
                        if (is_a($class, $registered, true)) {
                            $errors[] = "[{$definition->key}] Class [{$class}] already matches [{$key}].";
                        }
                    }
                    $classes[$class] = $definition->key;
                }
            }

            foreach ($this->issues($definition) as $issue) {
                $errors[] = "[{$definition->key}] {$issue}";
            }
        }

        foreach ($errors as $error) {
            $this->error($error);
        }

        if ($errors !== []) {
            return self::FAILURE;
        }

        $this->info('Validated '.count($registry->all()).' notification definitions.');

        return self::SUCCESS;
    }

    private function issues(NotificationDefinition $definition): iterable
    {
        $channels = $definition->channels;
        if ($channels === [] || ! array_is_list($channels)) {
            yield 'channels must be a non-empty list.';
        }

        $seen = [];
        foreach ($channels as $channel) {
            if (! is_string($channel) || trim($channel) === '' || isset($seen[$channel])) {
                yield 'Channel names must be unique non-empty strings.';
                continue;
            }

            $seen[$channel] = true;
            $options = $definition->channelOptions[$channel] ?? [];
            if (! is_array($options)) {
                yield "Expected options for [{$channel}] to be an array.";
                continue;
            }

            foreach (['mandatory', 'opt_in', 'configurable', 'default'] as $option) {
                if (array_key_exists($option, $options) && ! is_bool($options[$option])) {
                    yield "channel_options.{$channel}.{$option} must be a boolean.";
                }
            }

            if ($definition->isOptInFor($channel) && ($definition->isMandatoryFor($channel)
                || ($definition->defaults[$channel] ?? $definition->channelDefault($channel)) === true)) {
                yield "Channel [{$channel}] enables delivery despite opt_in.";
            }
        }

        $references = [
            ...$definition->mandatoryChannels,
            ...array_keys($definition->channelOptions),
            ...array_keys($definition->channelMetadata),
        ];
        foreach ($references as $name) {
            if (! is_string($name) || ! $definition->hasChannel($name)) {
                yield 'Undeclared channel ['.(is_string($name) ? $name : '?').'].';
            }
        }

        foreach ([$definition->defaults, ...array_values($definition->contextDefaults)] as $index => $defaults) {
            if (! is_array($defaults)) {
                yield 'Expected a channel default map.';
                continue;
            }

            foreach ($defaults as $channel => $enabled) {
                if (! $definition->hasChannel((string) $channel) || ! is_bool($enabled)) {
                    yield "Invalid default for channel [{$channel}].";
                } elseif ($enabled && $index > 0 && $definition->isOptInFor((string) $channel)) {
                    yield "Context default enables [{$channel}] despite opt_in.";
                }
            }
        }
    }
}
