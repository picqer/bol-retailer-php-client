<?php

namespace Picqer\BolRetailerV10\Tests\Model;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Picqer\BolRetailerV10\Enum\ConditionCategory;
use Picqer\BolRetailerV10\Model\Condition;
use Picqer\BolRetailerV10\Model\NewCondition;
use Picqer\BolRetailerV10\Model\OfferResponse;
use Picqer\BolRetailerV10\Model\RefurbishedCondition;
use Picqer\BolRetailerV10\Model\SecondhandCondition;

class GeneratedModelsTest extends TestCase
{
    public static function provideGeneratedModelClassnames(): array
    {
        $fileNames = scandir("src/Model");

        $fileNames = array_filter($fileNames, function ($fileName) {
            return ! in_array($fileName, ['.', '..', 'AbstractModel.php', 'Authentication']);
        });

        $classnames = array_map(function ($fileName) {
            return 'Picqer\\BolRetailerV10\\Model\\' . substr($fileName, 0, -4);
        }, $fileNames);

        // Super models of a 'oneOf' are abstract, their subtypes are instantiated instead
        $classnames = array_filter($classnames, function ($classname) {
            return ! (new \ReflectionClass($classname))->isAbstract();
        });

        return array_map(function ($classname) {
            return [$classname];
        }, $classnames);
    }

    #[DataProvider('provideGeneratedModelClassnames')]
    public function testGeneratedModelCanBeInstantiated(string $modelClassname)
    {
        $instance = new $modelClassname();
        $this->assertEquals(get_class($instance), $modelClassname);
    }

    public function testSuperModelConstructsSubtypeThatMatchesDiscriminator()
    {
        $condition = Condition::constructFromArray(['category' => 'REFURBISHED', 'grade' => 'B', 'margin' => true]);

        $this->assertInstanceOf(RefurbishedCondition::class, $condition);
        $this->assertEquals(ConditionCategory::REFURBISHED, $condition->category);
        $this->assertTrue($condition->margin);
    }

    public function testSuperModelAcceptsEnumAsDiscriminator()
    {
        $condition = Condition::constructFromArray(['category' => ConditionCategory::SECONDHAND, 'state' => 'GOOD']);

        $this->assertInstanceOf(SecondhandCondition::class, $condition);
    }

    public function testSuperModelThrowsOnUnknownDiscriminator()
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage("Unknown category 'BROKEN' for Condition");

        Condition::constructFromArray(['category' => 'BROKEN']);
    }

    public function testSubtypeConstructsItselfAndConvertsToArray()
    {
        $condition = NewCondition::constructFromArray(['category' => 'NEW']);

        $this->assertInstanceOf(NewCondition::class, $condition);
        $this->assertEquals(['category' => ConditionCategory::NEW], $condition->toArray());
    }

    public static function provideOffersWithBolProductId(): array
    {
        return [
            'known product' => [['product' => ['bolProductId' => '9200000045327288']], '9200000045327288'],
            'offer without product' => [['unknownProductTitle' => 'Unknown product'], null],
            'product without id' => [['product' => []], null],
        ];
    }

    #[DataProvider('provideOffersWithBolProductId')]
    public function testBolProductIdOfOfferIsNullWhenMissing(array $data, ?string $expected)
    {
        $this->assertSame($expected, OfferResponse::constructFromArray($data)->getBolProductId());
    }

    public static function provideLastModifiedDateTimes(): array
    {
        return [
            'microseconds' => ['2026-12-22T08:21:57.089112+01:00', '2026-12-22T08:21:57.089112+01:00'],
            'milliseconds' => ['2026-12-22T08:21:57.089+01:00', '2026-12-22T08:21:57.089000+01:00'],
            'whole seconds' => ['2026-12-22T08:21:57+01:00', '2026-12-22T08:21:57.000000+01:00'],
            'UTC' => ['2026-12-22T07:21:57.089112Z', '2026-12-22T07:21:57.089112+00:00'],
            'missing' => [null, null],
        ];
    }

    #[DataProvider('provideLastModifiedDateTimes')]
    public function testLastModifiedDateTimeOfOffer(?string $value, ?string $expected)
    {
        $offer = OfferResponse::constructFromArray(['lastModifiedDateTime' => $value]);

        $this->assertSame($expected, $offer->getLastModifiedDateTime()?->format('Y-m-d\TH:i:s.uP'));
    }
}
