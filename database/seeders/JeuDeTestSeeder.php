<?php

namespace Database\Seeders;

use App\Models\ChambreFroide;
use App\Models\Client;
use App\Models\ClientProduit;
use App\Models\Journal;
use App\Models\Lot;
use App\Models\Tunnel;
use App\Models\User;
use App\Services\DocumentsArchives;
use App\Services\Sorties;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Jeu de test de juillet à septembre 2026, créé avec les vraies fonctions de l'application
 * (entrées, bons de sortie, paiements, confirmations). Les numéros des lots partent de LOT-0001.
 *
 * Les bons d'entrée, bons de sortie et factures sont archivés, et le journal d'activité est rempli, avec les dates simulées.
 * Attention : vide d'abord les lots, sorties, archives, journal et notifications. Les clients sont conservés.
 * Utilisation : php artisan db:seed --class=JeuDeTestSeeder
 */
class JeuDeTestSeeder extends Seeder
{
    private const FIN = '2026-09-30 12:00:00';

    /** @var array<int, array{0: Carbon, 1: \Closure}> sorties à faire, rangées par date */
    private array $aFaire = [];

    private int $dernierJournal = 0;

    public function run(): void
    {
        mt_srand(2026);
        auth()->login(User::first());

        Schema::disableForeignKeyConstraints();
        foreach (['sorties_tunnel', 'sorties_chambre', 'lots', 'archives_documents', 'journaux', 'notifications'] as $t) {
            DB::table($t)->truncate();
        }
        Schema::enableForeignKeyConstraints();
        Tunnel::query()->update(['demarre_le' => null]);

        $fin = Carbon::parse(self::FIN);
        $clients = Client::all()->all();   // les clients existants sont conservés

        // jours ouvrables (sans dimanche), du 1er juillet au 30 septembre
        $jours = [];
        for ($d = Carbon::parse('2026-07-01'); $d->lte(Carbon::parse('2026-09-30')); $d->addDay()) {
            if (! $d->isSunday()) {
                $jours[] = $d->copy();
            }
        }

        $arrivees = [];
        foreach ($jours as $jour) {
            $n = $this->tirer([0 => 30, 1 => 45, 2 => 25]);
            for ($k = 0; $k < $n; $k++) {
                $arrivees[] = $jour->copy()->setTime(mt_rand(8, 15), mt_rand(0, 59));
            }
        }
        // les deux dernières arrivées : des lots encore en tunnel pour la démonstration
        $arrivees[] = Carbon::parse('2026-09-29 15:10');
        $arrivees[] = Carbon::parse('2026-09-30 08:40');
        usort($arrivees, fn ($a, $b) => $a <=> $b);

        foreach ($arrivees as $i => $quand) {
            $this->faireSorties($quand, $fin);
            Carbon::setTestNow($quand);
            $this->arrivee($clients[array_rand($clients)], $quand, $fin, forceTunnel: $quand->gte(Carbon::parse('2026-09-29')));
        }
        $this->faireSorties($fin, $fin);

        $this->journalDesConnexions($jours);

        Carbon::setTestNow();
        Tunnel::query()->update(['demarre_le' => null]);
        DB::table('notifications')->truncate();
    }

    private function arrivee(Client $client, Carbon $quand, Carbon $fin, bool $forceTunnel): void
    {
        $reference = 'E' . strtoupper(Str::random(8));
        $nb = $this->tirer([1 => 62, 2 => 28, 3 => 10]);
        $ids = [];

        for ($k = 0; $k < $nb; $k++) {
            [$espece, $min, $max] = $this->espece();
            $poids = round(mt_rand($min * 10, $max * 10) / 10, 1);
            $crustace = Lot::estCrustace($espece);
            $chambre = ! $forceTunnel && mt_rand(1, 100) <= ($crustace ? 90 : 42);

            $lot = new Lot();
            $lot->client_id = $client->id;
            $lot->entree_ref = $reference;
            $lot->espece = $espece;
            $lot->poids_entree = $poids;

            if ($chambre) {
                $lot->chambre_id = ChambreFroide::inRandomOrder()->whereIn('id', [1, 2, 3])->value('id');
                $lot->statut = 'en_stock';
                $lot->date_entree_chambre = $quand->copy();
                $lot->poids_restant = $poids;
                $lot->tarif_applique = Lot::tarifChambre($espece);
            } else {
                $lot->tunnel_id = $this->tunnelMoinsCharge();
                $lot->statut = 'en_congelation';
                $lot->tarif_applique = Lot::tarifTunnel();
                $lot->montant_tunnel = $poids * $lot->tarif_applique;
            }
            $lot->save();
            ClientProduit::firstOrCreate(['client_id' => $client->id, 'nom' => $espece]);

            $ids[] = $lot->id;
            $this->programmer($lot->id, $chambre, $quand);
        }
        $this->dater();

        // le bon d'entrée est imprimé (donc archivé) presque à chaque arrivée
        if (mt_rand(1, 100) <= 92) {
            Carbon::setTestNow($quand->copy()->addMinutes(mt_rand(5, 15)));
            DocumentsArchives::bonEntree(Lot::with(['client', 'chambre', 'tunnel'])->whereIn('id', $ids)->get(), 'entree:' . $reference);
        }
    }

    private function programmer(int $lotId, bool $chambre, Carbon $arrivee): void
    {
        if (! $chambre) {
            $this->ajouter($arrivee->copy()->addDays(mt_rand(1, 3))->setTime(mt_rand(8, 16), mt_rand(0, 59)), fn () => $this->sortirTunnel($lotId));

            return;
        }
        $quand = $arrivee->copy()->addDays(mt_rand(12, 75))->setTime(mt_rand(8, 16), mt_rand(0, 59));
        if (mt_rand(1, 100) <= 35) {
            // sortie partielle, puis sortie du reste plus tard
            $this->ajouter($quand, fn () => $this->sortirChambre($lotId, partielle: true));
            $quand = $quand->copy()->addDays(mt_rand(10, 50))->setTime(mt_rand(8, 16), mt_rand(0, 59));
        }
        $this->ajouter($quand, fn () => $this->sortirChambre($lotId, partielle: false));
    }

    private function ajouter(Carbon $quand, \Closure $action): void
    {
        $this->aFaire[] = [$quand, $action];
    }

    private function faireSorties(Carbon $jusqua, Carbon $fin): void
    {
        usort($this->aFaire, fn ($a, $b) => $a[0] <=> $b[0]);
        while ($this->aFaire && $this->aFaire[0][0]->lte($jusqua) && $this->aFaire[0][0]->lte($fin)) {
            [$quand, $action] = array_shift($this->aFaire);
            Carbon::setTestNow($quand);
            $action();
            usort($this->aFaire, fn ($a, $b) => $a[0] <=> $b[0]);
        }
    }

    private function sortirTunnel(int $lotId): void
    {
        $lot = Lot::find($lotId);
        if (! $lot || $lot->statut !== 'en_congelation') {
            return;
        }
        // contre-pesée : le plus souvent le même poids, parfois un petit écart
        $poids = (float) $lot->poids_entree;
        if (mt_rand(1, 100) <= 25) {
            $poids = round($poids * (1 + mt_rand(-20, 15) / 1000), 1);
        }
        $sortie = Sorties::sortirTunnel($lot, $poids);
        $this->dater();
        DocumentsArchives::bonSortie(collect(), collect([$sortie->fresh()]));

        Carbon::setTestNow(Carbon::now()->addMinutes(25));      // passage à la caisse
        $sortie->update(['statut' => Sorties::PAYE]);
        $this->dater();
        DocumentsArchives::facture(collect(), collect([$sortie->fresh()]));

        Carbon::setTestNow(Carbon::now()->addMinutes(20));      // remise des produits
        Sorties::confirmerTunnel($sortie->fresh());
        $this->dater();
    }

    private function sortirChambre(int $lotId, bool $partielle): void
    {
        $lot = Lot::find($lotId);
        if (! $lot || $lot->statut !== 'en_stock') {
            return;
        }
        $dispo = (float) ($lot->poids_restant ?? $lot->poids_entree);
        $poids = $partielle ? round($dispo * mt_rand(30, 60) / 100, 1) : $dispo;
        if ($poids <= 0) {
            return;
        }
        $sortie = Sorties::sortirChambre($lot, $poids);
        $this->dater();
        DocumentsArchives::bonSortie(collect([$sortie->fresh()]), collect());

        Carbon::setTestNow(Carbon::now()->addMinutes(25));
        $sortie->update(['statut' => Sorties::PAYE]);
        $this->dater();
        DocumentsArchives::facture(collect([$sortie->fresh()]), collect());

        Carbon::setTestNow(Carbon::now()->addMinutes(20));
        Sorties::confirmerChambre($sortie->fresh());
        $this->dater();
    }

    /** Les lignes de journal créées depuis la dernière fois prennent la date simulée (la base met sinon la date réelle). */
    private function dater(): void
    {
        DB::table('journaux')->where('id', '>', $this->dernierJournal)
            ->update(['created_at' => Carbon::now(), 'ip' => '127.0.0.1']);
        $this->dernierJournal = (int) DB::table('journaux')->max('id');
    }

    /** Une connexion le matin et une déconnexion le soir, chaque jour ouvrable ; quelques mots de passe oubliés. */
    private function journalDesConnexions(array $jours): void
    {
        $user = User::first();
        foreach ($jours as $jour) {
            foreach ([['connexion', 'Connexion de ', 7, 45], ['deconnexion', 'Déconnexion de ', 16, 30]] as [$action, $texte, $h, $m]) {
                Journal::create([
                    'user_id' => $user->id, 'user_pseudo' => $user->pseudo, 'action' => $action,
                    'description' => $texte . $user->pseudo, 'ip' => '127.0.0.1',
                    'created_at' => $jour->copy()->setTime($h, $m + mt_rand(0, 40), mt_rand(0, 59)),
                ]);
            }
        }
        foreach (['2026-07-14 07:52:10', '2026-08-19 08:03:41', '2026-09-08 07:49:25'] as $quand) {
            Journal::create([
                'user_id' => null, 'user_pseudo' => $user->pseudo, 'action' => 'echec_connexion',
                'description' => 'Échec de connexion (' . $user->pseudo . ')', 'ip' => '127.0.0.1', 'created_at' => $quand,
            ]);
        }
    }

    private function tunnelMoinsCharge(): int
    {
        return Tunnel::orderBy('id')->get()
            ->sortBy(fn ($t) => (float) Lot::where('tunnel_id', $t->id)->where('statut', 'en_congelation')->sum('poids_entree'))
            ->first()->id;
    }

    /** @return array{0: string, 1: int, 2: int} produit, poids mini et maxi (kg) */
    private function espece(): array
    {
        $liste = [
            ['AP', 100, 600, 38], ['Filet', 20, 200, 22], ['Crevette', 20, 150, 14], ['Tête', 10, 80, 6],
            ['ORITA', 10, 60, 4], ['Calmar', 10, 70, 4], ['Divers', 10, 60, 2], ['Langouste', 15, 80, 6], ['Crabe', 15, 60, 4],
        ];
        $total = array_sum(array_column($liste, 3));
        $tirage = mt_rand(1, $total);
        foreach ($liste as [$nom, $min, $max, $poids]) {
            if (($tirage -= $poids) <= 0) {
                return [$nom, $min, $max];
            }
        }

        return $liste[0];
    }

    /** @param array<int, int> $valeurs valeur => poids */
    private function tirer(array $valeurs): int
    {
        $tirage = mt_rand(1, array_sum($valeurs));
        foreach ($valeurs as $v => $poids) {
            if (($tirage -= $poids) <= 0) {
                return $v;
            }
        }

        return array_key_first($valeurs);
    }
}
