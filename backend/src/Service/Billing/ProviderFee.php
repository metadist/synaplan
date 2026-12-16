<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\DTO\CostResult;
use App\Model\FeeOnProviderCost;
use App\Model\ModelCatalog;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Contracts\Service\ResetInterface;

/**
 * What the installation pays on top of a service's price, in percent:
 * setting `BILLING/PROVIDER_FEE_PERCENT`, a JSON object from catalog
 * service name to percent, such as `{"openrouter":5.5}`. OpenRouter charges
 * a fee when prepaid credit is bought by card; a provider's price does not
 * hold it, so without this setting the installation pays it out of its
 * markup.
 *
 * The fee goes into the cost of every call of that service
 * ({@see FeeOnProviderCost}), so budgets, the month's bill and the usage
 * statistics all count it, and the markup comes on top. A service the
 * object does not name has no fee.
 *
 * A name the model catalog does not know still counts, since a service can
 * be added by hand, but it is logged: `open-router` is a typo, not a fee.
 * A value that breaks the rules is logged and ignored as a whole, and no
 * service has a fee: a name with characters no service has, two names for
 * the same service, a percent that is no number, below 0 or above
 * {@see MAX_PERCENT}, or a JSON list.
 *
 * A cost is computed many times in one request, so the value is read once
 * and kept until {@see reset()}, which the container calls between requests
 * and worker jobs, or for at most {@see KEEP_SECONDS} in a command that runs
 * for hours.
 */
final class ProviderFee implements ResetInterface
{
    /** The longest the value read here is used without being read again, in seconds. */
    public const KEEP_SECONDS = 5;

    /** The highest fee that counts. A higher one is a typo, not a fee. */
    public const MAX_PERCENT = 100.0;

    /** What a service name may hold: the catalog names services in letters, digits, spaces, dots, dashes and underscores. */
    private const SERVICE_NAME = '/^[a-z0-9][a-z0-9 ._-]*$/';

    /** @var array<string, float>|null percent by normalized service name */
    private ?array $fees = null;

    /** The second the value was read in, or null when nothing is kept. */
    private ?int $readAt = null;

    public function __construct(
        private readonly BillingSettings $settings,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock = new Clock(),
    ) {
    }

    public function reset(): void
    {
        $this->fees = null;
        $this->readAt = null;
    }

    /** The fee of a service in percent, 0 when it has none. Upper and lower case are the same. */
    public function percent(string $service): float
    {
        return $this->fees()[ModelCatalog::normalizeProvider($service)] ?? 0.0;
    }

    /** The cost with the service's fee added; the same cost when it has none. */
    public function apply(CostResult $cost, string $service): CostResult
    {
        return FeeOnProviderCost::add($cost, $this->percent($service));
    }

    /** @return array<string, float> */
    private function fees(): array
    {
        $now = $this->clock->now()->getTimestamp();
        if (null !== $this->readAt && $now - $this->readAt >= self::KEEP_SECONDS) {
            $this->reset();
        }
        if (null === $this->fees) {
            $this->fees = $this->read();
            $this->readAt = $now;
        }

        return $this->fees;
    }

    /** @return array<string, float> */
    private function read(): array
    {
        $entries = $this->settings->json(BillingSetting::PROVIDER_FEE_PERCENT);
        if (null === $entries) {
            return $this->ignored('is a JSON list, not an object');
        }

        $fees = [];
        foreach ($entries as $name => $percent) {
            $service = ModelCatalog::normalizeProvider((string) $name);
            if (1 !== preg_match(self::SERVICE_NAME, $service)) {
                return $this->ignored('holds a key that is no service name');
            }
            if (isset($fees[$service])) {
                return $this->ignored('names one service twice');
            }
            if (!(is_int($percent) || is_float($percent)) || !is_finite((float) $percent) || $percent < 0 || $percent > self::MAX_PERCENT) {
                return $this->ignored(sprintf('holds a fee that is no number from 0 to %s', self::MAX_PERCENT));
            }
            $fees[$service] = (float) $percent;
        }

        $unknown = count(array_filter(array_keys($fees), static fn (string $service): bool => [] === ModelCatalog::findByService($service)));
        if ($unknown > 0) {
            // A service added by hand may be missing from the catalog, so its fee still counts; a typo shows here.
            $this->logger->warning('Billing setting {setting} names {count} service(s) the model catalog does not know; check the spelling.', [
                'setting' => BillingSetting::PROVIDER_FEE_PERCENT->value,
                'count' => $unknown,
            ]);
        }

        return $fees;
    }

    /** @return array<string, float> no fee for any service */
    private function ignored(string $why): array
    {
        $this->logger->warning('Billing setting {setting} {why} and is ignored; no service has a fee.', [
            'setting' => BillingSetting::PROVIDER_FEE_PERCENT->value,
            'why' => $why,
        ]);

        return [];
    }
}
