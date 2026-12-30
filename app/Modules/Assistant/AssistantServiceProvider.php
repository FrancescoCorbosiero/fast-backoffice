<?php

declare(strict_types=1);

namespace App\Modules\Assistant;

use App\Modules\Assistant\Console\DisconnectCommand;
use App\Modules\Assistant\Console\GenerateKeysCommand;
use App\Modules\Assistant\Http\MarkAssistantChannel;
use App\Modules\Assistant\Mcp\BackofficeServer;
use App\Support\ModuleServiceProvider;
use Carbon\CarbonInterval;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Passport\Http\Middleware\CheckToken;
use Laravel\Passport\Passport;

class AssistantServiceProvider extends ModuleServiceProvider
{
    protected function moduleName(): string
    {
        return 'Assistant';
    }

    public function register(): void
    {
        parent::register();

        Passport::$deviceCodeGrantEnabled = false;

        if (! $this->isEnabled()) {
            Passport::ignoreRoutes();
        }
    }

    public function boot(): void
    {
        parent::boot();

        // Claude renews the access token by itself; after 60 days unused it asks to sign in again.
        Passport::tokensExpireIn(CarbonInterval::hour());
        Passport::refreshTokensExpireIn(CarbonInterval::days(60));
        Passport::authorizationView('assistant.authorize');

        if ($this->app->runningInConsole()) {
            $this->commands([GenerateKeysCommand::class, DisconnectCommand::class]);
        }

        if ($this->isEnabled()) {
            // Passport asks for the login with this exception, which would look for a "login" route.
            AuthenticationException::redirectUsing(fn (): string => route('filament.admin.auth.login'));

            // Anyone can call the registration: it only takes Claude's callback, and not without limit.
            Route::middleware('throttle:60,1')->group(function (): void {
                Mcp::oauthRoutes();
            });
            Mcp::web('/mcp', BackofficeServer::class)
                ->middleware(['throttle:120,1', 'auth:api', CheckToken::using('mcp:use'), MarkAssistantChannel::class])
                ->name('assistant.mcp');
        }
    }

    private function isEnabled(): bool
    {
        return config('assistant.enabled') === true;
    }
}
