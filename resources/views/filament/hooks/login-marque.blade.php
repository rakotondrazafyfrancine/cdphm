{{-- page de connexion simple : formulaire centré, fond blanc ; pied de page discret avec l'auteur --}}
<footer class="cd-auteur-pied">
    <span class="cd-auteur-nom">Conçu et développé par {{ config('auteur.nom') }}</span>
    @if (filled(config('auteur.email')))<span class="cd-auteur-info"><x-filament::icon icon="lucide-mail" class="cd-auteur-icone" />{{ config('auteur.email') }}</span>@endif
    @if (filled(config('auteur.telephone')))<span class="cd-auteur-info"><x-filament::icon icon="lucide-phone" class="cd-auteur-icone" />{{ config('auteur.telephone') }}</span>@endif
    @if (filled(config('auteur.adresse')))<span class="cd-auteur-info"><x-filament::icon icon="lucide-map-pin" class="cd-auteur-icone" />{{ config('auteur.adresse') }}</span>@endif
</footer>
