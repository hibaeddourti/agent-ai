<?php

return [
    'justel' => [
        'base_url' => env('JUSTEL_BASE_URL', 'https://www.ejustice.just.fgov.be'),
        'user_agent' => env('JUSTEL_USER_AGENT', 'FlugiaBelgianAIAgent/1.0 (+'.env('BELGIAN_AI_CONTACT_EMAIL', 'admin@example.com').')'),
    ],
    'juportal' => [
        'base_url' => env('JUPORTAL_BASE_URL', 'https://juportal.be'),
        'user_agent' => env('JUPORTAL_USER_AGENT', 'FlugiaBelgianAIAgent/1.0 (+'.env('BELGIAN_AI_CONTACT_EMAIL', 'admin@example.com').')'),
        'minimum_relevance' => (float) env('JUPORTAL_SEARCH_MIN_RELEVANCE', 0.68),
    ],
    'search' => [
        'minimum_relevance' => (float) env('LEGAL_SEARCH_MIN_RELEVANCE', 0.65),
        'provisional_minimum_relevance' => (float) env('LEGAL_PROVISIONAL_MIN_RELEVANCE', 0.50),
    ],
    'on_demand' => [
        'enabled' => (bool) env('LEGAL_ON_DEMAND_IMPORT', true),
        'embedding_delay' => (int) env('LEGAL_ON_DEMAND_EMBEDDING_DELAY', 750),
        'quota_retry_seconds' => (int) env('LEGAL_ON_DEMAND_QUOTA_RETRY_SECONDS', 3600),
    ],
];
