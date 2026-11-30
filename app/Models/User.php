<?php

namespace App\Models;

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements FilamentUser
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'role',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'staff_mfa_secret',
        'staff_mfa_version',
        'staff_mfa_last_step',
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
            'staff_mfa_secret' => 'encrypted',
            'staff_mfa_last_step' => 'integer',
        ];
    }

    /**
     * Access control for Filament Admin Panel.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'admin' && $this->isStaff();
    }

    public function isStaff(): bool
    {
        return $this->role === 'admin' && in_array($this->staff_scope, [null, 'fulfillment'], true);
    }

    public function isFulfillmentStaff(): bool
    {
        return $this->role === 'admin' && $this->staff_scope === 'fulfillment';
    }

    public function isStoreOwner(): bool
    {
        return $this->role === 'admin' && $this->staff_scope === null;
    }

    public function canManagePayments(): bool
    {
        return $this->isStoreOwner();
    }

    /**
     * Orders placed by the user.
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Saved customer measurements.
     */
    public function customerMeasurements(): HasMany
    {
        return $this->hasMany(CustomerMeasurement::class);
    }

    /**
     * Customer wishlist entries.
     */
    public function wishlists(): HasMany
    {
        return $this->hasMany(Wishlist::class);
    }

    /**
     * Wishlist products.
     */
    public function wishlistProducts(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'wishlists')->withTimestamps();
    }

    /**
     * Saved shipping addresses.
     */
    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class);
    }

    /**
     * Product reviews by this user.
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(ProductReview::class);
    }
}
