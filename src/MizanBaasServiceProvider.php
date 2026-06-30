<?php

declare(strict_types=1);

namespace MizanCore\BaasLaravel;

use Illuminate\Support\ServiceProvider;
use MizanCore\BaasSdk\MizanBaasClient;

final class MizanBaasServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/mizancore-baas.php', 'mizancore-baas');

        $this->app->singleton(MizanBaasClient::class, function ($app): MizanBaasClient {
            $config = $app['config']['mizancore-baas'];

            return new MizanBaasClient(
                apiKey: (string) ($config['api_key'] ?? ''),
                environment: (string) ($config['environment'] ?? MizanBaasClient::ENV_TEST),
                baseUrl: $config['base_url'] ?? null,
                tenantId: $config['tenant_id'] ?? null,
            );
        });

        // Convenience alias used by the MizanBaas facade.
        $this->app->alias(MizanBaasClient::class, 'mizancore-baas');
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/mizancore-baas.php' => $this->app->configPath('mizancore-baas.php'),
        ], 'mizancore-baas-config');

        // Register the webhook-signature middleware alias.
        $router = $this->app['router'];
        $router->aliasMiddleware('mizan.webhook', Http\Middleware\VerifyMizanWebhookSignature::class);
    }
}
