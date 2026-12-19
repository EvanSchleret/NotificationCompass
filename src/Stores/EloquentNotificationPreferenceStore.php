<?php

declare(strict_types=1);

namespace NotificationCompass\Stores;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use NotificationCompass\Contracts\BulkNotificationPreferenceStore;
use NotificationCompass\Contracts\InspectableNotificationPreferenceStore;
use NotificationCompass\Contracts\NotificationPreferenceCache;
use NotificationCompass\Definitions\NotificationDefinition;
use NotificationCompass\Definitions\NotificationDefinitionRegistry;
use NotificationCompass\Events\NotificationPreferenceChanged;
use NotificationCompass\Events\NotificationPreferenceChangeType;
use NotificationCompass\Models\NotificationPreference;
use NotificationCompass\ValueObjects\NotificationContext;

final class EloquentNotificationPreferenceStore implements BulkNotificationPreferenceStore, InspectableNotificationPreferenceStore
{
    private readonly ?NotificationPreferenceCache $cache;

    public function __construct(?NotificationPreferenceCache $cache = null)
    {
        $this->cache = $cache ?? $this->containerCache();
    }

    public function get(
        object $notifiable,
        string $notificationKey,
        string $channel,
        ?NotificationContext $context,
    ): ?bool {
        $preference = NotificationPreference::query()
            ->where($this->identity($notifiable))
            ->where('notification_key', $notificationKey)
            ->where('channel', $channel)
            ->where('context_key', $this->contextKey($context))
            ->first();

        return $preference?->enabled;
    }

    public function set(
        object $notifiable,
        string $notificationKey,
        string $channel,
        bool $enabled,
        ?NotificationContext $context,
    ): void {
        $this->publish($notifiable, [$this->write($notifiable, $notificationKey, $channel, $enabled, $context)]);
    }

    public function forget(
        object $notifiable,
        string $notificationKey,
        string $channel,
        ?NotificationContext $context,
    ): void {
        $this->publish($notifiable, [$this->write($notifiable, $notificationKey, $channel, null, $context)]);
    }

    public function update(object $notifiable, array $changes, ?NotificationContext $context): void
    {
        $connection = (new NotificationPreference())->getConnection();
        $connection->transaction(function () use ($connection, $notifiable, $changes, $context): void {
            $events = [];
            foreach ($changes as $key => $channels) {
                foreach ($channels as $channel => $enabled) {
                    $events[] = $this->write($notifiable, (string) $key, (string) $channel, $enabled, $context);
                }
            }

            $connection->afterCommit(fn () => $this->publish($notifiable, $events));
        });
    }

    private function write(
        object $notifiable,
        string $notificationKey,
        string $channel,
        ?bool $enabled,
        ?NotificationContext $context,
    ): ?NotificationPreferenceChanged {
        $identity = [
            ...$this->identity($notifiable),
            'notification_key' => $notificationKey,
            'channel' => $channel,
            'context_key' => $this->contextKey($context),
        ];
        $query = NotificationPreference::query()->where($identity);
        $previous = $query->first()?->enabled;

        if ($previous === $enabled) {
            return null;
        }

        $definition = $this->definition($notificationKey);
        if ($enabled === null) {
            $query->delete();
        } else {
            NotificationPreference::query()->updateOrCreate($identity, ['enabled' => $enabled]);
        }

        return new NotificationPreferenceChanged(
            notifiable: $notifiable,
            context: $context,
            definition: $definition,
            channel: $channel,
            oldValue: $previous,
            newValue: $enabled,
            change: match (true) {
                $enabled === null => NotificationPreferenceChangeType::RESET,
                $previous === null => NotificationPreferenceChangeType::CREATED,
                default => NotificationPreferenceChangeType::MODIFIED,
            },
        );
    }

    private function publish(object $notifiable, array $events): void
    {
        $events = array_filter($events);
        if ($events === []) {
            return;
        }

        $this->cache?->invalidateNotifiable($notifiable);
        foreach ($events as $event) {
            event($event);
        }
    }

    public function indexed(object $notifiable, ?NotificationContext $context): array
    {
        $rows = NotificationPreference::query()
            ->where($this->identity($notifiable))
            ->whereIn('context_key', $context === null ? [''] : ['', $context->key()])
            ->get(['context_key', 'notification_key', 'channel', 'enabled']);

        $preferences = [];
        foreach ($rows as $row) {
            $preferences[$row->context_key][$row->notification_key][$row->channel] = $row->enabled;
        }

        return $preferences;
    }

    public function all(object $notifiable, ?NotificationContext $context = null): array
    {
        return NotificationPreference::query()
            ->where($this->identity($notifiable))
            ->where('context_key', $this->contextKey($context))
            ->orderBy('notification_key')
            ->orderBy('channel')
            ->get(['notification_key', 'channel', 'context_key', 'enabled'])
            ->map(static fn (NotificationPreference $preference): array => [
                'notification_key' => $preference->notification_key,
                'channel' => $preference->channel,
                'context_key' => $preference->context_key,
                'enabled' => $preference->enabled,
            ])
            ->all();
    }

    private function identity(object $notifiable): array
    {
        if (! $notifiable instanceof Model || $notifiable->getKey() === null) {
            throw new InvalidArgumentException('The Eloquent preference store requires a persisted Eloquent notifiable model.');
        }

        return [
            'notifiable_type' => $notifiable->getMorphClass(),
            'notifiable_id' => (string) $notifiable->getKey(),
        ];
    }

    private function contextKey(?NotificationContext $context): string
    {
        return $context?->key() ?? '';
    }

    private function containerCache(): ?NotificationPreferenceCache
    {
        $container = Container::getInstance();

        return $container->bound(NotificationPreferenceCache::class)
            ? $container->make(NotificationPreferenceCache::class)
            : null;
    }

    private function definition(string $notificationKey): NotificationDefinition
    {
        return Container::getInstance()
            ->make(NotificationDefinitionRegistry::class)
            ->get($notificationKey);
    }
}
