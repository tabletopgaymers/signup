<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

#[Fillable(['name', 'email', 'password', 'microsoft_tenant_id', 'microsoft_object_id', 'microsoft_test_email'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_convention_manager' => 'boolean',
        ];
    }

    #[Scope]
    protected function officers(Builder $query): void
    {
        $query->where(function (Builder $officers): void {
            $officers->where(fn (Builder $real) => $real->whereNull('microsoft_test_email')
                ->where('microsoft_tenant_id', strtolower((string) config('services.microsoft.tenant')))
                ->whereNotNull('microsoft_object_id'));

            if (self::microsoftTestModeEnabled()) {
                $officers->orWhereNotNull('microsoft_test_email');
            }
        });
    }

    /** Read the server-side mode for both the sign-in gate and existing stub sessions. */
    public static function microsoftTestModeEnabled(): bool
    {
        return config('services.microsoft.test_mode') === true;
    }

    public function isMicrosoftTestUser(): bool
    {
        return $this->microsoft_test_email !== null;
    }

    public function isOfficer(): bool
    {
        if ($this->isMicrosoftTestUser()) {
            return self::microsoftTestModeEnabled();
        }

        $tenant = config('services.microsoft.tenant');

        return is_string($tenant) && Str::isUuid($tenant)
            && $this->microsoft_tenant_id === strtolower($tenant)
            && is_string($this->microsoft_object_id) && Str::isUuid($this->microsoft_object_id);
    }

    public function isFixedAdministrator(): bool
    {
        return ! $this->isMicrosoftTestUser() && $this->isOfficer()
            && $this->microsoft_tenant_id === strtolower((string) config('services.microsoft.bootstrap_tenant_id'))
            && $this->microsoft_object_id === strtolower((string) config('services.microsoft.bootstrap_object_id'));
    }

    public function isConventionManager(): bool
    {
        return $this->isOfficer() && ($this->isFixedAdministrator() || $this->is_convention_manager);
    }
}
