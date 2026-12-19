<?php

declare(strict_types=1);

namespace NotificationCompass\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Events\BroadcastNotificationCreated;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\NotificationServiceProvider;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Notifications\Factory as NotificationFactory;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NotificationCompass\Concerns\HasNotificationPreferences;
use NotificationCompass\Contracts\NotificationContextAuthorizer;
use NotificationCompass\Contracts\NotificationPreferenceCache;
use NotificationCompass\Contracts\MutableNotificationPreferenceStore;
use NotificationCompass\Contracts\NotificationContextPolicyAuthorizer;
use NotificationCompass\Contracts\MutableNotificationContextPreferenceStore;
use NotificationCompass\Contracts\NotificationDeliveryDecisionCustomizer;
use NotificationCompass\Definitions\NotificationDefinitionRegistry;
use NotificationCompass\Contracts\NotificationDefinitionProvider;
use NotificationCompass\Definitions\NotificationDefinition;
use NotificationCompass\Events\NotificationDeliveryDecided;
use NotificationCompass\Events\NotificationPreferenceChanged;
use NotificationCompass\Events\NotificationPreferenceChangeType;
use NotificationCompass\Managers\NotificationContextPreferenceManager;
use NotificationCompass\NotificationCompassServiceProvider;
use NotificationCompass\Resolution\NotificationDecisionReason;
use NotificationCompass\Resolution\ResolvedPreference;
use NotificationCompass\Stores\EloquentNotificationContextPreferenceStore;
use NotificationCompass\Stores\EloquentNotificationPreferenceStore;
use NotificationCompass\ValueObjects\NotificationContext;
use NotificationCompass\ValueObjects\NotificationContextPreferenceMode;
use Orchestra\Testbench\TestCase;
use InvalidArgumentException;
use LogicException;

final class EloquentNotificationPreferenceStoreTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [NotificationCompassServiceProvider::class];
    }

    protected function getApplicationProviders($app): array
    {
        return [
            ...parent::getApplicationProviders($app),
            NotificationServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('notificationcompass.definitions', [
            'event.booking_created' => [
                'channels' => ['mail', 'database'],
                'defaults' => ['database' => true],
                'metadata' => [
                    'label' => 'Booking created',
                    'description' => 'Notifications about newly created bookings.',
                    'category' => 'activity',
                    'order' => 20,
                ],
                'channel_metadata' => [
                    'mail' => [
                        'label' => 'Email',
                        'description' => 'Send the notification by email.',
                    ],
                    'database' => ['visible' => false],
                ],
                'notification_class' => TestConfiguredNotification::class,
            ],
            'security.alert' => [
                'channels' => ['mail', 'database'],
                'mandatory_channels' => ['mail'],
                'notification_class' => TestMandatoryNotification::class,
                'channel_options' => [
                    'database' => ['default' => true],
                ],
                'channel_metadata' => [
                    'database' => ['visible' => false],
                ],
            ],
            'event.contextual' => [
                'channels' => ['mail'],
                'notification_class' => TestContextualNotification::class,
                'supported_contexts' => ['organization'],
            ],
            'test.sendable' => [
                'channels' => ['test'],
                'notification_class' => TestSendableNotification::class,
            ],
            'test.multi' => [
                'channels' => ['test', 'test_secondary'],
                'notification_class' => TestMultiChannelNotification::class,
            ],
            'test.database' => [
                'channels' => ['database'],
                'notification_class' => TestDatabaseNotification::class,
            ],
            'test.broadcast' => [
                'channels' => ['broadcast'],
                'notification_class' => TestBroadcastNotification::class,
            ],
        ]);
        $app['config']->set('notificationcompass.definition_providers', [TestDefinitionProvider::class]);
        $app['config']->set('queue.default', 'sync');
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->timestamps();
        });
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->string('notifiable_type');
            $table->unsignedBigInteger('notifiable_id');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['notifiable_type', 'notifiable_id']);
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        (new NotificationServiceProvider($this->app))->register();
        $this->app->make(NotificationFactory::class)->extend('test', static fn (): TestChannel => new TestChannel());
        $this->app->make(NotificationFactory::class)->extend('test_secondary', static fn (): TestChannel => new TestChannel());
        TestChannel::$sent = 0;
    }

    public function test_bulk_reads_have_a_constant_query_count_and_preserve_resolution(): void
    {
        $user = TestUser::query()->create();
        $manager = $user->notificationPreferences();
        $context = new NotificationContext('organization', 10);
        $manager->disable('event.booking_created', 'database');
        $manager->enable('event.booking_created', 'mail', $context);
        $manager->enable('event.contextual', 'mail', $context);
        $this->app->make(MutableNotificationContextPreferenceStore::class)->set(
            $context, 'event.contextual', 'mail', false, NotificationContextPreferenceMode::ENFORCED,
        );

        DB::enableQueryLog();
        foreach (['toArray', 'effectivePreferences', 'inspectPreferences'] as $method) {
            DB::flushQueryLog();
            $manager->$method();
            self::assertCount(1, DB::getQueryLog());
            DB::flushQueryLog();
            $manager->$method($context);
            self::assertCount(2, DB::getQueryLog());
        }
        DB::flushQueryLog();
        $this->app->make(NotificationContextPreferenceManager::class)->inspect($user, $context);
        self::assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();

        $data = $manager->toArray($context);
        self::assertSame($data, json_decode(json_encode($data, JSON_THROW_ON_ERROR), true));
        $booking = $data['event.booking_created'];
        self::assertSame('Booking created', $booking['label']);
        self::assertSame('Email', $booking['channels']['mail']['label']);
        self::assertTrue($booking['channels']['mail']['explicit']);
        self::assertFalse($booking['channels']['mail']['inherited']);
        self::assertTrue($booking['channels']['database']['inherited']);
        self::assertNull($booking['channels']['database']['explicit']);
        self::assertFalse($booking['channels']['database']['visible']);
        self::assertFalse($booking['channels']['database']['enabled']);
        self::assertSame('user_global', $booking['channels']['database']['source']);
        $locked = $data['event.contextual']['channels']['mail'];
        self::assertTrue($locked['explicit']);
        self::assertFalse($locked['enabled']);
        self::assertFalse($locked['modifiable']);
        self::assertSame('enforced', $locked['mode']);
        self::assertFalse($manager->for('event.contextual', $context)->isModifiable('mail'));

        foreach ($manager->effectivePreferences($context) as $key => $channels) {
            foreach ($channels as $channel => $resolved) {
                self::assertEquals($manager->effective($key, $channel, $context), $resolved);
            }
        }

        $this->expectException(LogicException::class);
        $manager->update(['event.contextual' => ['mail' => null]], $context);
    }

    public function test_non_configurable_channels_are_locked_in_inspection_and_updates(): void
    {
        $registry = $this->app->make(NotificationDefinitionRegistry::class);
        $registry->register(new NotificationDefinition('fixed', ['mail'], configurable: false));
        $registry->register(new NotificationDefinition('partial', ['mail'], channelOptions: [
            'mail' => ['configurable' => false],
        ]));
        $manager = TestUser::query()->create()->notificationPreferences();
        foreach (['fixed', 'partial'] as $key) {
            self::assertFalse($manager->inspectPreferences()[$key]['mail']->isModifiable());
            self::assertFalse($manager->toArray()[$key]['channels']['mail']['modifiable']);
        }

        $this->expectException(LogicException::class);
        $manager->update(['fixed' => ['mail' => false]]);
    }

    public function test_unsupported_contexts_are_rejected_consistently(): void
    {
        $manager = TestUser::query()->create()->notificationPreferences();
        $context = new NotificationContext('project', 7);
        foreach (['enable', 'disable', 'reset', 'effective', 'explicit'] as $method) {
            try {
                $manager->$method('event.contextual', 'mail', $context);
                self::fail("Unexpectedly allowed {$method}");
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('project', $exception->getMessage());
            }
        }
        self::assertArrayNotHasKey('event.contextual', $manager->toArray($context));
        self::assertSame([], $manager->explicitPreferences($context));
    }

    public function test_bulk_update_validates_every_change_before_writing(): void
    {
        $manager = TestUser::query()->create()->notificationPreferences();
        $context = new NotificationContext('project', 7);
        foreach ([
            ['missing' => ['mail' => true]],
            ['security.alert' => ['mail' => false]],
            ['event.contextual' => ['mail' => true]],
            ['digest.weekly' => ['mail' => 1]],
            ['digest.weekly' => ['push' => false]],
            ['digest.weekly' => 'mail'],
            ['digest.weekly' => []],
        ] as $invalid) {
            try {
                $manager->update(['event.booking_created' => ['mail' => true]] + $invalid, $context);
                self::fail('Expected invalid changes to be rejected.');
            } catch (LogicException) {
                self::assertSame([], $manager->explicitPreferences($context));
            }
        }
    }

    public function test_bulk_update_invalidates_once_and_publishes_only_real_changes_after_commit(): void
    {
        $user = TestUser::query()->create();
        $cache = $this->createMock(NotificationPreferenceCache::class);
        $cache->expects(self::once())->method('invalidateNotifiable')->with($user);
        $this->app->instance(NotificationPreferenceCache::class, $cache);
        $manager = $user->notificationPreferences();
        Event::fake([NotificationPreferenceChanged::class]);
        $changes = [
            'event.booking_created' => ['mail' => true, 'database' => false],
            'digest.weekly' => ['mail' => null],
        ];

        DB::transaction(function () use ($manager, $changes): void {
            $manager->update($changes);
            Event::assertNotDispatched(NotificationPreferenceChanged::class);
        });
        $manager->update($changes);
        $manager->update([]);
        Event::assertDispatchedTimes(NotificationPreferenceChanged::class, 2);
        self::assertTrue($manager->explicit('event.booking_created', 'mail'));
        self::assertFalse($manager->explicit('event.booking_created', 'database'));
    }

    public function test_contextual_batch_resets_and_preserves_omitted_choices(): void
    {
        $manager = TestUser::query()->create()->notificationPreferences();
        $context = new NotificationContext('organization', 7);
        $manager->enable('event.booking_created', 'mail');
        $manager->update([
            'event.booking_created' => ['mail' => false, 'database' => false],
            'digest.weekly' => ['mail' => true],
        ], $context);
        self::assertFalse($manager->effective('event.booking_created', 'mail', $context)->enabled);

        Event::fake([NotificationPreferenceChanged::class]);
        $manager->update([
            'event.booking_created' => ['mail' => null],
            'digest.weekly' => ['mail' => false],
        ], $context);

        self::assertNull($manager->explicit('event.booking_created', 'mail', $context));
        self::assertTrue($manager->effective('event.booking_created', 'mail', $context)->enabled);
        self::assertFalse($manager->explicit('event.booking_created', 'database', $context));
        self::assertNull($manager->explicit('digest.weekly', 'mail'));
        Event::assertDispatched(NotificationPreferenceChanged::class, fn ($event) =>
            $event->change === NotificationPreferenceChangeType::RESET && $event->oldValue === false && $event->newValue === null);
        Event::assertDispatched(NotificationPreferenceChanged::class, fn ($event) =>
            $event->change === NotificationPreferenceChangeType::MODIFIED && $event->oldValue === true && $event->newValue === false);
    }

    public function test_database_failure_rolls_back_the_entire_batch(): void
    {
        $cache = $this->createMock(NotificationPreferenceCache::class);
        $cache->expects(self::never())->method('invalidateNotifiable');
        $this->app->instance(NotificationPreferenceCache::class, $cache);
        $manager = TestUser::query()->create()->notificationPreferences();
        Event::fake([NotificationPreferenceChanged::class]);
        DB::statement("CREATE TRIGGER reject_database BEFORE INSERT ON notificationcompass_preferences
            WHEN NEW.channel = 'database' BEGIN SELECT RAISE(ABORT, 'failed write'); END");

        try {
            $manager->update(['event.booking_created' => ['mail' => true, 'database' => false]]);
            self::fail('Expected a failed insert.');
        } catch (\Illuminate\Database\QueryException $exception) {
            self::assertStringContainsString('failed write', $exception->getMessage());
        }

        self::assertSame([], $manager->explicitPreferences());
        Event::assertNotDispatched(NotificationPreferenceChanged::class);
    }

    public function test_batch_and_settings_authorize_before_using_a_store(): void
    {
        $this->app->instance(NotificationContextAuthorizer::class, new DenyingFeatureContextAuthorizer());
        $manager = TestUser::query()->create()->notificationPreferences();
        $context = new NotificationContext('organization', 10);

        DB::enableQueryLog();
        foreach (['toArray', 'update'] as $method) {
            try {
                if ($method === 'update') {
                    $manager->update(['event.contextual' => ['mail' => true]], $context);
                } else {
                    $manager->toArray($context);
                }
                self::fail('Unauthorized access.');
            } catch (LogicException $exception) {
                self::assertStringContainsString('not authorized', $exception->getMessage());
            }
        }
        self::assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
    }

    public function test_existing_custom_stores_can_use_the_settings_api(): void
    {
        $user = TestUser::query()->create();
        $store = $this->createMock(MutableNotificationPreferenceStore::class);
        $store->expects(self::once())->method('set')->with($user, 'event.booking_created', 'mail', false, null);
        $store->expects(self::once())->method('forget')->with($user, 'digest.weekly', 'mail', null);
        $store->method('get')->willReturn(false);
        $this->app->instance(MutableNotificationPreferenceStore::class, $store);

        $manager = $user->notificationPreferences();
        $manager->update(['event.booking_created' => ['mail' => false], 'digest.weekly' => ['mail' => null]]);
        $row = $manager->toArray()['event.booking_created']['channels']['mail'];
        self::assertFalse($row['explicit']);
        self::assertFalse($row['enabled']);
    }

    public function test_validation_reports_invalid_flags_and_unknown_notification_behavior(): void
    {
        config([
            'notificationcompass.unknown_notifications' => 'ignore',
            'notificationcompass.definitions' => ['broken' => ['mandatory' => 'false']],
        ]);

        $this->artisan('notificationcompass:validate')
            ->expectsOutputToContain('unknown_notifications')
            ->expectsOutputToContain('mandatory must be a boolean')
            ->assertFailed();
    }

    public function test_configuration_validation_checks_registered_definitions(): void
    {
        $this->artisan('notificationcompass:validate')->assertSuccessful();
        $this->app->make(NotificationDefinitionRegistry::class)->register(new NotificationDefinition(
            'broken', ['mail'], mandatory: true, optIn: true, notificationClass: 'MissingNotification',
            channelOptions: ['push' => ['default' => true]],
        ));

        $this->artisan('notificationcompass:validate')
            ->expectsOutputToContain('MissingNotification')
            ->expectsOutputToContain('despite opt_in')
            ->expectsOutputToContain('Undeclared channel [push]')
            ->assertFailed();
    }

    public function test_context_preferences_are_isolated_and_resettable(): void
    {
        $user = TestUser::query()->create();
        $store = new EloquentNotificationPreferenceStore();
        $organization = new NotificationContext('organization', 10);
        $project = new NotificationContext('project', 10);

        $store->set($user, 'event.booking_created', 'mail', false, $organization);

        self::assertFalse($store->get($user, 'event.booking_created', 'mail', $organization));
        self::assertNull($store->get($user, 'event.booking_created', 'mail', $project));

        $store->forget($user, 'event.booking_created', 'mail', $organization);

        self::assertNull($store->get($user, 'event.booking_created', 'mail', $organization));

        $user->notificationPreferences()
            ->for('event.booking_created', $project)
            ->enable('mail');

        self::assertTrue($user->notificationPreferences()
            ->for('event.booking_created', $project)
            ->explicit('mail'));

        self::assertFalse($user->canReceiveNotification(new TestConfiguredNotification(), 'mail'));
        $user->enableNotification('event.booking_created', 'mail');
        self::assertTrue($user->canReceiveNotification(new TestConfiguredNotification(), 'mail'));
    }

    public function test_preferences_use_a_mysql_safe_notifiable_index_name(): void
    {
        $indexes = Schema::getIndexes(config('notificationcompass.table'));

        self::assertContains(
            'notificationcompass_preferences_notifiable_index',
            array_column($indexes, 'name'),
        );
    }

    public function test_context_preferences_can_apply_a_policy_to_all_members(): void
    {
        $context = new NotificationContext('organization', 10);
        $store = new EloquentNotificationContextPreferenceStore();
        $store->set(
            $context,
            'event.contextual',
            'mail',
            false,
            NotificationContextPreferenceMode::ENFORCED,
        );

        $user = TestUser::query()->create();
        $user->enableNotification('event.contextual', 'mail');

        self::assertFalse($user->canReceiveNotification(
            new TestContextualNotification(),
            'mail',
            $context,
        ));
        $preference = $store->get($context, 'event.contextual', 'mail');
        self::assertNotNull($preference);
        self::assertFalse($preference->enabled);
        self::assertSame(NotificationContextPreferenceMode::ENFORCED, $preference->mode);

        $store->forget($context, 'event.contextual', 'mail');

        self::assertNull($store->get($context, 'event.contextual', 'mail'));
        self::assertTrue($user->canReceiveNotification(
            new TestContextualNotification(),
            'mail',
            $context,
        ));
    }

    public function test_context_policy_manager_handles_policy_lifecycle_and_inspection(): void
    {
        $manager = $this->app->make(NotificationContextPreferenceManager::class);
        $administrator = TestUser::query()->create();
        $context = new NotificationContext('organization', 10);

        self::assertNull($manager->get($administrator, $context, 'event.contextual', 'mail'));

        $manager->disable(
            $administrator,
            $context,
            'event.contextual',
            'mail',
            NotificationContextPreferenceMode::DEFAULT,
        );

        $policy = $manager->get($administrator, $context, 'event.contextual', 'mail');
        self::assertNotNull($policy);
        self::assertFalse($policy->enabled);
        self::assertSame(NotificationContextPreferenceMode::DEFAULT, $policy->mode);

        $inspection = $manager->inspect($administrator, $context);
        $contextPolicy = $inspection['event.contextual']['mail'];
        self::assertTrue($contextPolicy->isConfigured());
        self::assertTrue($contextPolicy->modifiable);
        self::assertFalse($contextPolicy->enabled);
        self::assertSame(NotificationContextPreferenceMode::DEFAULT, $contextPolicy->mode);

        $manager->enable(
            $administrator,
            $context,
            'event.contextual',
            'mail',
            NotificationContextPreferenceMode::ENFORCED,
        );

        self::assertTrue($manager->get($administrator, $context, 'event.contextual', 'mail')?->enabled);
        self::assertSame(
            NotificationContextPreferenceMode::ENFORCED,
            $manager->inspect($administrator, $context)['event.contextual']['mail']->mode,
        );

        $manager->reset($administrator, $context, 'event.contextual', 'mail');

        self::assertNull($manager->get($administrator, $context, 'event.contextual', 'mail'));
        self::assertFalse($manager->inspect($administrator, $context)['event.contextual']['mail']->isConfigured());
    }

    public function test_context_policy_manager_rejects_undeclared_channels(): void
    {
        $manager = $this->app->make(NotificationContextPreferenceManager::class);

        $this->expectException(InvalidArgumentException::class);
        $manager->set(
            new TestUser(),
            new NotificationContext('organization', 10),
            'event.contextual',
            'database',
            true,
        );
    }

    public function test_context_policy_manager_rejects_unsupported_contexts(): void
    {
        $manager = $this->app->make(NotificationContextPreferenceManager::class);

        $this->expectException(InvalidArgumentException::class);
        $manager->set(
            new TestUser(),
            new NotificationContext('project', 10),
            'event.contextual',
            'mail',
            true,
        );
    }

    public function test_context_policy_manager_rejects_mandatory_channels(): void
    {
        $manager = $this->app->make(NotificationContextPreferenceManager::class);

        $this->expectException(LogicException::class);
        $manager->set(
            new TestUser(),
            new NotificationContext('organization', 10),
            'security.alert',
            'mail',
            true,
        );
    }

    public function test_context_policy_manager_checks_administrator_authorization(): void
    {
        $this->app->instance(
            NotificationContextPolicyAuthorizer::class,
            new DenyingFeatureContextPolicyAuthorizer(),
        );
        $manager = $this->app->make(NotificationContextPreferenceManager::class);

        $this->expectException(LogicException::class);
        $manager->inspect(new TestUser(), new NotificationContext('organization', 10));
    }

    public function test_strict_authorization_blocks_context_preference_access(): void
    {
        $this->app['config']->set('notificationcompass.authorization.strict', true);
        $user = TestUser::query()->create();

        $this->expectException(LogicException::class);
        $user->notificationPreferences()->effective(
            'event.booking_created',
            'mail',
            new NotificationContext('organization', 10),
        );
    }

    public function test_strict_authorization_blocks_contextual_notification_delivery(): void
    {
        $this->app['config']->set('notificationcompass.authorization.strict', true);
        $user = TestUser::query()->create();

        $result = $this->app['events']->dispatch(
            new NotificationSending($user, new TestContextualNotification(), 'mail'),
            [],
            true,
        );

        self::assertFalse($result);
    }

    public function test_context_preferences_are_isolated_by_context_key(): void
    {
        $store = new EloquentNotificationContextPreferenceStore();
        $organization = new NotificationContext('organization', 10);
        $team = new NotificationContext('team', 10);

        $store->set($organization, 'event.contextual', 'mail', false);

        self::assertFalse($store->get($organization, 'event.contextual', 'mail')?->enabled);
        self::assertNull($store->get($team, 'event.contextual', 'mail'));
    }

    public function test_resolved_preference_cache_is_invalidated_after_context_policy_changes(): void
    {
        $this->app['config']->set('notificationcompass.cache.enabled', true);
        $user = TestUser::query()->create();
        $user->enableNotification('event.contextual', 'mail');
        $context = new NotificationContext('organization', 10);
        $store = $this->app->make(MutableNotificationContextPreferenceStore::class);

        self::assertTrue($user->canReceiveNotification(
            new TestContextualNotification(),
            'mail',
            $context,
        ));

        $store->set(
            $context,
            'event.contextual',
            'mail',
            false,
            NotificationContextPreferenceMode::ENFORCED,
        );

        self::assertFalse($user->canReceiveNotification(
            new TestContextualNotification(),
            'mail',
            $context,
        ));

        $store->forget($context, 'event.contextual', 'mail');

        self::assertTrue($user->canReceiveNotification(
            new TestContextualNotification(),
            'mail',
            $context,
        ));
    }

    public function test_cached_user_preferences_are_isolated_between_contexts_and_invalidated_on_change(): void
    {
        $this->app['config']->set('notificationcompass.cache.enabled', true);
        $user = TestUser::query()->create();
        $organization = new NotificationContext('organization', 10);
        $team = new NotificationContext('team', 10);
        $notification = new TestConfiguredNotification();

        $user->enableNotification('event.booking_created', 'mail');

        self::assertTrue($user->canReceiveNotification($notification, 'mail', $organization));
        self::assertTrue($user->canReceiveNotification($notification, 'mail', $team));

        $user->disableNotification('event.booking_created', 'mail', $organization);

        self::assertFalse($user->canReceiveNotification($notification, 'mail', $organization));
        self::assertTrue($user->canReceiveNotification($notification, 'mail', $team));

        $user->disableNotification('event.booking_created', 'mail');

        self::assertFalse($user->canReceiveNotification($notification, 'mail', $team));
    }

    public function test_contextual_preferences_override_global_preferences_without_leaking_to_other_contexts(): void
    {
        $user = TestUser::query()->create();
        $organization = new NotificationContext('organization', 10);
        $team = new NotificationContext('team', 10);
        $notification = new TestConfiguredNotification();

        $user->disableNotification('event.booking_created', 'mail');
        $user->enableNotification('event.booking_created', 'mail', $organization);

        self::assertTrue($user->canReceiveNotification($notification, 'mail', $organization));
        self::assertFalse($user->canReceiveNotification($notification, 'mail', $team));
    }

    public function test_enforced_context_policy_overrides_user_preferences_and_reset_restores_them(): void
    {
        $this->app['config']->set('notificationcompass.cache.enabled', false);
        $user = TestUser::query()->create();
        $organization = new NotificationContext('organization', 10);
        $otherOrganization = new NotificationContext('organization', 11);
        $notification = new TestContextualNotification();
        $store = $this->app->make(MutableNotificationContextPreferenceStore::class);

        $user->enableNotification('event.contextual', 'mail');
        $store->set(
            $organization,
            'event.contextual',
            'mail',
            false,
            NotificationContextPreferenceMode::ENFORCED,
        );

        self::assertFalse($user->canReceiveNotification($notification, 'mail', $organization));
        self::assertTrue($user->canReceiveNotification($notification, 'mail', $otherOrganization));

        $store->forget($organization, 'event.contextual', 'mail');

        self::assertTrue($user->canReceiveNotification($notification, 'mail', $organization));
    }

    public function test_missing_context_does_not_apply_a_contextual_preference(): void
    {
        $user = TestUser::query()->create();
        $organization = new NotificationContext('organization', 10);
        $notification = new TestConfiguredNotification();

        $user->enableNotification('event.booking_created', 'mail');
        $user->disableNotification('event.booking_created', 'mail', $organization);

        self::assertFalse($user->canReceiveNotification($notification, 'mail', $organization));
        self::assertTrue($user->canReceiveNotification($notification, 'mail'));
    }

    public function test_unauthorized_context_blocks_real_notification_delivery(): void
    {
        $this->app->instance(NotificationContextAuthorizer::class, new DenyingFeatureContextAuthorizer());
        $user = TestUser::query()->create();

        $result = $this->app['events']->dispatch(
            new NotificationSending($user, new TestContextualNotification(), 'mail'),
            [],
            true,
        );

        self::assertFalse($result);
    }

    public function test_unknown_notification_behavior_can_be_configured_to_deny(): void
    {
        $this->app['config']->set('notificationcompass.unknown_notifications', 'deny');
        $this->app->forgetInstance(\NotificationCompass\Resolution\NotificationGate::class);
        $user = TestUser::query()->create();

        $result = $this->app['events']->dispatch(
            new NotificationSending($user, new TestUnregisteredNotification(), 'mail'),
            [],
            true,
        );

        self::assertFalse($result);
    }

    public function test_delivery_decision_events_expose_the_final_resolution(): void
    {
        Event::fake([NotificationDeliveryDecided::class]);
        $user = TestUser::query()->create();
        $user->disableNotification('event.booking_created', 'mail');

        $result = $this->app['events']->dispatch(
            new NotificationSending($user, new TestConfiguredNotification(), 'mail'),
            [],
            true,
        );

        self::assertFalse($result);
        Event::assertDispatched(NotificationDeliveryDecided::class, static function (
            NotificationDeliveryDecided $event,
        ): bool {
            return $event->notifiable instanceof TestUser
                && $event->notification instanceof TestConfiguredNotification
                && $event->channel === 'mail'
                && $event->context === null
                && $event->definition?->key === 'event.booking_created'
                && ! $event->preference->enabled
                && $event->preference->reason === NotificationDecisionReason::USER_GLOBAL
                && ! $event->customized
                && $event->originalEnabled === null;
        });
    }

    public function test_delivery_decision_customizer_can_change_modifiable_decisions(): void
    {
        Event::fake([NotificationDeliveryDecided::class]);
        $this->app->instance(
            NotificationDeliveryDecisionCustomizer::class,
            new TestDeliveryDecisionCustomizer(true),
        );
        $this->app->forgetInstance(\NotificationCompass\Resolution\NotificationGate::class);
        $user = TestUser::query()->create();

        $result = $this->app['events']->dispatch(
            new NotificationSending($user, new TestConfiguredNotification(), 'mail'),
            [],
            true,
        );

        self::assertTrue($result);
        Event::assertDispatched(NotificationDeliveryDecided::class, static function (
            NotificationDeliveryDecided $event,
        ): bool {
            return $event->preference->enabled
                && $event->customized
                && $event->originalEnabled === false;
        });
    }

    public function test_delivery_decision_customizer_cannot_override_mandatory_decisions(): void
    {
        $this->app->instance(
            NotificationDeliveryDecisionCustomizer::class,
            new TestDeliveryDecisionCustomizer(false),
        );
        $this->app->forgetInstance(\NotificationCompass\Resolution\NotificationGate::class);
        $user = TestUser::query()->create();

        $result = $this->app['events']->dispatch(
            new NotificationSending($user, new TestMandatoryNotification(), 'mail'),
            [],
            true,
        );

        self::assertTrue($result);
    }

    public function test_user_preference_changes_dispatch_events_with_previous_and_new_values(): void
    {
        Event::fake();
        $user = TestUser::query()->create();
        $store = new EloquentNotificationPreferenceStore();

        $store->set($user, 'event.booking_created', 'mail', true, null);
        $store->set($user, 'event.booking_created', 'mail', false, null);
        $store->forget($user, 'event.booking_created', 'mail', null);

        Event::assertDispatchedTimes(NotificationPreferenceChanged::class, 3);
        Event::assertDispatched(NotificationPreferenceChanged::class, static function (
            NotificationPreferenceChanged $event,
        ): bool {
            return $event->change === NotificationPreferenceChangeType::CREATED
                && $event->notifiable instanceof TestUser
                && $event->context === null
                && $event->definition->key === 'event.booking_created'
                && $event->channel === 'mail'
                && $event->oldValue === null
                && $event->newValue === true;
        });
        Event::assertDispatched(NotificationPreferenceChanged::class, static function (
            NotificationPreferenceChanged $event,
        ): bool {
            return $event->change === NotificationPreferenceChangeType::MODIFIED
                && $event->oldValue === true
                && $event->newValue === false;
        });
        Event::assertDispatched(NotificationPreferenceChanged::class, static function (
            NotificationPreferenceChanged $event,
        ): bool {
            return $event->change === NotificationPreferenceChangeType::RESET
                && $event->oldValue === false
                && $event->newValue === null;
        });
    }

    public function test_context_policy_changes_dispatch_events_with_modes(): void
    {
        Event::fake();
        $context = new NotificationContext('organization', 10);
        $store = new EloquentNotificationContextPreferenceStore();

        $store->set(
            $context,
            'event.contextual',
            'mail',
            false,
            NotificationContextPreferenceMode::DEFAULT,
        );
        $store->set(
            $context,
            'event.contextual',
            'mail',
            true,
            NotificationContextPreferenceMode::ENFORCED,
        );
        $store->forget($context, 'event.contextual', 'mail');

        Event::assertDispatchedTimes(NotificationPreferenceChanged::class, 3);
        Event::assertDispatched(NotificationPreferenceChanged::class, static function (
            NotificationPreferenceChanged $event,
        ): bool {
            return $event->change === NotificationPreferenceChangeType::CREATED
                && $event->notifiable === null
                && $event->context?->key() === 'organization:10'
                && $event->oldValue === null
                && $event->newValue === false
                && $event->oldMode === null
                && $event->newMode === NotificationContextPreferenceMode::DEFAULT;
        });
        Event::assertDispatched(NotificationPreferenceChanged::class, static function (
            NotificationPreferenceChanged $event,
        ): bool {
            return $event->change === NotificationPreferenceChangeType::MODIFIED
                && $event->oldValue === false
                && $event->newValue === true
                && $event->oldMode === NotificationContextPreferenceMode::DEFAULT
                && $event->newMode === NotificationContextPreferenceMode::ENFORCED;
        });
        Event::assertDispatched(NotificationPreferenceChanged::class, static function (
            NotificationPreferenceChanged $event,
        ): bool {
            return $event->change === NotificationPreferenceChangeType::DELETED
                && $event->oldValue === true
                && $event->newValue === null
                && $event->oldMode === NotificationContextPreferenceMode::ENFORCED
                && $event->newMode === null;
        });
    }

    public function test_preference_change_events_are_dispatched_after_commit(): void
    {
        Event::fake();
        $user = TestUser::query()->create();
        $context = new NotificationContext('organization', 10);
        $userStore = new EloquentNotificationPreferenceStore();
        $contextStore = new EloquentNotificationContextPreferenceStore();

        DB::transaction(function () use ($context, $contextStore, $user, $userStore): void {
            $userStore->set($user, 'event.booking_created', 'mail', true, null);
            $contextStore->set(
                $context,
                'event.contextual',
                'mail',
                false,
                NotificationContextPreferenceMode::DEFAULT,
            );

            Event::assertNotDispatched(NotificationPreferenceChanged::class);
        });

        Event::assertDispatchedTimes(NotificationPreferenceChanged::class, 2);
    }

    public function test_preference_change_events_are_not_dispatched_after_rollback(): void
    {
        Event::fake();
        $user = TestUser::query()->create();
        $store = new EloquentNotificationPreferenceStore();

        try {
            DB::transaction(function () use ($store, $user): void {
                $store->set($user, 'event.booking_created', 'mail', true, null);

                throw new \RuntimeException('Rollback the preference transaction.');
            });
        } catch (\RuntimeException) {
        }

        Event::assertNotDispatched(NotificationPreferenceChanged::class);
    }

    public function test_definitions_are_loaded_from_configuration(): void
    {
        $definition = $this->app->make(NotificationDefinitionRegistry::class)
            ->get('event.booking_created');

        self::assertSame(['mail', 'database'], $definition->channels);
        self::assertSame(TestConfiguredNotification::class, $definition->notificationClass);
        self::assertTrue($this->app->make(NotificationDefinitionRegistry::class)->has('digest.weekly'));
    }

    public function test_definition_metadata_is_structured_and_channel_visibility_is_descriptive(): void
    {
        $definition = $this->app->make(NotificationDefinitionRegistry::class)
            ->get('event.booking_created');

        self::assertSame('Booking created', $definition->metadata->label);
        self::assertSame('Notifications about newly created bookings.', $definition->metadata->description);
        self::assertSame('activity', $definition->metadata->category);
        self::assertSame(20, $definition->metadata->order);
        self::assertSame('Email', $definition->channelMetadata('mail')->label);
        self::assertTrue($definition->channelMetadata('mail')->visible);
        self::assertFalse($definition->channelMetadata('database')->visible);
        self::assertTrue($definition->isHidden('database'));
    }

    public function test_inspection_api_exposes_channels_and_rules(): void
    {
        $user = TestUser::query()->create();
        $selection = $user->notificationPreferences()->for('security.alert');

        self::assertSame(['mail', 'database'], $selection->channels());
        self::assertTrue($selection->isMandatory('mail'));
        self::assertFalse($selection->isModifiable('mail'));
        self::assertFalse($selection->isMandatory('database'));
        self::assertTrue($selection->isModifiable('database'));
        self::assertTrue($selection->isHidden('database'));
    }

    public function test_notification_context_can_round_trip_through_arrays_and_json(): void
    {
        $context = new NotificationContext('organization', 42, ['name' => 'Acme']);
        $restored = NotificationContext::fromArray($context->toArray());

        self::assertSame('organization:42', $restored->key());
        self::assertSame($context->toArray(), json_decode((string) json_encode($context), true));
    }

    public function test_user_cannot_write_unknown_or_mandatory_channels(): void
    {
        $user = TestUser::query()->create();

        $this->expectException(LogicException::class);
        $user->enableNotification('security.alert', 'mail');
    }

    public function test_user_cannot_write_an_undeclared_channel(): void
    {
        $user = TestUser::query()->create();

        $this->expectException(InvalidArgumentException::class);
        $user->enableNotification('security.alert', 'push');
    }

    public function test_context_is_resolved_from_the_notification_convention(): void
    {
        $user = TestUser::query()->create();
        $context = new NotificationContext('organization', 7);
        $store = new EloquentNotificationPreferenceStore();
        $store->set($user, 'event.booking_created', 'mail', false, $context);

        self::assertFalse($user->canReceiveNotification(new TestContextualNotification(), 'mail'));
    }

    public function test_explicit_and_effective_preferences_are_inspectable(): void
    {
        $user = TestUser::query()->create();
        $user->disableNotification('event.booking_created', 'mail');

        $explicit = $user->notificationPreferences()->explicitPreferences();
        $effective = $user->notificationPreferences()->effectivePreferences();

        self::assertSame(false, $explicit[0]['enabled']);
        self::assertFalse($effective['event.booking_created']['mail']->enabled);
        self::assertSame('user_global', $effective['event.booking_created']['mail']->source);
    }

    public function test_contextual_inspection_exposes_definition_channel_and_resolution_metadata(): void
    {
        $user = TestUser::query()->create();
        $context = new NotificationContext('organization', 10);
        $user->enableNotification('event.contextual', 'mail', $context);

        $inspection = $user->notificationPreferences()->inspectPreferences($context);
        $userContext = $inspection['event.contextual']['mail'];

        self::assertSame('event.contextual', $userContext->definition->key);
        self::assertSame(['mail'], $userContext->definition->channels);
        self::assertSame('mail', $userContext->channel);
        self::assertTrue($userContext->enabled);
        self::assertSame(NotificationDecisionReason::USER_CONTEXT, $userContext->reason);
        self::assertSame('user_context', $userContext->source);
        self::assertTrue($userContext->modifiable);
        self::assertFalse($userContext->mandatory);
        self::assertNull($userContext->mode);

        $contextStore = $this->app->make(MutableNotificationContextPreferenceStore::class);
        $contextStore->set(
            $context,
            'event.contextual',
            'mail',
            false,
            NotificationContextPreferenceMode::ENFORCED,
        );

        $policy = $user->notificationPreferences()->inspectPreferences($context)['event.contextual']['mail'];

        self::assertFalse($policy->enabled);
        self::assertSame(NotificationDecisionReason::CONTEXT_POLICY, $policy->reason);
        self::assertSame('context_policy', $policy->source);
        self::assertFalse($policy->isModifiable());
        self::assertFalse($policy->modifiable);
        self::assertSame(NotificationContextPreferenceMode::ENFORCED, $policy->mode);
    }

    public function test_context_types_outside_a_definition_are_rejected(): void
    {
        $user = TestUser::query()->create();
        $notification = new TestContextualNotification();
        $context = new NotificationContext('project', 7);

        self::assertFalse($user->canReceiveNotification($notification, 'mail', $context));
    }

    public function test_context_authorizer_protects_preference_access(): void
    {
        $this->app->instance(NotificationContextAuthorizer::class, new DenyingFeatureContextAuthorizer());
        $user = TestUser::query()->create();

        $this->expectException(LogicException::class);
        $user->notificationPreferences()->effective(
            'event.booking_created',
            'mail',
            new NotificationContext('organization', 7),
        );
    }

    public function test_context_authorizer_protects_explicit_preference_inspection(): void
    {
        $this->app->instance(NotificationContextAuthorizer::class, new DenyingFeatureContextAuthorizer());
        $user = TestUser::query()->create();

        $this->expectException(LogicException::class);
        $user->notificationPreferences()->explicitPreferences(new NotificationContext('organization', 7));
    }

    public function test_laravel_event_listener_applies_the_same_decision_to_each_channel(): void
    {
        $user = TestUser::query()->create();
        $user->disableNotification('event.booking_created', 'mail');
        $notification = new TestConfiguredNotification();

        $mailResult = $this->app['events']->dispatch(
            new NotificationSending($user, $notification, 'mail'),
            [],
            true,
        );
        $databaseResult = $this->app['events']->dispatch(
            new NotificationSending($user, $notification, 'database'),
            [],
            true,
        );

        self::assertFalse($mailResult);
        self::assertTrue($databaseResult);
    }

    public function test_queueable_notification_context_survives_serialization(): void
    {
        $notification = new TestQueueableNotification();
        $restored = unserialize(serialize($notification));

        self::assertInstanceOf(TestQueueableNotification::class, $restored);
        self::assertSame(
            'organization:7',
            $restored->notificationContext(new TestUser())->key(),
        );
    }

    public function test_real_laravel_send_now_honors_preferences_before_custom_channel_delivery(): void
    {
        $user = TestUser::query()->create();
        $user->enableNotification('test.sendable', 'test');

        NotificationFacade::sendNow($user, new TestSendableNotification());

        self::assertSame(1, TestChannel::$sent);

        $user->disableNotification('test.sendable', 'test');
        NotificationFacade::sendNow($user, new TestSendableNotification());

        self::assertSame(1, TestChannel::$sent);
    }

    public function test_real_queueable_send_uses_the_same_gate(): void
    {
        $user = TestUser::query()->create();
        $user->enableNotification('test.sendable', 'test');

        NotificationFacade::send($user, new TestQueueableSendableNotification());

        self::assertSame(1, TestChannel::$sent);
    }

    public function test_real_multi_recipient_multi_channel_send_is_gated_per_recipient(): void
    {
        $enabled = TestUser::query()->create();
        $disabled = TestUser::query()->create();
        $enabled->enableNotification('test.multi', 'test');
        $enabled->enableNotification('test.multi', 'test_secondary');
        $disabled->disableNotification('test.multi', 'test');
        $disabled->disableNotification('test.multi', 'test_secondary');

        NotificationFacade::sendNow([$enabled, $disabled], new TestMultiChannelNotification());

        self::assertSame(2, TestChannel::$sent);
    }

    public function test_real_database_channel_delivery_is_gated(): void
    {
        $user = TestUser::query()->create();
        $user->enableNotification('test.database', 'database');

        NotificationFacade::sendNow($user, new TestDatabaseNotification());

        self::assertSame(1, DatabaseNotification::query()->count());
    }

    public function test_real_broadcast_channel_delivery_is_gated(): void
    {
        $user = TestUser::query()->create();
        $user->enableNotification('test.broadcast', 'broadcast');
        $received = 0;
        $this->app['events']->listen(
            BroadcastNotificationCreated::class,
            static function () use (&$received): void {
                $received++;
            },
        );

        NotificationFacade::sendNow($user, new TestBroadcastNotification());

        self::assertSame(1, $received);
    }
}

final class TestConfiguredNotification extends Notification
{
}

final class TestMandatoryNotification extends Notification
{
}

final class TestUnregisteredNotification extends Notification
{
}

final class TestContextualNotification extends Notification
{
    public function notificationContext(object $notifiable): NotificationContext
    {
        return new NotificationContext('organization', 7);
    }
}

final class TestQueueableNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function notificationContext(object $notifiable): NotificationContext
    {
        return new NotificationContext('organization', 7);
    }
}

class TestSendableNotification extends Notification
{
    public function via(object $notifiable): array
    {
        return ['test'];
    }
}

final class TestQueueableSendableNotification extends TestSendableNotification implements ShouldQueue
{
    use Queueable;
}

final class TestMultiChannelNotification extends Notification
{
    public function via(object $notifiable): array
    {
        return ['test', 'test_secondary'];
    }
}

final class TestDatabaseNotification extends Notification
{
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return ['message' => 'stored'];
    }
}

final class TestBroadcastNotification extends Notification
{
    public function via(object $notifiable): array
    {
        return ['broadcast'];
    }

    public function toBroadcast(object $notifiable): array
    {
        return ['message' => 'broadcast'];
    }
}

final class TestChannel
{
    public static int $sent = 0;

    public function send(object $notifiable, Notification $notification): void
    {
        self::$sent++;
    }
}

final class TestDefinitionProvider implements NotificationDefinitionProvider
{
    public function register(NotificationDefinitionRegistry $registry): void
    {
        $registry->register(new NotificationDefinition('digest.weekly', ['mail'], optIn: true));
    }
}

final class TestDeliveryDecisionCustomizer implements NotificationDeliveryDecisionCustomizer
{
    public function __construct(private readonly bool $enabled)
    {
    }

    public function customize(
        object $notifiable,
        object $notification,
        string $channel,
        ?NotificationContext $context,
        NotificationDefinition $definition,
        ResolvedPreference $preference,
    ): ?bool {
        return $this->enabled;
    }
}

final class DenyingFeatureContextAuthorizer implements NotificationContextAuthorizer
{
    public function authorize(object $notifiable, NotificationContext $context): bool
    {
        return false;
    }
}

final class DenyingFeatureContextPolicyAuthorizer implements NotificationContextPolicyAuthorizer
{
    public function authorize(object $administrator, NotificationContext $context): bool
    {
        return false;
    }
}

final class TestUser extends Model
{
    use HasNotificationPreferences, Notifiable;

    protected $table = 'users';

    protected $guarded = [];
}
