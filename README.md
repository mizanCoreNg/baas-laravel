# mizancore/baas-laravel

Laravel integration for the [MizanCore BaaS PHP SDK](https://github.com/mizanCoreNg/baas-sdk-php).
Adds a service provider, publishable config, a `MizanBaas` facade, and a
webhook-signature verification middleware. Laravel 10/11/12.

> This integration wraps the `mizancore/baas-sdk` package, whose `generated/`
> client is produced from the BaaS OpenAPI spec — do not hand-edit generated code.

## Quickstart

```bash
# 1. Require (pulls in mizancore/baas-sdk automatically).
composer require mizancore/baas-laravel

# 2. Set env.
MIZANCORE_BAAS_API_KEY=pk_test_xxx
MIZANCORE_BAAS_ENV=test
MIZANCORE_BAAS_WEBHOOK_SECRET=whsec_xxx
MIZANCORE_BAAS_TENANT_ID=world.test.localhost   # optional, non-prod

# 3. (Optional) publish config.
php artisan vendor:publish --tag=mizancore-baas-config
```

```php
// 4. Use the facade (resolves the configured MizanBaasClient singleton).
use MizanCore\BaasLaravel\Facades\MizanBaas;
use MizanCore\BaasSdk\Generated\Api\BaaSVirtualAccountsApi;

$accounts = MizanBaas::api(BaaSVirtualAccountsApi::class);
$result = $accounts->virtualAccountCreate(/* ... */);
```

```php
// 5. Protect your inbound webhook route with the middleware alias.
//    It reads the RAW body + X-Webhook-Signature and aborts 401 on mismatch.
Route::post('/webhooks/mizancore', WebhookController::class)
    ->middleware('mizan.webhook');
```

Service provider, config, facade, and middleware alias are auto-discovered.
