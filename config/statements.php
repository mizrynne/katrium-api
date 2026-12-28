<?php

return [
    // Container disks are ephemeral: production uses the Supabase Storage S3 disk. Set STATEMENTS_DISK=local for local dev only.
    'disk' => env('STATEMENTS_DISK', 'statements'),
    'url_ttl_minutes' => (int) env('STATEMENTS_URL_TTL', 10),
    'max_email_bytes' => (int) env('STATEMENTS_MAX_EMAIL_BYTES', 30 * 1024 * 1024),
    'paper' => 'A4',
    'logo' => resource_path('statements/km-logo.png'),   // optional; skipped when missing

    'channels' => [
        'direct' => 'FB Page Bookings',
        'walk_in' => 'Walk-In',
        'airbnb' => 'Airbnb',
        'booking' => 'Booking.com',
        'agoda' => 'Agoda',
        'expedia' => 'Expedia',
        'trip' => 'Trip.com',
        'traveloka' => 'Traveloka',
        'vrbo' => 'Vrbo',
        'tiket' => 'Tiket.com',
        'hometogo' => 'HomeToGo',
        'ota' => 'Other OTA',
        'unassigned' => 'Other',
    ],
    // Printed even at ₱0.00 (your PDFs always show both lines).
    'always_show_channels' => ['airbnb', 'direct'],

    // Printed name when several categories share one statement line.
    'lines' => ['misc' => 'Miscellaneous'],
    'addback_labels' => ['prorated-dues' => 'PLUS: Prorated Association Dues'],
];