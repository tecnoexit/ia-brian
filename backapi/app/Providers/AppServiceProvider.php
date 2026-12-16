<?php

namespace App\Providers;

use App\Models\AgentConversation;
use App\Models\AgentDraft;
use App\Policies\AgentConversationPolicy;
use App\Policies\AgentDraftPolicy;
use App\Services\Agent\ToolRegistry;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\URL; // <-- Importante añadir esto

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Lista blanca de herramientas del agente IA (singleton para que
        // la whitelist sea única y explícita; ver ToolRegistry::make()).
        $this->app->singleton(ToolRegistry::class, fn () => ToolRegistry::make());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Policies de ownership del agente IA (FASE 7).
        Gate::policy(AgentDraft::class, AgentDraftPolicy::class);
        Gate::policy(AgentConversation::class, AgentConversationPolicy::class);

        // Forzamos a Laravel a reconocer su ubicación en producción
        if (config('app.env') === 'production') {
            // Esto hace que Laravel ignore que está en una subcarpeta física
            // y use la URL base de tu .env para generar y comparar rutas.
            URL::forceRootUrl(config('app.url'));
        }
    }
}