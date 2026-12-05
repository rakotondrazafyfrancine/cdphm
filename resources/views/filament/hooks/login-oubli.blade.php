@if (filament()->hasPasswordReset())
    <p class="cd-oubli"><x-filament::link :href="filament()->getRequestPasswordResetUrl()">Mot de passe oublié ?</x-filament::link></p>
@endif
