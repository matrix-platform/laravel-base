<?php //>

use MatrixPlatform\Models\MailLog;
use MatrixPlatform\Models\Member;
use MatrixPlatform\Models\PushLog;
use MatrixPlatform\Models\SmsLog;
use MatrixPlatform\Models\TelegramLog;
use MatrixPlatform\Models\Vendor;

return [

    'admin-api-encryption' => true,

    'admin-api-prefix' => 'admin',

    'admin-captcha-provider' => 'captcha-none',

    'admin-menus' => 'base',

    'api-encryption' => false,

    'api-prefix' => 'api',

    'date-format' => 'Y-m-d',

    'datetime-format' => 'Y-m-d H:i:s',

    'directory-permission' => null,

    'drive-disk' => 'local',

    'export-disk' => 'local',

    'export-queue' => true,

    'export-retention-days' => 7,

    'export-sync-limit' => 10000,

    'file-private-disk' => 'local',

    'file-public-disk' => 'public',

    'geolocation-disk' => 'local',

    'geolocation-provider' => 'ip2location-bin',

    'locales' => 'tw en',

    'member-model' => Member::class,

    'messaging' => [
        'channels' => [
            'mail' => ['model' => MailLog::class, 'queue' => 'messaging-mail'],
            'push' => ['model' => PushLog::class, 'queue' => 'messaging-push'],
            'sms' => ['model' => SmsLog::class, 'queue' => 'messaging-sms'],
            'telegram' => ['model' => TelegramLog::class, 'queue' => 'messaging-telegram'],
        ],
    ],

    'packages' => 'app base',

    'passkey-rp-id' => null,

    'public-cfg' => [],

    'public-i18n' => [],

    'resource-cache-enabled' => false,

    'resource-cache-store' => null,

    'resource-cfg' => [],

    'resource-i18n' => [],

    'resource-i18n-menu' => [],

    'resource-i18n-model' => [],

    'resource-i18n-options' => [],

    'resource-i18n-template' => [],

    'resource-locales' => [],

    'thumbnail-quality' => 80,

    'thumbnail-sizes' => [
        'icon' => 64,
        'thumb' => 256,
    ],

    'translation-provider' => 'google-translate',

    'units' => false,

    'variants' => [],

    'vendor-api-encryption' => true,

    'vendor-api-prefix' => 'vendor',

    'vendor-model' => Vendor::class,

    'webpush-hosts' => ['fcm.googleapis.com', '*.push.services.mozilla.com', 'web.push.apple.com', '*.notify.windows.com'],

];
