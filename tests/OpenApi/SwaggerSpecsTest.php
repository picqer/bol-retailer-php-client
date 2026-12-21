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

    public function testEnumAsCommaSeparatedStringIsSplit()
    {
        $specs = $this->specs([], [
            'Inventory' => ['properties' => [
                'stock' => ['type' => 'string', 'enum' => ['SUFFICIENT, INSUFFICIENT']],
                'note' => ['type' => 'string', 'enum' => ['Some text, with a comma.']],
            ]],
        ])->withEnumListsSplit();

        $properties = $specs->getSpecs()['components']['schemas']['Inventory']['properties'];
        $this->assertEquals(['SUFFICIENT', 'INSUFFICIENT'], $properties['stock']['enum']);
        $this->assertEquals(['Some text, with a comma.'], $properties['note']['enum']);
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
