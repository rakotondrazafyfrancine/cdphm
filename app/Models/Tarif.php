<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Tarif extends Model
{
    /**
     * Tarifs modifiables depuis l'interface : tunnel (congélation) et chambre (stock).
     * Un nouveau montant ne vaut que pour les nouvelles entrées : chaque lot garde le tarif de son entrée.
     */
    public const CHAMBRE_CRUSTACES = 'Chambre langouste/crabe';

    public const DESIGNATIONS_GEREES = ['Tunnel', 'Chambre', self::CHAMBRE_CRUSTACES];

    public function getLibelleAttribute(): string
    {
        return match ($this->designation) {
            'Tunnel' => 'Congélation',
            'Chambre' => 'Stock (autres produits)',
            self::CHAMBRE_CRUSTACES => 'Stock langouste et crabe',
            default => (string) $this->designation,
        };
    }

    protected $fillable = [
        'categorie',    // congelation, transport, transport_ville, location
        'type',         // avec_go, sans_go, null
        'designation',  // Nom du tarif
        'montant',      // Valeur en Ar
        'details'       // JSON pour infos supplémentaires
    ];

    protected $casts = [
        'details' => 'array',
        'montant' => 'decimal:2'
    ];

    // Scopes
    public function scopeCategorie($query, $categorie)
    {
        return $query->where('categorie', $categorie);
    }

    public function scopeType($query, $type)
    {
        return $query->where('type', $type);
    }
}
