<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

class VerifyMailchimp extends Command
{
    protected $signature = 'setup:verify-mailchimp';

    protected $description = 'Check Mailchimp Marketing API credentials with a read-only ping';

    public function handle(): int
    {
        if ($this->laravel->environment('stage')) {
            $this->error('Mailchimp credential checks are disabled on Stage.');

            return self::FAILURE;
        }

        $key = config('services.mailchimp.api_key');
        $prefix = config('services.mailchimp.server_prefix');

        if (! is_string($key) || trim($key) === ''
            || ! is_string($prefix) || ! preg_match('/\Aus[0-9]+\z/', $prefix)) {
            $this->error('Mailchimp credential check failed. Missing or invalid configuration.');

            return self::FAILURE;
        }

        try {
            $response = Http::withToken($key)->acceptJson()
                ->connectTimeout(3)->timeout(5)->withoutRedirecting()
                ->get("https://{$prefix}.api.mailchimp.com/3.0/ping");
        } catch (Throwable) {
            $this->error('Mailchimp credential check failed. No HTTP response.');

            return self::FAILURE;
        }

        $status = $response->status();
        if ($status !== 200) {
            $this->error("Mailchimp credential check failed (HTTP {$status}).");

            return self::FAILURE;
        }

        $this->info('Mailchimp credential check passed (HTTP 200).');

        return self::SUCCESS;
    }
}
