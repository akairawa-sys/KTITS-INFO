<?php
declare(strict_types=1);

return [
    'interval_minutes' => max(1, (int)(getenv('KTITS_SYNC_INTERVAL_MINUTES') ?: 15)),
    'timezone' => getenv('KTITS_SYNC_TIMEZONE') ?: 'Europe/Moscow',
    'http' => [
        'connect_timeout' => max(1, (int)(getenv('KTITS_SYNC_CONNECT_TIMEOUT') ?: 5)),
        'timeout' => max(1, (int)(getenv('KTITS_SYNC_TIMEOUT') ?: 20)),
        'max_retries' => max(0, (int)(getenv('KTITS_SYNC_MAX_RETRIES') ?: 3)),
        'request_delay_ms' => max(0, (int)(getenv('KTITS_SYNC_REQUEST_DELAY_MS') ?: 250)),
    ],
    'sources' => [
        [
            'code' => 'telegram_icc_ktitc',
            'platform' => 'telegram',
            'name' => 'ИЦК КТИТС — Telegram',
            'channel_url' => 'https://t.me/ICC_KTITC',
            'channel_id' => getenv('TELEGRAM_ICC_KTITC_CHAT_ID') ?: '',
            'token_env' => 'TELEGRAM_BOT_TOKEN',
            'api_base' => 'https://api.telegram.org',
        ],
        [
            'code' => 'telegram_so_mck',
            'platform' => 'telegram',
            'name' => 'СО МЦК — Telegram',
            'channel_url' => 'https://t.me/SO_mck',
            'channel_id' => getenv('TELEGRAM_SO_MCK_CHAT_ID') ?: '',
            'token_env' => 'TELEGRAM_BOT_TOKEN',
            'api_base' => 'https://api.telegram.org',
        ],
        [
            'code' => 'max_gos',
            'platform' => 'max',
            'name' => 'МЦК-КТИТС — MAX',
            'channel_url' => 'https://max.ru/id1660014523_gos',
            'channel_id' => getenv('MAX_CHANNEL_ID') ?: '',
            'token_env' => 'MAX_BOT_TOKEN',
            'api_base' => 'https://platform-api2.max.ru',
        ],
    ],
];
