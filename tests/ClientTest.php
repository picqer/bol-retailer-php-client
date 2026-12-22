<?php

namespace Picqer\BolRetailerV10\Tests;

use GuzzleHttp\Exception\ClientException as GuzzleClientException;
use GuzzleHttp\Psr7\Message;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Picqer\BolRetailerV10\Client;
use GuzzleHttp\Client as HttpClient;
use Picqer\BolRetailerV10\Enum\CountryCode;
use Picqer\BolRetailerV10\Enum\State;
use Picqer\BolRetailerV10\Model\AbstractModel;
use Picqer\BolRetailerV10\Model\ContentReason;
use Picqer\BolRetailerV10\Model\CreateOfferRequest;
use Picqer\BolRetailerV10\Model\NewCondition;
use Picqer\BolRetailerV10\Model\OfferResponse;
use Picqer\BolRetailerV10\Model\OrderItem;
use Picqer\BolRetailerV10\Model\PatchOfferRequest;
use Picqer\BolRetailerV10\Model\PricingReason;
use Picqer\BolRetailerV10\Model\SecondhandCondition;
use Picqer\BolRetailerV10\Model\UpdateStock;

#[AllowMockObjectsWithoutExpectations]
class ClientTest extends TestCase
{

    /** @var Client */
    private $client;

    /** @var HttpClient */
    private $httpClientMock;

    protected function setUp(): void
    {
        $this->httpClientMock = $this->createMock(HttpClient::class);
        $this->client = new Client();
        $this->client->setHttp($this->httpClientMock);

        $this->authenticateByClientCredentials();
    }

    protected function authenticateByClientCredentials()
    {
        $rawResponse = file_get_contents(__DIR__ . '/Fixtures/http/200-token');

        $response = Message::parseResponse($rawResponse);

        $httpClientMock = $this->createMock(HttpClient::class);

        $credentials = base64_encode('secret_id' . ':' . 'somesupersecretvaluethatshouldnotbeshared');
        $httpClientMock->method('request')->with('POST', 'https://login.bol.com/token', [
            'headers' => [
                'Accept' => 'application/json',
                'Authorization' => 'Basic ' . $credentials,
                'Content-Type' => 'application/x-www-form-urlencoded'
            ],
            'form_params' => [
                'grant_type' => 'client_credentials',
            ],
        ])->willReturn($response);

        // use the HttpClient mock created in this method for authentication, put the original one back afterwards
        $prevHttpClient = $this->client->getHttp();
        $this->client->setHttp($httpClientMock);

        $this->client->authenticateByClientCredentials('secret_id', 'somesupersecretvaluethatshouldnotbeshared');

        $this->client->setHttp($prevHttpClient);
    }

    public function testMethodReturnsModel()
    {
        $response = Message::parseResponse(file_get_contents(__DIR__ . '/Fixtures/http/200-order'));
        $this->httpClientMock->method('request')->willReturn($response);

        $order = $this->client->getOrder('test');
        $this->assertInstanceOf(AbstractModel::class, $order);
    }

    public function testMethodUnwrapsMonoFieldResponse()
    {
        $response = Message::parseResponse(file_get_contents(__DIR__ . '/Fixtures/http/200-reduced-orders'));
        $this->httpClientMock->method('request')->willReturn($response);

        $reducedOrders = $this->client->getOrders();
        $this->assertIsArray($reducedOrders);
    }

    public function testMethodUnwrapsMonoFieldResponse404ToEmptyArray()
    {
        $response = Message::parseResponse(file_get_contents(__DIR__ . '/Fixtures/http/404-not-found'));
        $clientException = new GuzzleClientException(
            'BaseClient error',
            new Request('POST', 'dummy'),
            $response
        );

        $this->httpClientMock->method('request')->willThrowException($clientException);

        $deliveryOptions = $this->client->getDeliveryOptions([]);

        $this->assertEquals([], $deliveryOptions);
    }

    public function testMethodWrapsArrayArgumentToMonoFieldRequest()
    {
        $body = null;
        $this->httpClientMock->method('request')->with('POST')
            ->willReturnCallback(function ($method, $uri, $options) use (&$body) {
                $body = $options['body'] ?? '';
                return Message::parseResponse(file_get_contents(__DIR__ . '/Fixtures/http/200-delivery-options'));
            });

        $orderItems = array_map(function ($id) {
            $orderItem = new OrderItem();
            $orderItem->orderItemId = $id;
            return $orderItem;
        }, ['1', '2', '3']);

        $expectedBody = json_encode([
            'orderItems' => array_map(function ($id) {
                return ['orderItemId' => $id];
            }, ['1', '2', '3'])
        ]);

        $this->client->getDeliveryOptions($orderItems);

        $this->assertEquals($expectedBody, $body);
    }

    public function testMethodWithMissingFieldDueToEmptyArrayReturnsEmptyArray()
    {
        $response = Message::parseResponse(file_get_contents(__DIR__ . '/Fixtures/http/200-reduced-orders-empty'));
        $this->httpClientMock->method('request')->willReturn($response);

        $reducedOrders = $this->client->getOrders();
        $this->assertEquals([], $reducedOrders);
    }

    public function testGetOffersSendsFiltersAsV11Query()
    {
        $this->httpClientMock->expects($this->once())->method('request')
            ->with('GET', 'https://api.bol.com/retailer/offers', $this->callback(function ($options) {
                $this->assertEquals('application/vnd.retailer.v11+json', $options['headers']['Accept']);
                $this->assertEquals(
                    'eans=0000007740404&eans=8712345678904&for-sale=true&page-size=25&cursor=eyJpZCI6MTA1fQ%3D%3D',
                    $options['query']
                );
                return true;
            }))
            ->willReturn(Message::parseResponse(file_get_contents(__DIR__ . '/Fixtures/http/200-offers-v11')));

        $this->client->getOffers(
            eans: ['0000007740404', '8712345678904'],
            forSale: true,
            pageSize: 25,
            cursor: 'eyJpZCI6MTA1fQ=='
        );
    }

    public function testGetOffersReturnsOffersAndNextCursor()
    {
        $this->httpClientMock->method('request')
            ->willReturn(Message::parseResponse(file_get_contents(__DIR__ . '/Fixtures/http/200-offers-v11')));

        $offerList = $this->client->getOffers();

        $this->assertEquals('eyJpZCI6MTA1fQ==', $offerList->page->nextCursor);
        $this->assertCount(2, $offerList->offers);

        [$newOffer, $secondhandOffer] = $offerList->offers;
        $this->assertInstanceOf(OfferResponse::class, $newOffer);
        $this->assertEquals('0000007740404', $newOffer->ean);
        $this->assertEquals('2026-12-01T10:15:30.089112+01:00', $newOffer->getLastModifiedDateTime()->format('Y-m-d\TH:i:s.uP'));
        $this->assertEquals(5, $newOffer->stock->correctedStock);
        $this->assertEquals('9200000045327288', $newOffer->product->bolProductId);
        $this->assertEquals(CountryCode::BE, $newOffer->countryAvailabilities[1]->countryCode);
        $this->assertEquals(9.99, $newOffer->pricing->bundlePrices[0]->unitPrice);
        $this->assertEquals(2, $newOffer->fulfilment->deliveryPromise->maximumDaysToCustomer);
        $this->assertInstanceOf(NewCondition::class, $newOffer->condition);

        $this->assertEquals('Unknown product', $secondhandOffer->unknownProductTitle);
        $this->assertInstanceOf(SecondhandCondition::class, $secondhandOffer->condition);
        $this->assertEquals(State::AS_NEW, $secondhandOffer->condition->state);
    }

    public function testGetOfferReturnsNullWhenNotFound()
    {
        $this->httpClientMock->method('request')
            ->willReturn(Message::parseResponse(file_get_contents(__DIR__ . '/Fixtures/http/404-not-found')));

        $this->assertNull($this->client->getOffer('6ff736b5-cdd0-4150-8c67-78269ee986f5'));
    }

    public function testCreateOfferReturnsOfferId()
    {
        $body = null;
        $this->httpClientMock->expects($this->once())->method('request')
            ->with('POST', 'https://api.bol.com/retailer/offers')
            ->willReturnCallback(function ($method, $uri, $options) use (&$body) {
                $this->assertEquals('application/vnd.retailer.v11+json', $options['headers']['Content-Type']);
                $body = $options['body'];
                return Message::parseResponse(file_get_contents(__DIR__ . '/Fixtures/http/201-offer-created'));
            });

        $offer = $this->client->createOffer(CreateOfferRequest::constructFromArray([
            'ean' => '0000007740404',
            'condition' => ['category' => 'NEW'],
            'pricing' => ['bundlePrices' => [['quantity' => 1, 'unitPrice' => 9.99]]],
            'fulfilment' => ['method' => 'FBR'],
            'stock' => ['amount' => 5, 'managedByRetailer' => false],
        ]));

        $this->assertEquals('6ff736b5-cdd0-4150-8c67-78269ee986f5', $offer->offerId);
        $this->assertEquals(json_encode([
            'ean' => '0000007740404',
            'condition' => ['category' => 'NEW'],
            'pricing' => ['bundlePrices' => [['quantity' => 1, 'unitPrice' => 9.99]]],
            'fulfilment' => ['method' => 'FBR'],
            'stock' => ['amount' => 5, 'managedByRetailer' => false],
        ]), $body);
    }

    public function testUpdateOfferPatchesOnlyTheGivenFields()
    {
        $body = null;
        $this->httpClientMock->expects($this->once())->method('request')
            ->with('PATCH', 'https://api.bol.com/retailer/offers/6ff736b5-cdd0-4150-8c67-78269ee986f5')
            ->willReturnCallback(function ($method, $uri, $options) use (&$body) {
                $this->assertEquals('application/vnd.retailer.v11+json', $options['headers']['Content-Type']);
                $body = $options['body'];
                return Message::parseResponse(file_get_contents(__DIR__ . '/Fixtures/http/204-no-content'));
            });

        $patchOfferRequest = new PatchOfferRequest();
        $patchOfferRequest->stock = UpdateStock::constructFromArray(['amount' => 5, 'managedByRetailer' => false]);

        $this->client->updateOffer('6ff736b5-cdd0-4150-8c67-78269ee986f5', $patchOfferRequest);

        $this->assertEquals('{"stock":{"amount":5,"managedByRetailer":false}}', $body);
    }

    public function testDeleteOfferAcceptsNoContent()
    {
        $this->httpClientMock->expects($this->once())->method('request')
            ->with('DELETE', 'https://api.bol.com/retailer/offers/6ff736b5-cdd0-4150-8c67-78269ee986f5')
            ->willReturn(Message::parseResponse(file_get_contents(__DIR__ . '/Fixtures/http/204-no-content')));

        $this->client->deleteOffer('6ff736b5-cdd0-4150-8c67-78269ee986f5');
    }

    public function testGetNotForSaleReasonsReturnsReasonPerCategory()
    {
        $this->httpClientMock->method('request')
            ->willReturn(Message::parseResponse(file_get_contents(__DIR__ . '/Fixtures/http/200-not-for-sale-reasons')));

        $notForSaleReasons = $this->client->getNotForSaleReasons('6ff736b5-cdd0-4150-8c67-78269ee986f5');

        [$priceReason, $contentReason] = $notForSaleReasons->countries[0]->reasons;
        $this->assertInstanceOf(PricingReason::class, $priceReason);
        $this->assertEquals('Price too high', $priceReason->description);
        $this->assertInstanceOf(ContentReason::class, $contentReason);
        $this->assertEquals('Title', $contentReason->missingAttributes[0]->name);
    }
}
