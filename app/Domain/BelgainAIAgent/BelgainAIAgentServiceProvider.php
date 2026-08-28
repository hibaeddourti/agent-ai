<?php

namespace App\Domain\BelgainAIAgent;

use App\Domain\BelgainAIAgent\Console\Commands\AuditLawArticles;
use App\Domain\BelgainAIAgent\Console\Commands\CollectAllLegalSources;
use App\Domain\BelgainAIAgent\Console\Commands\CollectJustelLaws;
use App\Domain\BelgainAIAgent\Console\Commands\EmbedLawArticles;
use App\Domain\BelgainAIAgent\Console\Commands\ImportEmploymentLaw;
use App\Domain\BelgainAIAgent\Console\Commands\ImportJuportalDecision;
use Illuminate\Support\ServiceProvider;

class BelgainAIAgentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/Config/belgain_ai_agent.php', 'belgain_ai_agent');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/routes/api.php');

        if ($this->app->runningInConsole()) {
            $this->commands([
                AuditLawArticles::class,
                CollectAllLegalSources::class,
                CollectJustelLaws::class,
                EmbedLawArticles::class,
                ImportEmploymentLaw::class,
                ImportJuportalDecision::class,
            ]);
        }
    }
}
