<?php

namespace Picqer\BolRetailerV10\Tests\OpenApi;

use PHPUnit\Framework\TestCase;
use Picqer\BolRetailerV10\OpenApi\SwaggerSpecs;

class SwaggerSpecsTest extends TestCase
{
    private function specs(array $paths, array $schemas): SwaggerSpecs
    {
        return new SwaggerSpecs(['paths' => $paths, 'components' => ['schemas' => $schemas]]);
    }

    public function testWithoutPathsRemovesMatchingPaths()
    {
        $specs = $this->specs([
            '/retailer/offers' => [],
            '/retailer/offers/{offer-id}' => [],
            '/retailer/products/{ean}/offers' => [],
        ], [])->withoutPaths('#^/retailer/offers(/|$)#');

        $this->assertEquals(['/retailer/products/{ean}/offers'], array_keys($specs->getSpecs()['paths']));
    }

    public function testSingleAllOfIsReplacedByItsReference()
    {
        $specs = $this->specs([], [
            'Order' => ['properties' => [
                'billingDetails' => ['nullable' => true, 'allOf' => [['$ref' => '#/components/schemas/BillingDetails']]],
            ]],
        ])->withSingleAllOfUnwrapped();

        $this->assertEquals(
            ['$ref' => '#/components/schemas/BillingDetails', 'nullable' => true],
            $specs->getSpecs()['components']['schemas']['Order']['properties']['billingDetails']
        );
    }

    public function testInlineObjectsAreMovedToSchemas()
    {
        $specs = $this->specs([], [
            'Pricing' => ['properties' => [
                'bundlePrices' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['unitPrice' => ['type' => 'number']],
                ]],
                'promise' => ['type' => 'object', 'description' => 'Promise', 'properties' => [
                    'days' => ['type' => 'object', 'properties' => ['max' => ['type' => 'integer']]],
                ]],
            ]],
        ])->withInlineObjectsAsSchemas();

        $schemas = $specs->getSpecs()['components']['schemas'];
        $this->assertEquals(['Pricing', 'PricingBundlePrice', 'PricingPromise', 'PricingPromiseDays'], array_keys($schemas));
        $this->assertEquals(
            ['$ref' => '#/components/schemas/PricingBundlePrice'],
            $schemas['Pricing']['properties']['bundlePrices']['items']
        );
        $this->assertEquals(
            ['$ref' => '#/components/schemas/PricingPromise', 'description' => 'Promise'],
            $schemas['Pricing']['properties']['promise']
        );
        $this->assertEquals(
            ['$ref' => '#/components/schemas/PricingPromiseDays'],
            $schemas['PricingPromise']['properties']['days']
        );
    }

    public function testRenamedSchemaIsRenamedInReferences()
    {
        $specs = $this->specs([
            '/retailer/offers' => ['get' => ['schema' => ['$ref' => '#/components/schemas/Product']]],
        ], [
            'Product' => ['properties' => []],
            'Products' => ['properties' => ['items' => ['items' => ['$ref' => '#/components/schemas/Product']]]],
        ])->withRenamedSchemas(['Product' => 'OfferProduct'])->getSpecs();

        $reference = ['$ref' => '#/components/schemas/OfferProduct'];
        $this->assertEquals(['OfferProduct', 'Products'], array_keys($specs['components']['schemas']));
        $this->assertEquals($reference, $specs['paths']['/retailer/offers']['get']['schema']);
        $this->assertEquals($reference, $specs['components']['schemas']['Products']['properties']['items']['items']);
    }

    public function testMergeThrowsOnSchemaWithTheSameNameAndAnotherDefinition()
    {
        $this->expectExceptionMessage("Schema 'Product' is defined more than once, with different definitions");

        $this->specs([], ['Product' => ['properties' => ['ean' => ['type' => 'string']]]])
            ->merge($this->specs([], ['Product' => ['properties' => []]]));
    }

    public function testRequestOptionsAreOnlyAddedToOffers()
    {
        foreach (SwaggerSpecs::loadAll()->getSpecs()['paths'] as $path => $operations) {
            foreach ($operations as $operation) {
                $isOffers = preg_match('#^/retailer/offers(/|$)#', $path) === 1;
                $this->assertSame($isOffers, isset($operation['x-request-options']), $path);
            }
        }
    }

    public function testUnusedSchemasAreRemoved()
    {
        $specs = $this->specs([
            '/retailer/offers' => ['get' => ['responses' => ['200' => ['content' => ['application/json' => [
                'schema' => ['$ref' => '#/components/schemas/Offer'],
            ]]]]]],
        ], [
            'Offer' => ['properties' => ['condition' => ['$ref' => '#/components/schemas/Condition']]],
            'Condition' => ['oneOf' => [['$ref' => '#/components/schemas/NewCondition']]],
            'NewCondition' => ['properties' => []],
            'Unused' => ['properties' => ['offer' => ['$ref' => '#/components/schemas/Offer']]],
        ])->withoutUnusedSchemas();

        $this->assertEquals(
            ['Offer', 'Condition', 'NewCondition'],
            array_keys($specs->getSpecs()['components']['schemas'])
        );
    }
}
