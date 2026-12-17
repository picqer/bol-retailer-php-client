<?php

namespace Picqer\BolRetailerV10\Tests;

use GuzzleHttp\Exception\ClientException as GuzzleClientException;
use GuzzleHttp\Psr7\Message;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\TestCase;
use Picqer\BolRetailerV10\Client;
use GuzzleHttp\Client as HttpClient;
use Picqer\BolRetailerV10\Model\AbstractModel;
use Picqer\BolRetailerV10\Model\OrderItem;

class ClientTest extends TestCase
{

    /** @var Client */
    private $client;

    /** @var HttpClient */
    private $httpClientMock;

    public function setup(): void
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
            'body' => 'grant_type=client_credentials'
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

    public function testMethodWrapsScalarArgumentToMonoFieldRequest()
    {
        $body = null;
        $this->httpClientMock->method('request')->with('POST')
            ->willReturnCallback(function ($method, $uri, $options) use (&$body) {
                $body = $options['body'] ?? '';
                return Message::parseResponse(file_get_contents(__DIR__ . '/Fixtures/http/202-offers-export'));
            });

        $expectedBody = json_encode([
            'format' => 'CSV'
        ]);

        $this->client->postOfferExport('CSV');

        $this->assertEquals($expectedBody, $body);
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

    private function mockResponse(string $fixture, &$actualMethod = null, &$actualUri = null, &$actualOptions = null)
    {
        $response = Message::parseResponse(file_get_contents(__DIR__ . '/Fixtures/http/' . $fixture));
        $this->httpClientMock
            ->expects($this->once())
            ->method('request')
            ->willReturnCallback(function ($method, $uri, $options) use ($response, &$actualMethod, &$actualUri, &$actualOptions) {
                $actualMethod = $method;
                $actualUri = $uri;
                $actualOptions = $options;
                return $response;
            });
    }

    public function testGetOffersSendsV11RequestWithRepeatedArrayParameters()
    {
        $this->mockResponse('200-offers-v11', $method, $uri, $options);

        $result = $this->client->getOffers(['id-1', 'id-2'], ['8718526069303'], null, true, null, 50);

        $this->assertEquals('GET', $method);
        $this->assertEquals('https://api.bol.com/retailer/offers', $uri);
        $this->assertEquals('application/vnd.retailer.v11+json', $options['headers']['Accept']);
        $this->assertEquals(
            'offer-ids=id-1&offer-ids=id-2&eans=8718526069303&for-sale=true&page-size=50',
            $options['query']
        );

        $this->assertInstanceOf(\Picqer\BolRetailerV10\Model\OfferListResponse::class, $result);
        $this->assertEquals('abc', $result->page->nextCursor);
        $this->assertCount(1, $result->offers);

        $offer = $result->offers[0];
        $this->assertEquals('6ff736b5-cdd0-4150-8c67-78269ee986f5', $offer->offerId);
        $this->assertEquals('SECONDHAND', $offer->condition->category);
        $this->assertEquals('GOOD', $offer->condition->state);
        $this->assertEquals('BE', $offer->countryAvailabilities[1]->countryCode);
        $this->assertEquals(10.99, $offer->pricing->bundlePrices[1]->unitPrice);
        $this->assertEquals(3, $offer->fulfilment->deliveryPromise->maximumDaysToCustomer);
        $this->assertEquals('9300000000000', $offer->product->bolProductId);
        $this->assertEquals(new \DateTime('2026-12-01T10:00:00Z'), $offer->getLastModifiedDateTime());
    }

    public function testCreateOfferPostsV11BodyAndReturnsOfferId()
    {
        $this->mockResponse('201-offer-created', $method, $uri, $options);

        $request = \Picqer\BolRetailerV10\Model\CreateOfferRequest::constructFromArray([
            'ean' => '8718526069303',
            'onHoldByRetailer' => false,
            'condition' => ['category' => 'NEW'],
            'pricing' => ['bundlePrices' => [['quantity' => 1, 'unitPrice' => 12.99]]],
            'stock' => ['amount' => 5, 'managedByRetailer' => true],
            'fulfilment' => ['method' => 'FBR', 'schedule' => 'MY_DELIVERY_PROMISE'],
        ]);

        $result = $this->client->createOffer($request);

        $this->assertEquals('POST', $method);
        $this->assertEquals('https://api.bol.com/retailer/offers', $uri);
        $this->assertEquals('application/vnd.retailer.v11+json', $options['headers']['Content-Type']);
        $body = json_decode($options['body'], true);
        $this->assertEquals('8718526069303', $body['ean']);
        $this->assertEquals(['category' => 'NEW'], $body['condition']);
        $this->assertEquals(12.99, $body['pricing']['bundlePrices'][0]['unitPrice']);
        $this->assertEquals('6ff736b5-cdd0-4150-8c67-78269ee986f5', $result->offerId);
    }

    public function testUpdateOfferPatchesOfferAndHandlesNoContent()
    {
        $this->mockResponse('204-no-content', $method, $uri, $options);

        $request = \Picqer\BolRetailerV10\Model\PatchOfferRequest::constructFromArray([
            'stock' => ['amount' => 3, 'managedByRetailer' => true],
        ]);

        $this->assertNull($this->client->updateOffer('some-offer-id', $request));

        $this->assertEquals('PATCH', $method);
        $this->assertEquals('https://api.bol.com/retailer/offers/some-offer-id', $uri);
        $this->assertEquals('application/vnd.retailer.v11+json', $options['headers']['Content-Type']);
        $this->assertEquals(['stock' => ['amount' => 3, 'managedByRetailer' => true]], json_decode($options['body'], true));
    }

    public function testDeleteOfferHandlesNoContent()
    {
        $this->mockResponse('204-no-content', $method, $uri, $options);

        $this->assertNull($this->client->deleteOffer('some-offer-id'));

        $this->assertEquals('DELETE', $method);
        $this->assertEquals('https://api.bol.com/retailer/offers/some-offer-id', $uri);
    }

    public function testGetNotForSaleReasonsReturnsReasons()
    {
        $this->mockResponse('200-not-for-sale-reasons', $method, $uri);

        $result = $this->client->getNotForSaleReasons('some-offer-id');

        $this->assertEquals('https://api.bol.com/retailer/offers/some-offer-id/not-for-sale-reasons', $uri);
        $reason = $result->countries[0]->reasons[0];
        $this->assertEquals('CONTENT', $reason->category);
        $this->assertEquals('Colour', $reason->missingAttributes[0]->name);
    }
}
