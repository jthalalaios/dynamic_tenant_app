<?php

namespace App\Payments;

use App\Models\Tenant;
use App\Payments\Contracts\PaymentGateway;
use App\Payments\Gateways\StripeGateway;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Manager;
use InvalidArgumentException;

/**
 * Resolves payment gateways by name. Each workspace may pick its own provider
 * (tenants.settings.payments.provider); otherwise config('payments.default') is used.
 *
 * @method PaymentGateway driver(?string $driver = null)
 */
class PaymentManager extends Manager
{
    public function getDefaultDriver(): string
    {
        return (string) $this->config->get('payments.default', 'stripe');
    }

    public function forTenant(Tenant $tenant): PaymentGateway
    {
        $provider = data_get($tenant->settings, 'payments.provider') ?: $this->getDefaultDriver();

        return $this->gateway($provider);
    }

    /**
     * An enabled gateway by name.
     *
     * @throws InvalidArgumentException when the provider is not enabled
     */
    public function gateway(string $name): PaymentGateway
    {
        if (! $this->isEnabled($name)) {
            throw new InvalidArgumentException("Payment provider [{$name}] is not enabled.");
        }

        return $this->driver($name);
    }

    public function isEnabled(string $name): bool
    {
        return in_array($name, (array) $this->config->get('payments.enabled', []), true);
    }

    protected function createStripeDriver(): PaymentGateway
    {
        return new StripeGateway($this->container->make(Http::class), (array) $this->config->get('payments.providers.stripe', []));
    }
}
