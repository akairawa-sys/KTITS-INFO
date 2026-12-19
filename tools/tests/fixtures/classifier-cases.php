<?php
declare(strict_types=1);

return [
    'past_report' => [
        'now' => '2026-05-20 12:00:00',
        'text' => '18 мая 2026 в актовом зале состоялся концерт. Место: актовый зал.',
        'expected' => [
            'material_type' => 'news',
            'event_status' => 'completed',
            'event_date' => '2026-05-18',
            'event_end_date' => null,
            'place' => 'актовый зал',
        ],
    ],
    'future_announcement' => [
        'now' => '2026-05-20 12:00:00',
        'text' => '25 мая 2026 в 14:00 приглашаем на концерт. Место: актовый зал. Регистрация: https://example.test/reg. Стоимость: бесплатно',
        'expected' => [
            'material_type' => 'event',
            'event_status' => 'scheduled',
            'event_date' => '2026-05-25',
            'event_time' => '14:00',
            'place' => 'актовый зал',
            'participation' => 'Регистрация: https://example.test/reg',
            'cost' => 'Стоимость: бесплатно',
        ],
    ],
    'past_announcement' => [
        'now' => '2026-05-20 12:00:00',
        'text' => '18 мая 2026 в 14:00 приглашали на семинар. Место: аудитория 210.',
        'expected' => [
            'material_type' => 'event',
            'event_status' => 'completed',
            'event_date' => '2026-05-18',
            'event_time' => '14:00',
        ],
    ],
    'active_exhibition' => [
        'now' => '2026-05-20 12:00:00',
        'text' => 'Выставка студенческих работ открыта с 18 по 25 мая 2026. Место: холл.',
        'expected' => [
            'material_type' => 'event',
            'event_status' => 'scheduled',
            'event_date' => '2026-05-18',
            'event_end_date' => '2026-05-25',
            'place' => 'холл',
        ],
    ],
    'informational_deadline' => [
        'now' => '2026-05-20 12:00:00',
        'text' => 'Срок подачи документов — до 25 мая 2026.',
        'expected' => [
            'material_type' => 'news',
            'event_status' => 'scheduled',
            'event_date' => null,
            'event_end_date' => '2026-05-25',
        ],
    ],
    'postponed_event' => [
        'now' => '2026-05-20 12:00:00',
        'text' => 'Переносится концерт: 25 мая 2026 в 18:00. Регистрация обязательна.',
        'expected' => [
            'material_type' => 'event',
            'event_status' => 'postponed',
            'event_date' => '2026-05-25',
        ],
    ],
    'cancelled_event' => [
        'now' => '2026-05-20 12:00:00',
        'text' => 'Концерт отменён. Приглашаем на другую дату: 25 мая 2026 в 18:00.',
        'expected' => [
            'material_type' => 'event',
            'event_status' => 'cancelled',
            'event_date' => '2026-05-25',
        ],
    ],
    'incomplete_announcement' => [
        'now' => '2026-05-20 12:00:00',
        'text' => 'Приглашаем всех на мастер-класс. Скоро!',
        'expected' => [
            'material_type' => 'review_required',
            'event_date' => null,
        ],
    ],
    'independent_dated_lines' => [
        'now' => '2026-05-20 12:00:00',
        'text' => "25 мая 2026 10:00 — Лекция по истории\n26 мая 2026 12:30 — Семинар по математике",
        'expected_parts' => [
            ['part_index' => 0, 'material_type' => 'event', 'event_date' => '2026-05-25', 'event_time' => '10:00', 'title' => 'Лекция по истории'],
            ['part_index' => 1, 'material_type' => 'event', 'event_date' => '2026-05-26', 'event_time' => '12:30', 'title' => 'Семинар по математике'],
        ],
    ],
    'relative_date_and_free_entry' => [
        'now' => '2026-05-20 12:00:00',
        'text' => 'Завтра в 09:30 состоится день открытых дверей. Вход свободный. Место: главный корпус.',
        'expected' => [
            'material_type' => 'event',
            'event_date' => '2026-05-21',
            'event_time' => '09:30',
            'participation' => 'Вход свободный',
            'cost' => 'Вход свободный',
        ],
    ],
];
