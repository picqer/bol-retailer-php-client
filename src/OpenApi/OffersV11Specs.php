<?php

namespace Picqer\BolRetailerV10\OpenApi;

/**
 * Prepares the Offers API v11 specification for the generators and merges it into the (v10) retailer specification.
 *
 * The v11 specification uses OpenAPI features that the generators do not support (oneOf, schemas describing a scalar,
 * inline objects and references to external response files). These are flattened here, so the generated models stay
 * simple data classes that are compatible with PHP 7.2.
 */
class OffersV11Specs
{
    /**
     * Operations of the v10 specification that are replaced by the Offers API v11. The v10 offer export and
     * unpublished offers report are not part of v11 and therefore stay available as v10 operations.
     */
    private const REPLACED_V10_OPERATIONS = [
        '/retailer/offers' => ['post'],
        '/retailer/offers/{offer-id}' => ['get', 'put', 'delete'],
        '/retailer/offers/{offer-id}/price' => ['put'],
        '/retailer/offers/{offer-id}/stock' => ['put'],
    ];

    /**
     * v10 schemas that only existed for the replaced operations.
     */
    private const REMOVED_V10_SCHEMAS = [
        'UpdateOfferRequest',
        'UpdateOfferStockRequest',
        'UpdateOfferPriceRequest',
    ];

    /**
     * v11 schemas that have the same name as an unrelated v10 schema.
     */
    private const RENAMED_V11_SCHEMAS = [
        'Product' => 'OfferProduct',
    ];

    /**
     * Replaces the offer operations of the v10 specs with the operations from the v11 offers specs.
     */
    public static function merge(array $v10Specs, array $v11Specs): array
    {
        $v11Specs = static::normalize($v11Specs);

        foreach (static::REPLACED_V10_OPERATIONS as $path => $methods) {
            foreach ($methods as $method) {
                unset($v10Specs['paths'][$path][$method]);
            }
            if (empty($v10Specs['paths'][$path])) {
                unset($v10Specs['paths'][$path]);
            }
        }

        foreach (static::REMOVED_V10_SCHEMAS as $schema) {
            unset($v10Specs['components']['schemas'][$schema]);
        }

        foreach ($v11Specs['paths'] as $path => $methodsDef) {
            foreach ($methodsDef as $method => $methodDef) {
                $v10Specs['paths'][$path][$method] = $methodDef;
            }
        }

        foreach ($v11Specs['components']['schemas'] as $name => $schema) {
            $v10Specs['components']['schemas'][$name] = $schema;
        }

        return $v10Specs;
    }

    public static function normalize(array $specs): array
    {
        $specs = static::renameSchemas($specs);
        $specs['paths'] = static::removeExternalReferences($specs['paths']);

        $schemas = $specs['components']['schemas'];
        $schemas = static::flattenOneOf($schemas);
        $schemas = static::inlineScalarSchemas($schemas);
        $schemas = static::promoteInlineObjects($schemas);

        $specs['components']['schemas'] = $schemas;

        return $specs;
    }

    private static function renameSchemas(array $specs): array
    {
        foreach (static::RENAMED_V11_SCHEMAS as $old => $new) {
            $specs['components']['schemas'][$new] = $specs['components']['schemas'][$old];
            unset($specs['components']['schemas'][$old]);
            $specs = static::replaceReferences(
                $specs,
                '#/components/schemas/' . $old,
                ['$ref' => '#/components/schemas/' . $new]
            );
        }

        return $specs;
    }

    /**
     * Responses referring to files outside of the spec (e.g. common error responses) are replaced by an empty
     * response definition, as the client only needs to know about the successful responses.
     */
    private static function removeExternalReferences(array $node): array
    {
        foreach ($node as $key => $value) {
            if (! is_array($value)) {
                continue;
            }

            if (isset($value['$ref']) && strpos($value['$ref'], '#') !== 0) {
                $node[$key] = ['description' => 'See the common responses of the API'];
                continue;
            }

            $node[$key] = static::removeExternalReferences($value);
        }

        return $node;
    }

    /**
     * Replaces schemas with a 'oneOf' by one schema containing the properties of all alternatives.
     */
    private static function flattenOneOf(array $schemas): array
    {
        foreach ($schemas as $name => $schema) {
            if (! isset($schema['oneOf'])) {
                continue;
            }

            $properties = [];
            foreach ($schema['oneOf'] as $alternative) {
                $alternativeName = substr($alternative['$ref'], strrpos($alternative['$ref'], '/') + 1);
                $properties += $schemas[$alternativeName]['properties'];
                unset($schemas[$alternativeName]);
            }

            $schemas[$name] = [
                'type' => 'object',
                'description' => $schema['description'] ?? $name,
                'properties' => $properties,
            ];
        }

        return $schemas;
    }

    /**
     * Schemas without properties (enums, numbers, strings) cannot be a model, so references to them are replaced by
     * the definition itself.
     */
    private static function inlineScalarSchemas(array $schemas): array
    {
        foreach ($schemas as $name => $schema) {
            if (isset($schema['properties'])) {
                continue;
            }

            unset($schemas[$name]);

            // The constraints are not used by the generators
            $definition = array_intersect_key($schema, array_flip(['type', 'format', 'enum', 'description']));
            $schemas = static::replaceReferences($schemas, '#/components/schemas/' . $name, $definition);
        }

        return $schemas;
    }

    /**
     * Objects that are defined inline in a property get a schema of their own, so they get a model class.
     */
    private static function promoteInlineObjects(array $schemas): array
    {
        $promoted = [];

        foreach ($schemas as $name => $schema) {
            foreach ($schema['properties'] as $propName => $prop) {
                $ownType = $name . ucfirst($propName);

                if (($prop['type'] ?? null) === 'object' && isset($prop['properties'])) {
                    $promoted[$ownType] = $prop;
                    $schemas[$name]['properties'][$propName] = ['$ref' => '#/components/schemas/' . $ownType];
                } elseif (($prop['items']['type'] ?? null) === 'object' && isset($prop['items']['properties'])) {
                    $itemType = rtrim($ownType, 's');
                    $promoted[$itemType] = $prop['items'];
                    $schemas[$name]['properties'][$propName]['items'] = ['$ref' => '#/components/schemas/' . $itemType];
                }
            }
        }

        if (empty($promoted)) {
            return $schemas;
        }

        // Promoted objects can contain inline objects as well
        return array_merge($schemas, static::promoteInlineObjects($promoted));
    }

    private static function replaceReferences(array $node, string $ref, array $replacement): array
    {
        foreach ($node as $key => $value) {
            if (! is_array($value)) {
                continue;
            }

            if (($value['$ref'] ?? null) === $ref) {
                $description = $value['description'] ?? null;
                $node[$key] = $replacement;
                if ($description !== null) {
                    $node[$key]['description'] = $description;
                }
                continue;
            }

            $node[$key] = static::replaceReferences($value, $ref, $replacement);
        }

        return $node;
    }
}
