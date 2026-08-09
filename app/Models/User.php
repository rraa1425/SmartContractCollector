<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Rules\PasswordPolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Validation\Rules\Password;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    public const ROLE_ADMIN = 'admin';

    public const ROLE_MEMBER = 'member';

    public const ROLE_VIEWER = 'viewer';

    /**
     * @var list<string>
     */
    public const ROLES = [self::ROLE_ADMIN, self::ROLE_MEMBER, self::ROLE_VIEWER];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'is_admin',
        'role',
        'is_active',
        'is_reviewer',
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
            'is_admin' => 'boolean',
            'is_active' => 'boolean',
            'is_reviewer' => 'boolean',
        ];
    }

    /**
     * Whenever `role` is explicitly assigned (on create or update),
     * `is_admin` is derived from it automatically so the two columns can
     * never disagree. `is_admin` remains the field actually checked by
     * EnsureUserIsAdmin — this keeps every existing admin-gated route and
     * test working unchanged while `role` becomes the single place that
     * decides admin status going forward.
     */
    protected static function booted(): void
    {
        static::saving(function (User $user) {
            if ($user->isDirty('role')) {
                $user->is_admin = $user->role === self::ROLE_ADMIN;
            }
        });
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN || (bool) $this->is_admin;
    }

    /**
     * Whether this user currently passes every check EnsureUserIsAdmin
     * enforces server-side (authenticated, active, admin) — the single
     * source of truth for whether admin-only UI (e.g. the permanent-delete
     * button) should render. Kept here, next to isAdmin(), specifically so
     * a view can never drift out of sync with the middleware by checking
     * isAdmin() alone and forgetting is_active.
     */
    public function isActiveAdmin(): bool
    {
        return (bool) $this->is_active && $this->isAdmin();
    }

    /**
     * How many users currently hold the admin role. Used to prevent the
     * last remaining admin from being demoted.
     */
    public static function adminCount(): int
    {
        return static::query()->where('role', self::ROLE_ADMIN)->count();
    }

    /**
     * Whether this user is the only admin left in the system.
     */
    public function isLastAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN && static::adminCount() <= 1;
    }

    /**
     * Whether this user may adjudicate a Phase 2 App\Models\
     * ConflictQueueItem (Phase 2 batch 6, section 6.3: "admin يدير
     * workflow؛ member يمكن تعيينه reviewer إذا كانت لديه permission
     * جديدة؛ viewer عرض فقط"). An admin always may (workflow owner); a
     * member may only if explicitly granted is_reviewer; a viewer never
     * may, regardless of is_reviewer.
     */
    public function canAdjudicate(): bool
    {
        if (! $this->is_active) {
            return false;
        }

        return $this->isAdmin() || ($this->role === self::ROLE_MEMBER && (bool) $this->is_reviewer);
    }

    /**
     * Whether this user may manage the adjudication workflow itself:
     * assigning reviewers, and — critically — reopening/overriding an
     * already-finalized decision (always supervisor-only, per section 6.2
     * rule 7). Identical to isActiveAdmin() today, but kept as its own
     * named method so the Conflict Queue UI/controllers never couple
     * themselves to the general admin check by accident.
     */
    public function canManageAdjudicationWorkflow(): bool
    {
        return $this->isActiveAdmin();
    }

    /**
     * The single, shared password-strength rule used everywhere a password
     * is set (admin:create, my-account, an admin resetting a member's
     * password, and the team join-link registration form). This simply
     * delegates to App\Rules\PasswordPolicy, the actual centralized
     * source of the policy — kept here too so every existing call site
     * (User::passwordRule()) keeps working unchanged.
     */
    public static function passwordRule(): Password
    {
        return PasswordPolicy::rule();
    }
}
