<?php
/**
 * Taxcloud_Magento2
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/osl-3.0.php
 *
 * @package    Taxcloud_Magento2
 * @author     TaxCloud <service@taxcloud.net>
 * @copyright  2026 The Federal Tax Authority, LLC d/b/a TaxCloud
 * @license    http://opensource.org/licenses/osl-3.0.php Open Software License (OSL 3.0)
 */

declare(strict_types=1);

namespace Taxcloud\Magento2\Test\Integration\Model\Tax;

use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Taxcloud\Magento2\Model\Address\EstimateAddress;
use Taxcloud\Magento2\Model\Address\TaxDestination;
use Taxcloud\Magento2\Model\Config\Source\CaptureTrigger;
use Taxcloud\Magento2\Test\Integration\CanadianQuoteTrait;
use Taxcloud\Magento2\Test\Integration\IntegrationTestCase;

/**
 * What TaxCloud files for an order is what Magento charged for it.
 *
 * V1 SOAP: AuthorizedWithCapture names only the cart, and TaxCloud files the
 * latest Lookup it received for it. Checkout prices one cart many times, and
 * the extension answers repeats from its cache, so the latest Lookup TaxCloud
 * received can be one Magento no longer charges: in the field, an estimate at
 * the ZIP5 sent after the verified ZIP+4 lookup (merchant order 001069539:
 * $6.75 charged, $3.58 filed).
 *
 * V3 REST: the order is filed with a destination of its own, which was built
 * from the address as typed (ZIP5) while the cart had been priced at the
 * verified ZIP+4.
 *
 * Both doubles price the verified ZIP+4 at 10% and anything else at 5%, so
 * which lookup was filed shows in the amounts as well as the addresses.
 */
class LookupCaptureAgreementTest extends IntegrationTestCase
{
    use CanadianQuoteTrait;

    private const ZIP4 = '1234';
    private const VERIFIED_RATE = 0.10;
    private const OTHER_RATE = 0.05;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setCaptureTrigger(CaptureTrigger::ORDER_CREATION);
    }

    /**
     * The storefront sequence: the full address is priced (verified ZIP+4),
     * picking a shipping method re-prices with only the postcode on file (an
     * estimate at the ZIP5), the full address is saved again, and the order
     * is placed. The last Lookup TaxCloud receives before the capture must be
     * the verified one the order is charged.
     */
    public function testSoapCaptureFilesTheLookupTheOrderWasCharged(): void
    {
        $soap = $this->installSoapMock($this->soapResponsesWith([
            'lookup' => $this->soapLookupResponder(),
            'verifyAddress' => $this->soapZipPlusFourVerifier(),
        ]));

        // A saved cart, so every lookup carries its cart ID.
        $quote = $this->buildQuoteWithTestProduct();
        $quoteId = (int) $quote->getId();

        $this->recollect($quote);
        $address = $quote->getShippingAddress();
        $street = $address->getStreet();
        $city = $address->getCity();

        $address->addData(['street' => null, 'city' => null]);
        $this->recollect($quote);
        $estimate = $this->lastSoapLookup($soap->getCalls());
        $this->assertSame(EstimateAddress::PLACEHOLDER, $estimate['destination']['City'] ?? null, 'Precondition.');

        $address->addData(['street' => $street, 'city' => $city]);
        $this->recollect($quote);

        $orderId = (int) $this->get(CartManagementInterface::class)->placeOrder($quoteId);
        $order = $this->reloadOrder($this->get(OrderRepositoryInterface::class)->get($orderId));

        $calls = $soap->getCalls();
        $captureAt = $this->indexOfLast($calls, 'authorizedWithCapture');
        $this->assertNotNull($captureAt, 'The order must be captured at placement.');
        $filed = $this->lastSoapLookup(array_slice($calls, 0, $captureAt));

        $this->assertSame((string) $quoteId, (string) ($filed['cartID'] ?? ''));
        $this->assertSame(self::ZIP4, $filed['destination']['Zip4'] ?? null, 'TaxCloud must file the verified lookup.');
        $this->assertNotSame(EstimateAddress::PLACEHOLDER, $filed['destination']['City'] ?? null);
        $this->assertEqualsWithDelta(
            $this->taxAt($filed, self::VERIFIED_RATE),
            (float) $order->getTaxAmount(),
            0.01,
            'The order is charged the tax of the lookup TaxCloud files.'
        );
        $this->assertSame(self::ZIP4, $this->taxedDestination($order)['Zip4'] ?? null);
    }

    /**
     * V3: the order is filed at the destination its cart was priced at — the
     * verified ZIP+4 — not at the ZIP5 the customer typed.
     */
    public function testRestOrderIsFiledAtTheDestinationItsCartWasPricedAt(): void
    {
        $rest = $this->installRestMock($this->restRespondersWith([
            'POST /carts' => $this->restCartResponder(),
            'POST /tax/verify-address' => static function (?array $body) {
                $body = (array) $body;
                $body['zip'] = substr((string) ($body['zip'] ?? ''), 0, 5) . '-' . self::ZIP4;
                return new \Taxcloud\Magento2\Model\Gateway\Rest\RestResponse(200, (string) json_encode($body));
            },
        ]));
        $this->useRestTransport();

        $order = $this->placeOrder();

        $carts = $rest->callsTo('POST', '/carts');
        $this->assertNotEmpty($carts);
        $lastCart = end($carts)['body']['items'][0];
        $orderBody = $rest->firstBody('POST', '/orders');
        $this->assertNotNull($orderBody, 'The order must be captured at placement.');

        $this->assertSame('78701', (string) $this->reloadOrder($order)->getShippingAddress()->getPostcode());
        $this->assertSame('78701-' . self::ZIP4, $lastCart['destination']['zip']);
        $this->assertSame(
            $lastCart['destination'],
            $orderBody['destination'],
            'POST /orders must carry the destination the cart was priced at.'
        );
        $this->assertSame(self::ZIP4, $this->taxedDestination($this->reloadOrder($order))['Zip4'] ?? null);
    }

    private function recollect(Quote $quote): void
    {
        // collectTotals() is a no-op once a quote is flagged collected; the
        // checkout address saves clear the flag the same way.
        $quote->setTotalsCollectedFlag(false);
        $this->collectAndSaveQuote($quote);
    }

    /**
     * @param array<int, array{method: string, args: array}> $calls
     */
    private function lastSoapLookup(array $calls): array
    {
        $index = $this->indexOfLast($calls, 'lookup');
        $this->assertNotNull($index, 'A lookup must have been sent.');

        return $calls[$index]['args'];
    }

    /**
     * @param array<int, array{method: string, args: array}> $calls
     */
    private function indexOfLast(array $calls, string $method): ?int
    {
        $found = null;
        foreach ($calls as $i => $call) {
            if ($call['method'] === $method) {
                $found = $i;
            }
        }

        return $found;
    }

    private function taxAt(array $lookup, float $rate): float
    {
        $tax = 0.0;
        foreach ($lookup['cartItems'] ?? [] as $line) {
            $tax += round((float) $line['Price'] * (float) $line['Qty'] * $rate, 2);
        }

        return $tax;
    }

    private function taxedDestination(Order $order): ?array
    {
        return TaxDestination::decode($order->getData(TaxDestination::FIELD));
    }

    /**
     * SOAP Lookup double: 10% at the verified ZIP+4, 5% anywhere else.
     */
    private function soapLookupResponder(): \Closure
    {
        return static function (array $args): array {
            $rate = ($args['destination']['Zip4'] ?? '') === self::ZIP4 ? self::VERIFIED_RATE : self::OTHER_RATE;
            $responses = [];
            foreach ($args['cartItems'] ?? [] as $line) {
                $responses[] = [
                    'CartItemIndex' => $line['Index'],
                    'TaxAmount' => round($line['Price'] * $line['Qty'] * $rate, 2),
                ];
            }

            return [
                'LookupResult' => [
                    'ResponseType' => 'OK',
                    'Messages' => '',
                    'CartItemsResponse' => ['CartItemResponse' => $responses],
                ],
            ];
        };
    }

    /**
     * SOAP VerifyAddress double: standardises case and adds the ZIP+4.
     */
    private function soapZipPlusFourVerifier(): \Closure
    {
        return static function (array $args): array {
            return [
                'VerifyAddressResult' => [
                    'ErrNumber' => 0,
                    'ErrDescription' => '',
                    'Address1' => strtoupper((string) ($args['address1'] ?? '')),
                    'Address2' => strtoupper((string) ($args['address2'] ?? '')),
                    'City' => strtoupper((string) ($args['city'] ?? '')),
                    'State' => (string) ($args['state'] ?? ''),
                    'Zip5' => (string) ($args['zip5'] ?? ''),
                    'Zip4' => self::ZIP4,
                ],
            ];
        };
    }

    /**
     * v3 cart double: 10% at the verified ZIP+4, 5% anywhere else.
     */
    private function restCartResponder(): \Closure
    {
        return static function (?array $body): \Taxcloud\Magento2\Model\Gateway\Rest\RestResponse {
            $carts = [];
            foreach ((array) ($body['items'] ?? []) as $cart) {
                $zip = (string) ($cart['destination']['zip'] ?? '');
                $rate = substr($zip, -5) === '-' . self::ZIP4 ? self::VERIFIED_RATE : self::OTHER_RATE;
                $lines = [];
                foreach ((array) ($cart['lineItems'] ?? []) as $line) {
                    $lines[] = $line + [
                        'tax' => [
                            'rate' => $rate,
                            'amount' => round((float) $line['price'] * (float) $line['quantity'] * $rate, 2),
                        ],
                    ];
                }
                $carts[] = ['cartId' => $cart['cartId'] ?? null, 'lineItems' => $lines];
            }

            return new \Taxcloud\Magento2\Model\Gateway\Rest\RestResponse(
                200,
                (string) json_encode(['items' => $carts])
            );
        };
    }
}
