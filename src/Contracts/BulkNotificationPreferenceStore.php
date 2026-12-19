<?php

declare(strict_types=1);

namespace NotificationCompass\Contracts;

use NotificationCompass\ValueObjects\NotificationContext;

interface BulkNotificationPreferenceStore extends MutableNotificationPreferenceStore
{
    public function indexed(object $notifiable, ?NotificationContext $context): array;

    public function update(object $notifiable, array $changes, ?NotificationContext $context): void;
}
