<?php

namespace Picqer\BolRetailerV10\OpenApi;

use Symfony\Component\Yaml\Yaml;

class SpecsDownloader
{
    /**
     * The specifications the Client and Models are generated from, in the order they are merged: a path or schema
     * in a later specification replaces the one with the same name in an earlier specification.
     *
     * Bol.com publishes the Retailer API v10 as one specification. Resources that moved out of it, or that got a new
     * version, are published per resource in the API registry (https://api.bol.com/registry/).
     */
    public const SPECS = [
        [
            'source' => 'https://api.bol.com/retailer/public/apispec/Retailer%20API%20-%20v10',
            'format' => 'json',
            'target' => 'retailer.json',
            // The offers v10 endpoints are discontinued on 1 February 2027, offers.json replaces them with v11
            'excludePaths' => '#^/retailer/offers(/|$)#',
        ],
        [
            'source' => 'https://api.bol.com/registry/api-definitions/product-content/product-content-v10.yaml',
            'format' => 'yaml',
            'target' => 'product-content.json',
        ],
        [
            'source' => 'https://api.bol.com/registry/api-definitions/process-status/process-status-v10.yaml',
            'format' => 'yaml',
            'target' => 'process-status.json',
        ],
        [
            'source' => 'https://api.bol.com/registry/api-definitions/offers/offers-v11.yaml',
            'format' => 'yaml',
            'target' => 'offers.json',
        ],
    ];

    public static function run(): void
    {
        foreach (static::SPECS as $spec) {
            $sourceFile = (string) file_get_contents($spec['source']);

            if ($spec['format'] === 'yaml') {
                $data = static::parseYaml($sourceFile);
            } else {
                $data = json_decode($sourceFile);
            }

            // Tidy JSON formatting
            $sourceTidied = json_encode($data, JSON_PRETTY_PRINT + JSON_UNESCAPED_SLASHES + JSON_UNESCAPED_UNICODE);

            file_put_contents(__DIR__ . DIRECTORY_SEPARATOR . $spec['target'], $sourceTidied);
        }
    }

    protected static function parseYaml(string $content): object
    {
        // Maps are parsed as objects, so an empty map stays an object in the JSON output
        $data = Yaml::parse($content, Yaml::PARSE_OBJECT_FOR_MAP | Yaml::PARSE_DATETIME);

        // Date-times in examples are parsed as DateTime, write them back as a string
        return static::dateTimesToString($data);
    }

    protected static function dateTimesToString(mixed $data): mixed
    {
        if ($data instanceof \DateTimeInterface) {
            return $data->format(\DateTimeInterface::ATOM);
        }

        if (is_array($data)) {
            return array_map(fn (mixed $item): mixed => static::dateTimesToString($item), $data);
        }

        if (is_object($data)) {
            foreach (get_object_vars($data) as $key => $value) {
                $data->$key = static::dateTimesToString($value);
            }
        }

        return $data;
    }
}
