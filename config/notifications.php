<?php

return [
    // Days an in-app notification is kept (default, not an owner decision; never below 30).
    'retention_days' => (int) env('NOTIFICATION_RETENTION_DAYS', 365),
];
