<?php

namespace App\Services\Shopify;

use App\Models\Site;
use InvalidArgumentException;
use Throwable;

/** Connecting a store failed. $reason is a stable code the front translates; the message is safe to show. */
class ShopifyConnectException extends InvalidArgumentException
{
    public const SIGNATURE = 'signature';
    public const EXPIRED = 'expired';
    public const SCOPE = 'scope';
    public const TOKEN = 'token';
    public const FAILED = 'failed';

    /** @param  Site|null  $site  set when the merchant's own app was being connected: retry from that site's dashboard */
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly ?Site $site = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
