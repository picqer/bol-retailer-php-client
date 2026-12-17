<?php

namespace Picqer\BolRetailerV10\OpenApi;

class SpecsDownloader
{
    private const SPECS = [
        [
            'source' => 'https://api.bol.com/retailer/public/apispec/Retailer%20API%20-%20v10',
            'target' => 'retailer.json',
        ],
        [
            'source' => 'https://api.bol.com/retailer/public/apispec/Shared%20API%20-%20v10',
            'target' => 'shared.json',
        ],
    ];

    /**
     * The Offers API v11 is only published as YAML (in the API registry), the generators use the JSON conversion of it.
     */
    private const YAML_SPECS = [
        [
            'source' => 'https://api.bol.com/registry/api-definitions/offers/offers-v11.yaml',
            'target' => 'offers-v11.json',
        ],
    ];

    public static function run(): void
    {
        foreach (static::YAML_SPECS as $spec) {
            $sourceFile = file_get_contents($spec['source']);
            $parsed = \Symfony\Component\Yaml\Yaml::parse($sourceFile);

            $sourceTidied = json_encode($parsed, JSON_PRETTY_PRINT + JSON_UNESCAPED_SLASHES + JSON_UNESCAPED_UNICODE);

            file_put_contents(__DIR__ . DIRECTORY_SEPARATOR . $spec['target'], $sourceTidied);
        }

        foreach (static::SPECS as $spec) {
            $sourceFile = file_get_contents($spec['source']);

            // Tidy JSON formatting
            $sourceTidied = json_encode(json_decode($sourceFile), JSON_PRETTY_PRINT + JSON_UNESCAPED_SLASHES + JSON_UNESCAPED_UNICODE);

            file_put_contents(__DIR__ . DIRECTORY_SEPARATOR . $spec['target'], $sourceTidied);
        }
    }
}
