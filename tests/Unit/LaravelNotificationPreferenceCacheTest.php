<?php

declare(strict_types=1);

namespace NotificationCompass\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use NotificationCompass\Resolution\NotificationDecisionReason;
use NotificationCompass\Resolution\ResolvedPreference;
use NotificationCompass\Support\LaravelNotificationPreferenceCache;
use NotificationCompass\ValueObjects\NotificationContextPreferenceMode;
use PHPUnit\Framework\TestCase;

final class LaravelNotificationPreferenceCacheTest extends TestCase
{
    public function test_preferences_use_scalar_cache_values_and_round_trip(): void
    {
        $store = new ArrayStore(true);
        $cache = new LaravelNotificationPreferenceCache(new Repository($store), 300, 'test');
        $notifiable = new \stdClass();
        $preference = new ResolvedPreference(false, NotificationDecisionReason::CONTEXT_POLICY, true, NotificationContextPreferenceMode::ENFORCED);

        $cache->put($notifiable, 'notice', 'mail', null, $preference);

        self::assertSame([
            'enabled' => false,
            'reason' => 'context_policy',
            'mandatory' => true,
            'mode' => 'enforced',
        ], $store->get('test:' . rawurlencode('stdClass:' . spl_object_id($notifiable)) . ':notice:mail:global:0:global'));
        self::assertEquals($preference, $cache->get($notifiable, 'notice', 'mail', null));

        $cache->invalidateNotifiable($notifiable);
        self::assertNull($cache->get($notifiable, 'notice', 'mail', null));
    }
}
