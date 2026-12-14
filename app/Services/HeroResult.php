<?php

namespace App\Services;

/** Only validated successes have data. Keep private link fields out of routine JSON serialization. */
final readonly class HeroResult
{
    public function __construct(
        public ?HeroError $error,
        public ?int $status = null,
        public ?int $retryAfter = null,
        private ?array $data = null,
    ) {}

    public function data(): ?array
    {
        return $this->data;
    }
}
