<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\GenerationStatus;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * A new User in memory doesn't load the column default, so set it here too.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_admin' => false,
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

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
            'balance_nano' => 'integer',
            'is_admin' => 'boolean',
        ];
    }

    /**
     * Set only by `php artisan users:make-admin`. Never from the email address: anyone can
     * register an address, or change their email to one, that the operator hasn't claimed yet.
     */
    public function isAdmin(): bool
    {
        return $this->is_admin;
    }

    /**
     * Balance minus the most that unfinished generations could still cost.
     * Never stored: when a generation finishes or fails, its reservation disappears by itself.
     */
    public function availableBalanceNano(): int
    {
        $reserved = (int) $this->generations()
            ->whereIn('status', GenerationStatus::unfinished())
            ->sum('max_nano');

        return $this->balance_nano - $reserved;
    }

    /**
     * @return HasMany<Generation, $this>
     */
    public function generations(): HasMany
    {
        return $this->hasMany(Generation::class);
    }

    /**
     * @return HasMany<CreditTransaction, $this>
     */
    public function creditTransactions(): HasMany
    {
        return $this->hasMany(CreditTransaction::class);
    }
}
