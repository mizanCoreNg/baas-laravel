<?php

declare(strict_types=1);

namespace MizanCore\BaasLaravel\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \MizanCore\BaasSdk\Generated\Configuration configuration()
 * @method static object api(string $apiClass)
 * @method static \GuzzleHttp\Client httpClient()
 * @method static string baseUrl()
 *
 * @see \MizanCore\BaasSdk\MizanBaasClient
 */
final class MizanBaas extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'mizancore-baas';
    }
}
