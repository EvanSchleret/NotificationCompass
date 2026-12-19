<?php

declare(strict_types=1);

namespace NotificationCompass\Contracts;

use NotificationCompass\ValueObjects\NotificationContext;

interface BulkNotificationContextPreferenceStore extends NotificationContextPreferenceStore
{
    public function indexed(NotificationContext $context): array;
}
