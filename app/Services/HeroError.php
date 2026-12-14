<?php

namespace App\Services;

enum HeroError: string
{
    case Blocked = 'target_blocked';
    case Malformed = 'invalid_response';
    case InvalidRequest = 'invalid_request';
    case InvalidKey = 'invalid_api_key';
    case Conflict = 'request_id_conflict';
    case Reconcile = 'reconciliation_required';
    case Unsupported = 'unsupported_media_type';
    case RateLimited = 'rate_limited';
    case Unavailable = 'temporarily_unavailable';
    case Connection = 'connection_failure';

    public function retryable(): bool
    {
        return in_array($this, [self::RateLimited, self::Unavailable, self::Connection], true);
    }
}
