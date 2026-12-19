<?php

declare(strict_types=1);

namespace NotificationCompass\Managers;

use NotificationCompass\Contracts\BulkNotificationPreferenceStore;
use NotificationCompass\Contracts\MutableNotificationPreferenceStore;
use NotificationCompass\Contracts\InspectableNotificationPreferenceStore;
use NotificationCompass\Contracts\NotificationContextAuthorizer;
use NotificationCompass\Definitions\NotificationDefinition;
use NotificationCompass\Definitions\NotificationDefinitionRegistry;
use NotificationCompass\Resolution\PreferenceResolver;
use NotificationCompass\Resolution\ResolvedPreference;
use NotificationCompass\ValueObjects\NotificationContext;
use NotificationCompass\ValueObjects\NotificationPreferenceInspection;
use InvalidArgumentException;
use LogicException;

final readonly class NotificationPreferenceManager
{
    public function __construct(
        private object $notifiable,
        private MutableNotificationPreferenceStore $store,
        private PreferenceResolver $resolver,
        private NotificationDefinitionRegistry $definitions,
        private ?NotificationContextAuthorizer $authorizer = null,
    ) {
    }

    public function enable(
        string $notificationKey,
        string $channel,
        ?NotificationContext $context = null,
    ): void {
        $this->assertContextAuthorized($context);
        $this->assertModifiable($notificationKey, $channel, $context);
        $this->store->set($this->notifiable, $notificationKey, $channel, true, $context);
    }

    public function for(
        string $notificationKey,
        ?NotificationContext $context = null,
    ): NotificationPreferenceSelection {
        $this->assertContextAuthorized($context);

        return new NotificationPreferenceSelection($this, $notificationKey, $context);
    }

    public function definition(string $notificationKey): NotificationDefinition
    {
        return $this->definitions->get($notificationKey);
    }

    public function definitions(): array
    {
        return $this->definitions->all();
    }

    public function explicitPreferences(?NotificationContext $context = null): array
    {
        $this->assertContextAuthorized($context);

        if (! $this->store instanceof InspectableNotificationPreferenceStore) {
            return [];
        }

        return $this->store->all($this->notifiable, $context);
    }

    public function update(array $changes, ?NotificationContext $context = null): void
    {
        $this->assertContextAuthorized($context);

        foreach ($changes as $key => $channels) {
            if (! is_array($channels) || $channels === []) {
                throw new InvalidArgumentException("Expected a non-empty channel map for [{$key}].");
            }

            foreach ($channels as $channel => $enabled) {
                if ($enabled !== null && ! is_bool($enabled)) {
                    throw new InvalidArgumentException("Expected true, false or null for [{$key}.{$channel}].");
                }

                $this->assertModifiable((string) $key, (string) $channel, $context);
            }
        }

        if ($changes === []) {
            return;
        }

        if ($this->store instanceof BulkNotificationPreferenceStore) {
            $this->store->update($this->notifiable, $changes, $context);

            return;
        }

        foreach ($changes as $key => $channels) {
            foreach ($channels as $channel => $enabled) {
                if ($enabled === null) {
                    $this->store->forget($this->notifiable, (string) $key, (string) $channel, $context);
                } else {
                    $this->store->set($this->notifiable, (string) $key, (string) $channel, $enabled, $context);
                }
            }
        }
    }

    public function effectivePreferences(?NotificationContext $context = null): array
    {
        $this->assertContextAuthorized($context);
        $preferences = [];
        $rows = $this->resolver->resolveAll($this->notifiable, $context, $this->store);

        foreach ($rows as [$definition, $channel, $resolved]) {
            $preferences[$definition->key][$channel] = $resolved;
        }

        return $preferences;
    }

    public function inspectPreferences(?NotificationContext $context = null): array
    {
        $this->assertContextAuthorized($context);
        $preferences = [];
        $rows = $this->resolver->resolveAll($this->notifiable, $context, $this->store);

        foreach ($rows as [$definition, $channel, $resolved]) {
            $preferences[$definition->key][$channel] = NotificationPreferenceInspection::fromResolved(
                $definition,
                $channel,
                $resolved,
            );
        }

        return $preferences;
    }

    public function toArray(?NotificationContext $context = null): array
    {
        $this->assertContextAuthorized($context);
        $preferences = [];
        $rows = $this->resolver->resolveAll($this->notifiable, $context, $this->store, includeExplicit: true);

        foreach ($rows as [$definition, $channel, $resolved, $explicit]) {
            $key = $definition->key;
            $inspection = NotificationPreferenceInspection::fromResolved($definition, $channel, $resolved);

            $preferences[$key] ??= (array) $definition->metadata;
            $preferences[$key]['channels'][$channel] = [
                ...(array) $definition->channelMetadata($channel),
                'enabled' => $resolved->enabled,
                'explicit' => $explicit,
                'source' => $resolved->source,
                'modifiable' => $inspection->modifiable,
                'mandatory' => $resolved->mandatory,
                'mode' => $resolved->mode?->value,
                'inherited' => $explicit === null,
            ];
        }

        return $preferences;
    }

    public function disable(
        string $notificationKey,
        string $channel,
        ?NotificationContext $context = null,
    ): void {
        $this->assertContextAuthorized($context);
        $this->assertModifiable($notificationKey, $channel, $context);
        $this->store->set($this->notifiable, $notificationKey, $channel, false, $context);
    }

    public function reset(
        string $notificationKey,
        string $channel,
        ?NotificationContext $context = null,
    ): void {
        $this->assertContextAuthorized($context);
        $this->assertModifiable($notificationKey, $channel, $context);
        $this->store->forget($this->notifiable, $notificationKey, $channel, $context);
    }

    public function explicit(
        string $notificationKey,
        string $channel,
        ?NotificationContext $context = null,
    ): ?bool {
        $this->assertContextAuthorized($context);
        $this->assertSupported($notificationKey, $channel, $context);

        return $this->store->get($this->notifiable, $notificationKey, $channel, $context);
    }

    public function effective(
        string $notificationKey,
        string $channel,
        ?NotificationContext $context = null,
    ): ResolvedPreference {
        $this->assertContextAuthorized($context);
        $this->assertSupported($notificationKey, $channel, $context);

        return $this->resolver->resolve(
            $this->notifiable,
            $notificationKey,
            $channel,
            $context,
            $this->store,
        );
    }

    private function assertModifiable(string $notificationKey, string $channel, ?NotificationContext $context): void
    {
        $definition = $this->assertSupported($notificationKey, $channel, $context);

        if (! $definition->isModifiableFor($channel)
            || ($context !== null && $this->resolver->isEnforced($context, $notificationKey, $channel))) {
            throw new LogicException(
                "Channel [{$channel}] cannot be modified for notification type [{$notificationKey}].",
            );
        }
    }

    private function assertSupported(
        string $notificationKey,
        string $channel,
        ?NotificationContext $context,
    ): NotificationDefinition {
        $definition = $this->definition($notificationKey);

        if (! $definition->hasChannel($channel)) {
            throw new InvalidArgumentException(
                "Channel [{$channel}] is not available for notification type [{$notificationKey}].",
            );
        }

        if (! $definition->supportsContext($context)) {
            throw new InvalidArgumentException(
                "Notification type [{$notificationKey}] does not support context type [{$context->type}].",
            );
        }

        return $definition;
    }

    private function assertContextAuthorized(?NotificationContext $context): void
    {
        if ($context !== null && $this->authorizer !== null
            && ! $this->authorizer->authorize($this->notifiable, $context)) {
            throw new LogicException(
                "The notifiable is not authorized to access notification context [{$context->key()}].",
            );
        }
    }
}
