<?php

return [
    // Use the private Tailscale address from the Nexora backend only.
    'base_url' => env('NEXORA_MEMORY_BASE_URL'),
    'api_key' => env('NEXORA_MEMORY_API_KEY'),
    'timeout' => (int) env('NEXORA_MEMORY_TIMEOUT', 20),
];
