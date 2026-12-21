<?php

namespace Picqer\BolRetailerV10\OpenApi;

class SwaggerSpecs
{
    private $specs = [];

    public function __construct($specs = [])
    {
        $this->specs = $specs;
    }

    /**
     * Loads and merges all specifications listed in SpecsDownloader::SPECS, in that order.
     */
    public static function loadAll(): SwaggerSpecs
    {
        $result = null;

        foreach (SpecsDownloader::SPECS as $spec) {
            $specs = (new SwaggerSpecs())->load(__DIR__ . DIRECTORY_SEPARATOR . $spec['target']);

            if (isset($spec['excludePaths'])) {
                $specs = $specs->withoutPaths($spec['excludePaths']);
            }

            $result = $result === null ? $specs : $result->merge($specs);
        }

        return $result
            ->withSingleAllOfUnwrapped()
            ->withEnumListsSplit()
            ->withInlineObjectsAsSchemas()
            ->withoutUnusedSchemas();
    }

    public function load(string $file): SwaggerSpecs
    {
        $content = file_get_contents($file);
        $content = $this->replaceErroneousCharacters($content);

        $this->specs = json_decode($content, true);

        return $this;
    }

    private function replaceErroneousCharacters(string $content): string
    {
        $replacements = [
            hex2bin('e28082') => ' ', // 'ENSP' space
        ];

        return str_replace(array_keys($replacements), array_values($replacements), $content);
    }

    public function getSpecs(): array
    {
        return $this->specs;
    }

    public function merge(SwaggerSpecs $specs): SwaggerSpecs
    {
        $resultSpecs = $this->specs;
        $otherSpecs = $specs->getSpecs();

        $resultSpecs['paths'] = array_merge($resultSpecs['paths'], $otherSpecs['paths']);
        $resultSpecs['components']['schemas'] = array_merge($resultSpecs['components']['schemas'], $otherSpecs['components']['schemas']);

        return new SwaggerSpecs($resultSpecs);
    }

    /**
     * Removes the paths that match the regular expression.
     * @param non-empty-string $pattern
     */
    public function withoutPaths(string $pattern): SwaggerSpecs
    {
        $resultSpecs = $this->specs;

        foreach (array_keys($resultSpecs['paths']) as $path) {
            if (preg_match($pattern, $path)) {
                unset($resultSpecs['paths'][$path]);
            }
        }

        return new SwaggerSpecs($resultSpecs);
    }

    /**
     * Replaces an 'allOf' with a single reference by that reference. The specifications use this to add 'nullable'
     * or a description to a reference: {"nullable": true, "allOf": [{"$ref": "..."}]}.
     */
    public function withSingleAllOfUnwrapped(): SwaggerSpecs
    {
        return new SwaggerSpecs($this->unwrapSingleAllOf($this->specs));
    }

    private function unwrapSingleAllOf(array $node): array
    {
        if (isset($node['allOf']) && count($node['allOf']) === 1 && isset($node['allOf'][0]['$ref'])) {
            $ref = $node['allOf'][0]['$ref'];
            unset($node['allOf']);
            $node = ['$ref' => $ref] + $node;
        }

        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $node[$key] = $this->unwrapSingleAllOf($value);
            }
        }

        return $node;
    }

    /**
     * Splits an enum that the specifications define as one comma separated string into its values, for example
     * ["SUFFICIENT, INSUFFICIENT"] into ["SUFFICIENT", "INSUFFICIENT"].
     */
    public function withEnumListsSplit(): SwaggerSpecs
    {
        return new SwaggerSpecs($this->splitEnumLists($this->specs));
    }

    private function splitEnumLists(array $node): array
    {
        $enum = $node['enum'] ?? null;
        $isList = is_array($enum) && count($enum) === 1 && is_string($enum[0] ?? null);

        if ($isList && preg_match('/^[\w\-]+(, ?[\w\-]+)+$/', $enum[0])) {
            $node['enum'] = preg_split('/, ?/', $enum[0]);
        }

        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $node[$key] = $this->splitEnumLists($value);
            }
        }

        return $node;
    }

    /**
     * Moves objects that are defined inline in a property (or in the items of an array property) to a schema of
     * their own, named after the schema and the property. The ModelGenerator then creates a model for them.
     */
    public function withInlineObjectsAsSchemas(): SwaggerSpecs
    {
        $resultSpecs = $this->specs;
        $schemas = &$resultSpecs['components']['schemas'];

        // New schemas are appended to the list, so they are checked for inline objects too
        $types = array_keys($schemas);
        for ($i = 0; $i < count($types); $i++) {
            $type = $types[$i];

            foreach ($schemas[$type]['properties'] ?? [] as $property => $definition) {
                if ($this->isInlineObject($definition)) {
                    $newType = $type . ucfirst($property);
                    $schemas[$type]['properties'][$property] = $this->moveToSchema($schemas, $newType, $definition);
                    $types[] = $newType;
                } elseif (($definition['type'] ?? null) === 'array' && $this->isInlineObject($definition['items'] ?? [])) {
                    $newType = $type . ucfirst($this->singular($property));
                    $schemas[$type]['properties'][$property]['items'] = $this->moveToSchema($schemas, $newType, $definition['items']);
                    $types[] = $newType;
                }
            }
        }

        return new SwaggerSpecs($resultSpecs);
    }

    private function isInlineObject(array $definition): bool
    {
        return ($definition['type'] ?? null) === 'object' && isset($definition['properties']);
    }

    private function moveToSchema(array &$schemas, string $type, array $definition): array
    {
        if (isset($schemas[$type])) {
            throw new \Exception("Can't move inline object to schema '{$type}', the schema already exists");
        }

        $schemas[$type] = $definition;

        return array_filter([
            '$ref' => '#/components/schemas/' . $type,
            'description' => $definition['description'] ?? null,
        ]);
    }

    private function singular(string $word): string
    {
        if (str_ends_with($word, 'ies')) {
            return substr($word, 0, -3) . 'y';
        }

        if (str_ends_with($word, 's') && ! str_ends_with($word, 'ss')) {
            return substr($word, 0, -1);
        }

        return $word;
    }

    /**
     * Removes schemas that are not used by any path, directly or through other schemas.
     */
    public function withoutUnusedSchemas(): SwaggerSpecs
    {
        $resultSpecs = $this->specs;
        $schemas = $resultSpecs['components']['schemas'];

        $used = [];
        $toCheck = $this->getReferencedSchemas($resultSpecs['paths']);
        while ($toCheck) {
            $type = array_pop($toCheck);
            if (isset($used[$type]) || ! isset($schemas[$type])) {
                continue;
            }

            $used[$type] = true;
            $toCheck = array_merge($toCheck, $this->getReferencedSchemas($schemas[$type]));
        }

        $resultSpecs['components']['schemas'] = array_intersect_key($schemas, $used);

        return new SwaggerSpecs($resultSpecs);
    }

    private function getReferencedSchemas(array $node): array
    {
        preg_match_all('~"#/components/schemas/([^"]+)"~', (string) json_encode($node, JSON_UNESCAPED_SLASHES), $matches);

        return array_unique($matches[1]);
    }
}
