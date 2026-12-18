<?php

namespace App\Models;

use App\Features\Group\Services\GroupVisibility;
use App\Support\Currency;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use LogicException;

class Group extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'uuid', 'subscription_id', 'owner_id', 'name',
        'description', 'max_members', 'current_members',
        'price_per_member', 'total_price', 'currency', 'split_type', 'status',
        'visibility', 'renewal_date', 'auto_renew', 'settings',
        'credential_email', 'credential_password', 'credential_notes',
        'tier', 'invite_token', 'access_mode',
    ];

    /**
     * Jamais dans une sérialisation JSON ou Inertia : les identifiants sont
     * déchiffrés à la lecture (cast encrypted) et le jeton donne accès au groupe.
     * Les points d'accès qui en ont besoin les lisent explicitement.
     */
    protected $hidden = [
        'credential_email', 'credential_password', 'credential_notes', 'invite_token',
    ];

    protected function casts(): array
    {
        return [
            'price_per_member' => 'integer',
            'total_price' => 'integer',
            'auto_renew' => 'boolean',
            'renewal_date' => 'date',
            'settings' => 'array',
            'credential_email' => 'encrypted',
            'credential_password' => 'encrypted',
            'credential_notes' => 'encrypted',
        ];
    }

    protected function visibility(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => GroupVisibility::normalize($value),
            set: fn (?string $value) => GroupVisibility::normalize($value),
        );
    }

    protected static function booted(): void
    {
        static::creating(function (Group $group) {
            $group->uuid ??= Str::uuid();
            $group->currency = Currency::normalize($group->currency ?? $group->subscription->currency);
            $group->access_mode ??= $group->subscription->access_mode ?? 'credentials';
        });

        static::updating(function (Group $group): void {
            if ($group->isDirty('currency')) {
                throw new LogicException('La devise d’un groupe publié ne peut pas être modifiée.');
            }
            if ($group->isDirty('access_mode')) {
                throw new LogicException('Le mode d’accès d’un groupe publié ne peut pas être modifié.');
            }
        });
    }

    public function getPriceInDollarsAttribute(): float
    {
        return $this->price_per_member / 100;
    }

    public function isFull(): bool
    {
        return $this->current_members >= $this->max_members;
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(GroupMember::class);
    }

    public function activeMembers(): HasMany
    {
        return $this->hasMany(GroupMember::class)->where('status', 'active');
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function stripePrice(): HasOne
    {
        return $this->hasOne(StripePrice::class);
    }

    public function calculateCurrentPricePerMember(): int
    {
        $activeMembers = $this->members()->where('status', 'active')->count();

        if ($activeMembers === 0) {
            return $this->total_price;
        }

        return (int) round($this->total_price / $activeMembers);
    }

    /**
     * Prix par membre tel qu'il sera APRÈS qu'un nouveau membre ait rejoint -
     * à utiliser pour tout affichage destiné à quelqu'un qui n'a pas encore
     * rejoint le groupe (page d'invitation, liste publique des groupes).
     * Ne pas confondre avec calculateCurrentPricePerMember(), qui reflète le
     * prix réel des membres déjà présents (gains du propriétaire, etc.).
     */
    public function calculatePricePerMemberIfJoined(): int
    {
        $activeMembers = $this->members()->where('status', 'active')->count();

        return (int) round($this->total_price / ($activeMembers + 1));
    }

    public function calculateOwnerNetEarnings(): int
    {
        $pricePerMember = $this->calculateCurrentPricePerMember();
        $payingMembers = $this->members()->where('status', 'active')->where('role', 'member')->count();

        return $pricePerMember * $payingMembers;
    }
}
