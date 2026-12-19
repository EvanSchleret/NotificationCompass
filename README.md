# NotificationCompass

NotificationCompass is a Laravel package for managing notification preferences above Laravel's native notification system.

It helps applications decide whether a notification should be sent to a user, through a channel, and in an optional business context. It supports global and context-specific preferences, defaults, opt-in notifications, and mandatory notifications while remaining independent from application-specific domain models.

## Installation

NotificationCompass v2 supports Laravel 12 on PHP 8.2+ and Laravel 13 on PHP 8.3+. Laravel 11 applications can use v1.0.1 until they upgrade.

```bash
composer require evanschleret/notificationcompass
php artisan vendor:publish --tag=notificationcompass-config
php artisan migrate
```

Follow the [first notification guide](https://notificationcompass.evanschleret.ch/docs/getting-started/installation) to register a notification and test opt-in delivery.

## Use the 2.1 settings API

With the weekly digest registered, use a persisted recipient to save a partial update and read the resulting settings.

```php
$manager = $user->notificationPreferences();
$manager->update(['weekly' => ['mail' => true]]);
$settings = $manager->toArray();
```

Pass `false` to mute, `null` to reset or omit a channel to keep its value. Both methods accept an optional context as their last argument. Eloquent applies the batch in a transaction. Run `php artisan notificationcompass:validate` to check registered definitions before deploying.

## Documentation

Read the [NotificationCompass documentation](https://notificationcompass.evanschleret.ch) for installation, concepts, configuration, API reference, and integration guides.

## Contributing

Contributions are welcome. Please read [CONTRIBUTING.md](CONTRIBUTING.md) before opening an issue or pull request.

## Security

Please report vulnerabilities privately. See [SECURITY.md](SECURITY.md) for the reporting process.

## License

NotificationCompass is released under the [MIT License](LICENSE).
