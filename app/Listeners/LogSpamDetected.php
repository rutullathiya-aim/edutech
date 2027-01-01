<?php

namespace App\Listeners;

use Illuminate\Support\Facades\Log;
use Spatie\Honeypot\Events\SpamDetectedEvent;

class LogSpamDetected
{
    /**
     * Record a blocked bot submission so spam volume can be monitored.
     *
     * Only the IP and the page are logged, never the submitted form data.
     */
    public function handle(SpamDetectedEvent $event): void
    {
        $referer = $event->request->headers->get('referer');

        Log::warning('Spam submission blocked by honeypot.', [
            'ip' => $event->request->ip(),
            'page' => is_string($referer) ? parse_url($referer, PHP_URL_PATH) : null,
        ]);
    }
}
