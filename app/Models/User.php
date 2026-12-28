<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'farm_id',
        'enterprise_id',
        'toutes_fermes',
        'role',
        'acces_pointage',
        'acces_stock',
        'acces_technique',
        'acces_irrigation',
        'acces_achats',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'notifications_push_off' => 'array',
        'email_verified_at' => 'datetime',
        'guide_vu_at' => 'datetime',
        'toutes_fermes' => 'boolean',
    ];

    /** Access to a domain (pointage, stock, technique, irrigation): none, read and export, or everything. */
    public const NIVEAUX = ['aucun', 'consultation', 'saisie'];

    public function farm()
    {
        return $this->belongsTo(Farm::class);
    }

    public function enterprise()
    {
        return $this->belongsTo(Enterprise::class);
    }

    /** A direction account's farms, when it doesn't read them all (toutes_fermes). */
    public function fermesDirection()
    {
        return $this->belongsToMany(Farm::class, 'direction_fermes')->withTimestamps();
    }

    /**
     * Whoever has no farm of their own and works in one picked for the session (the active farm):
     * the super_admin, and the group's direction (read only, its own farms).
     */
    public function choisitSaFerme(): bool
    {
        return in_array($this->role, ['super_admin', 'direction'], true);
    }

    /** The farms this account may open as its active farm: every one, or a direction's own. */
    public function fermesLisiblesIds(): array
    {
        if ($this->role === 'super_admin' || ($this->role === 'direction' && $this->toutes_fermes)) {
            return Farm::pluck('id')->all();
        }

        return $this->role === 'direction' ? $this->fermesDirection()->pluck('farms.id')->all() : array_filter([$this->farm_id]);
    }

    /**
     * This account's level on a domain ('pointage', 'stock', 'technique' — the treatment orders and
     * irrigation — 'irrigation', the irrigators' sheets only, or 'achats', the responsable d'achat's bills, suppliers and contracted companies): users.acces_<domain>, whatever the role — the role only says who it is (responsable or not). A
     * super_admin has saisie everywhere; the direction reads at most, whatever is stored.
     */
    public function acces(string $domaine): string
    {
        if ($this->role === 'super_admin') {
            return 'saisie';
        }
        $niveau = $this->{'acces_'.$domaine} ?? 'aucun';

        return $this->role === 'direction' && $niveau === 'saisie' ? 'consultation' : $niveau;
    }

    public function peutConsulter(string $domaine): bool
    {
        return $this->acces($domaine) !== 'aucun';
    }

    public function peutSaisir(string $domaine): bool
    {
        return $this->acces($domaine) === 'saisie';
    }

    /**
     * Whether this account sees what the stock costs (purchase prices, CUMP, values, the cost of a
     * sortie or a fill-up, maintenance and rental prices): the responsable d'achat's business, so
     * whoever reads Achats, plus the super_admin, the responsable and the direction. The magasinier
     * works in quantities — the MasquerPrix middleware takes the money out of what Stock sends it.
     */
    public function voitPrix(): bool
    {
        return in_array($this->role, ['super_admin', 'farm_manager', 'direction'], true) || $this->peutConsulter('achats');
    }

    public function canAccessPointage(): bool
    {
        return $this->peutConsulter('pointage');
    }

    public function canAccessStock(): bool
    {
        return $this->peutConsulter('stock');
    }
}
