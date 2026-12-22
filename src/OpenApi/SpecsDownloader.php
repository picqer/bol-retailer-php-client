<?php

namespace Picqer\BolRetailerV10\OpenApi;

use Symfony\Component\Yaml\Yaml;

class SpecsDownloader
{
    /**
     * The specifications the Client and Models are generated from, in the order they are merged.
     *
     * - source: where run() downloads the specification. Without a source the file in this directory is kept as it is.
     * - excludePaths: regular expression of paths to leave out, because a later specification replaces them.
     * - renameSchemas: new names for schemas that have the same name as another schema in an earlier specification.
     * - normalize: whether to rewrite constructions that only the specifications in the API registry use.
     * - requestOptions: options that are added to every request of the specification, see BaseClient::request().
     * - tolerantGetters: whether the generated getters accept everything the specification allows. A getter of a value
     *   in a related model, such as getBolProductId(), returns null when that value is missing. A getter of a date-time
     *   accepts fractions of a second. Without this option, both throw a TypeError.
     */
    public const SPECS = [
        // Bol.com no longer publishes these two in this form: the shared specification is gone, and the retailer
        // specification lost the promotions and product content endpoints. Downloading them would remove endpoints.
        [
            'target' => 'retailer.json',
            // The offers v10 endpoints are discontinued on 1 February 2027, offers.json replaces them with v11
            'excludePaths' => '#^/retailer/offers(/|$)#',
        ],
        [
            'target' => 'shared.json',
        ],
        [
            'source' => 'https://api.bol.com/registry/api-definitions/offers/offers-v11.yaml',
            'target' => 'offers.json',
            'renameSchemas' => ['Product' => 'OfferProduct'],
            'normalize' => true,
            'requestOptions' => ['explodeQuery' => true, 'omitEmptyArrays' => true],
            'tolerantGetters' => true,
        ],
    ];

    public static function run(): void
    {
        foreach (static::SPECS as $spec) {
            if (! isset($spec['source'])) {
                continue;
            }

            $sourceFile = file_get_contents($spec['source']);
            if ($sourceFile === false) {
                throw new \RuntimeException("Could not download '{$spec['source']}'");
            }

            // Tidy JSON formatting
            $sourceTidied = json_encode(
                static::parseYaml($sourceFile),
                JSON_PRETTY_PRINT + JSON_UNESCAPED_SLASHES + JSON_UNESCAPED_UNICODE
            );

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
