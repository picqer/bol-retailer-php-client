<?php

namespace Picqer\BolRetailerV10\OpenApi;

class ModelGenerator
{
    protected static $propTypeMapping = [
        'array' => 'array',
        'string' => 'string',
        'boolean' => 'bool',
        'integer' => 'int',
        'float' => 'float',
        'number' => 'float'
    ];

    protected static $overrideEnumNames = [
        '>=' => 'GTE',
        '<=' => 'LTE',
        '>' => 'GT',
        '<' => 'LT',
    ];

    protected $specs;

    /**
     * @var array<string, string> Schema name of the super model per schema that is one of its subtypes ('oneOf')
     */
    protected $superModels = [];

    /**
     * @var array<string, array> Values per enum that has been generated
     */
    protected $generatedEnums = [];

    public function __construct()
    {
        $this->specs = SwaggerSpecs::loadAll()->getSpecs();

        foreach ($this->specs['components']['schemas'] as $type => $modelSchema) {
            if (! isset($modelSchema['oneOf'])) {
                continue;
            }

            if (! isset($modelSchema['discriminator']['propertyName'])) {
                throw new \Exception("Schema '{$type}' has 'oneOf' without a discriminator, which is not supported");
            }

            foreach ($modelSchema['oneOf'] as $subtypeSchema) {
                $subtype = substr($subtypeSchema['$ref'], strrpos($subtypeSchema['$ref'], '/') + 1);
                if (isset($this->superModels[$subtype])) {
                    throw new \Exception("Schema '{$subtype}' is a subtype of more than one schema, which is not supported");
                }
                $this->superModels[$subtype] = $type;
            }
        }
    }

    public static function run()
    {
        $generator = new static;
        $generator->generateModels();
        $generator->generateEnums();
    }

    public function generateModels(): void
    {
        foreach ($this->specs['components']['schemas'] as $type => $modelSchema) {
            if (isset($modelSchema['oneOf'])) {
                $this->generateSuperModel($type);
            } elseif (! $this->isEnumSchema($modelSchema) && ! $this->isScalarSchema($modelSchema)) {
                $this->generateModel($type);
            }
        }
    }

    public function generateEnums(): void
    {
        foreach ($this->specs['paths'] as $path => $methodsDef) {
            foreach ($methodsDef as $method => $methodDef) {
                foreach ($methodDef['parameters'] ?? [] as $parameterDef) {
                    if (! isset($parameterDef['schema']['enum']) || ! array_values(array_filter($parameterDef['schema']['enum']))) {
                        continue;
                    }

                    $this->generateEnum(
                        ucfirst($this->kebabCaseToCamelCase($methodDef['operationId'] . '-' . $parameterDef['name'])),
                        static::$propTypeMapping[$parameterDef['schema']['type']],
                        $parameterDef['schema']['enum']
                    );
                }
            }
        }

        foreach ($this->specs['components']['schemas'] as $type => $modelSchema) {
            if ($this->isEnumSchema($modelSchema) && array_values(array_filter($modelSchema['enum']))) {
                $this->generateEnum(
                    $this->getType('#/components/schemas/' . $type),
                    static::$propTypeMapping[$modelSchema['type']],
                    $modelSchema['enum']
                );
            }

            foreach ($modelSchema['properties'] ?? [] as $property => $propertyDef) {
                if (! isset($propertyDef['enum']) || ! array_values(array_filter($propertyDef['enum']))) {
                    continue;
                }

                $this->generateEnum(
                    ucfirst($this->kebabCaseToCamelCase($type . '-' . $property)),
                    static::$propTypeMapping[$propertyDef['type']],
                    $propertyDef['enum']
                );
            }
        }
    }

    /**
     * Generates an abstract model for a schema that is one of several subtypes ('oneOf'). The subtypes extend it,
     * and constructFromArray() creates the subtype that matches the discriminator in the data.
     */
    public function generateSuperModel($type): void
    {
        $modelSchema = $this->specs['components']['schemas'][$type];
        $type = $this->getType('#/components/schemas/' . $type);
        $discriminator = $modelSchema['discriminator']['propertyName'];

        $mapping = $modelSchema['discriminator']['mapping'] ?? [];
        if (! $mapping) {
            foreach ($modelSchema['oneOf'] as $subtypeSchema) {
                $mapping[substr($subtypeSchema['$ref'], strrpos($subtypeSchema['$ref'], '/') + 1)] = $subtypeSchema['$ref'];
            }
        }

        $subtypes = array_map(fn (string $ref): string => $this->getType($ref), $mapping);

        echo $type . "...";

        $code = [];
        $code[] = '<?php';
        $code[] = '';
        $code[] = sprintf('namespace %s;', $this->getModelNamespace());
        $code[] = '';
        $code[] = '// This class is auto generated by OpenApi\ModelGenerator';
        $code[] = sprintf('abstract class %s extends AbstractModel', $type);
        $code[] = '{';
        $code[] = '    /**';
        $code[] = $this->wrapComment(sprintf(
            'Creates an instance of the subtype of %s that matches the \'%s\' in the data: %s.',
            $type,
            $discriminator,
            implode(', ', array_unique($subtypes))
        ), '     * ');
        $code[] = '     * @param array $data Associative array with field values';
        $code[] = '     * @return AbstractModel';
        $code[] = '     */';
        $code[] = '    #[\\Override]';
        $code[] = '    public static function constructFromArray(array $data): AbstractModel';
        $code[] = '    {';
        $code[] = '        if (static::class !== self::class) {';
        $code[] = '            return parent::constructFromArray($data);';
        $code[] = '        }';
        $code[] = '';
        $code[] = sprintf('        $%s = $data[\'%s\'] ?? null;', $this->kebabCaseToCamelCase($discriminator), $discriminator);
        $code[] = sprintf('        if ($%s instanceof \BackedEnum) {', $this->kebabCaseToCamelCase($discriminator));
        $code[] = sprintf('            $%1$s = $%1$s->value;', $this->kebabCaseToCamelCase($discriminator));
        $code[] = '        }';
        $code[] = '';
        $code[] = sprintf('        $subtype = match ($%s) {', $this->kebabCaseToCamelCase($discriminator));
        foreach ($subtypes as $value => $subtype) {
            $code[] = sprintf('            \'%s\' => %s::class,', $value, $subtype);
        }
        $code[] = '            default => throw new \UnexpectedValueException(sprintf(';
        $code[] = sprintf('                \'Unknown %s %%s for %s\',', $discriminator, $type);
        $code[] = sprintf('                var_export($%s, true)', $this->kebabCaseToCamelCase($discriminator));
        $code[] = '            )),';
        $code[] = '        };';
        $code[] = '';
        $code[] = '        return $subtype::constructFromArray($data);';
        $code[] = '    }';
        $code[] = '}';
        $code[] = '';

        file_put_contents(__DIR__ . '/../Model/' . $type . '.php', implode("\n", $code));

        echo "ok\n";
    }

    public function generateModel($type): void
    {
        $modelSchema = $this->specs['components']['schemas'][$type];
        $superModel = isset($this->superModels[$type])
            ? $this->getType('#/components/schemas/' . $this->superModels[$type])
            : 'AbstractModel';
        $type = $this->getType('#/components/schemas/' . $type);

        echo $type . "...";

        $code = [];
        $code[] = '<?php';
        $code[] = '';
        $code[] = sprintf('namespace %s;', $this->getModelNamespace());
        $code[] = '';
        $code[] = sprintf('use %s;', $this->getEnumNamespace());
        $code[] = '';
        $code[] = '// This class is auto generated by OpenApi\ModelGenerator';
        $code[] = sprintf('class %s extends %s', $type, $superModel);
        $code[] = '{';
        $this->generateSchema($type, $modelSchema, $code);
        $this->generateFields($type, $modelSchema, $code);
        $this->generateDateTimeGetters($modelSchema, $code);
        $this->generateMonoFieldAccessors($modelSchema, $code);
        $code[] = '}';
        $code[] = '';

        file_put_contents(__DIR__ . '/../Model/' . $type . '.php', implode("\n", $code));

        echo "ok\n";
    }

    public function generateEnum($name, $type, $values): void
    {
        if (isset($this->generatedEnums[$name])) {
            if ($this->generatedEnums[$name] !== $values) {
                throw new \Exception("Enum '{$name}' is defined more than once, with different values");
            }
            return;
        }
        $this->generatedEnums[$name] = $values;

        echo $name . "...";

        $code = [];
        $code[] = '<?php';
        $code[] = '';
        $code[] = sprintf('namespace %s;', $this->getEnumNamespace());
        $code[] = '';
        $code[] = '// This class is auto generated by OpenApi\ModelGenerator';
        $code[] = sprintf('enum %s: %s', $name, $type);
        $code[] = '{';
        $this->generateEnumFields($values, $code);
        $code[] = '}';
        $code[] = '';

        file_put_contents(__DIR__ . '/../Enum/' . $name . '.php', implode("\n", $code));

        echo "ok\n";
    }

    protected function generateSchema(string $type, array $modelSchema, array &$code): void
    {
        $code[] = '    /**';
        $code[] = '     * Returns the definition of the model: an associative array with field names as key and';
        $code[] = '     * field definition as value. The field definition contains of';
        $code[] = '     * model: Model class or null if it is a scalar type';
        $code[] = '     * array: Boolean whether it is an array';
        $code[] = '     * @return array The model definition';
        $code[] = '     */';
        $code[] = '    public function getModelDefinition(): array';
        $code[] = '    {';
        $code[] = '        return [';

        foreach ($modelSchema['properties'] ?? [] as $name => $propDefinition) {
            $property = $this->resolveProperty($type, $name, $propDefinition);

            $code[] = sprintf(
                '            \'%s\' => [ \'model\' => %s, \'enum\' => %s, \'array\' => %s ],',
                $this->kebabCaseToCamelCase($name),
                $property['model'] === null ? 'null' : $property['model'] . '::class',
                $property['enum'] === null ? 'null' : $property['enum'] . '::class',
                $property['array'] ? 'true' : 'false'
            );
        }

        $code[] = '        ];';
        $code[] = '    }';
    }

    /**
     * Resolves how a property is mapped: to a model, an enum or a scalar value, and whether it is an array.
     * @return array{model: ?string, enum: ?string, array: bool, doc: string}
     */
    protected function resolveProperty(string $type, string $name, array $propDefinition): array
    {
        if (isset($propDefinition['$ref'])) {
            return $this->resolveReference($propDefinition['$ref']) + ['array' => false];
        }

        if (($propDefinition['type'] ?? null) === 'array') {
            if (! isset($propDefinition['items']['$ref'])) {
                return ['model' => null, 'enum' => null, 'array' => true, 'doc' => 'array'];
            }

            $items = $this->resolveReference($propDefinition['items']['$ref']);
            if ($items['enum'] !== null) {
                throw new \Exception("Property '{$type}.{$name}' is an array of enums, which is not supported");
            }

            return ['model' => $items['model'], 'enum' => null, 'array' => true, 'doc' => $items['doc'] . '[]'];
        }

        if (isset($propDefinition['enum'])) {
            $enum = 'Enum\\' . ucfirst($this->kebabCaseToCamelCase($type . '-' . $name));
            return ['model' => null, 'enum' => $enum, 'array' => false, 'doc' => $enum];
        }

        if (isset($propDefinition['type'])) {
            return [
                'model' => null,
                'enum' => null,
                'array' => false,
                'doc' => static::$propTypeMapping[$propDefinition['type']],
            ];
        }

        // TODO create exception class for this one
        throw new \Exception('Unknown property definition');
    }

    /**
     * Resolves a reference to a schema: a model, or an enum or scalar value for schemas that are no object.
     * @return array{model: ?string, enum: ?string, doc: string}
     */
    protected function resolveReference(string $ref): array
    {
        $schema = $this->specs['components']['schemas'][substr($ref, strrpos($ref, '/') + 1)] ?? null;

        if ($schema !== null && $this->isEnumSchema($schema)) {
            $enum = 'Enum\\' . $this->getType($ref);
            return ['model' => null, 'enum' => $enum, 'doc' => $enum];
        }

        if ($schema !== null && $this->isScalarSchema($schema)) {
            return ['model' => null, 'enum' => null, 'doc' => static::$propTypeMapping[$schema['type']]];
        }

        return ['model' => $this->getType($ref), 'enum' => null, 'doc' => $this->getType($ref)];
    }

    protected function isEnumSchema(array $schema): bool
    {
        return isset($schema['enum']) && ! isset($schema['properties']);
    }

    protected function isScalarSchema(array $schema): bool
    {
        return isset($schema['type'], static::$propTypeMapping[$schema['type']])
            && $schema['type'] !== 'array'
            && ! isset($schema['enum'])
            && ! isset($schema['properties']);
    }

    protected function generateFields(string $type, array $modelSchema, array &$code): void
    {
        foreach ($modelSchema['properties'] ?? [] as $name => $propDefinition) {
            $propType = $this->resolveProperty($type, $name, $propDefinition)['doc'];

            $code[] = '';
            $code[] = '    /**';

            if (isset($propDefinition['description']) || isset($this->specs['components']['schemas'][$propType]['description'])) {
                $code[] = $this->wrapComment(sprintf('@var %s %s', $propType, $propDefinition['description'] ?? $this->specs['components']['schemas'][$propType]['description']), '     * ');
            } else {
                $code[] = sprintf('     * @var %s', $propType);
            }

            $code[] = '     */';

            if (isset($propDefinition['type']) && $propDefinition['type'] == 'array') {
                $code[] = sprintf('    public $%s = [];', $this->kebabCaseToCamelCase($name));
            } else {
                $code[] = sprintf('    public $%s;', $this->kebabCaseToCamelCase($name));
            }
        }
    }

    protected function generateEnumFields(array $values, array &$code): void
    {
        foreach ($values as $value) {
            $code[] = sprintf('    case %s = \'%s\';', $this->getEnumName($value), $value);
        }
    }

    protected function generateDateTimeGetters(array $modelSchema, array &$code): void
    {
        foreach ($modelSchema['properties'] ?? [] as $name => $propDefinition) {
            if (strpos($name, 'DateTime') === false) {
                continue;
            }

            $code[] = '';
            $code[] = sprintf('    public function get%s(): ?\DateTime', ucfirst($name));
            $code[] = '    {';
            $code[] = sprintf('        if (empty($this->%s)) {', $name);
            $code[] = '            return null;';
            $code[] = '        }';
            $code[] = '';
            if ($modelSchema['x-tolerant-getters'] ?? false) {
                $code[] = sprintf('        return new \DateTime($this->%s);', $name);
            } else {
                $code[] = sprintf('        return \DateTime::createFromFormat(\DateTime::ATOM, $this->%s);', $name);
            }
            $code[] = '    }';
        }
    }

    protected function generateMonoFieldAccessors(array $modelSchema, array &$code): void
    {
        $monoFields = $this->getFieldsWithMonoFieldModelType($modelSchema);

        foreach ($monoFields as $fieldName => $fieldProps) {
            if ($fieldProps['monoFieldType'] == 'array') {
                continue;
            }

            $accessorName = $fieldProps['monoFieldName'];
            $accessorFullName = $accessorName;

            if (strpos(strtolower($accessorName), substr(strtolower($fieldName), 0, -1)) === false) {
                $accessorFullName = $fieldName . ucfirst($accessorName);
            }

            if (isset(static::$propTypeMapping[$fieldProps['monoFieldType']])) {
                $accessorTypePhp = static::$propTypeMapping[$fieldProps['monoFieldType']];
            } else {
                $accessorTypePhp = $fieldProps['monoFieldType'];
            }
            $accessorTypeDoc = $accessorTypePhp;

            $code[] = '';

            if ($fieldProps['array']) {
                $code[] = '    /**';
                $code[] = sprintf('     * Returns an array with the %ss from %s.', $accessorName, $fieldName);
                $code[] = sprintf('     * @return %s[] %ss from %s.', $accessorTypeDoc, ucfirst($accessorName), $fieldName);
                $code[] = '     */';
                $code[] = sprintf('    public function get%ss(): array', ucfirst($accessorFullName));
                $code[] = '    {';
                $code[] = '        return array_map(function ($model) {';
                $code[] = sprintf('            return $model->%s;', $fieldProps['monoFieldName']);
                $code[] = sprintf('        }, $this->%s);', $fieldName);
                $code[] = '    }';
            } else {
                $nullable = $fieldProps['nullable'];

                $code[] = '    /**';
                $code[] = sprintf('     * Returns %s from %s.', $accessorName, $fieldName);
                $code[] = sprintf('     * @return %s%s %s from %s.', $accessorTypeDoc, $nullable ? '|null' : '', ucfirst($accessorName), $fieldName);
                $code[] = '     */';
                $code[] = sprintf('    public function get%s(): %s%s', ucfirst($accessorFullName), $nullable ? '?' : '', $accessorTypePhp);
                $code[] = '    {';
                $code[] = sprintf('        return $this->%s%s->%s;', $fieldName, $nullable ? '?' : '', $fieldProps['monoFieldName']);
                $code[] = '    }';
            }

            $code[] = '';

            if ($fieldProps['array']) {
                $code[] = '    /**';
                $code[] = sprintf('     * Sets %s by an array of %ss.', $fieldName, $accessorName);
                $code[] = sprintf('     * @param %s[] $%ss %ss for %s.', $accessorTypeDoc, $accessorName, ucfirst($accessorName), $fieldName);
                $code[] = '     */';
                $code[] = sprintf('    public function set%ss(array $%ss): void', ucfirst($accessorFullName), $accessorName);
                $code[] = '    {';
                $code[] = sprintf('        $this->%s = array_map(function ($%s) {', $fieldName, $fieldProps['monoFieldName']);
                $code[] = sprintf('            return %s::constructFromArray([\'%s\' => $%s]);', $fieldProps['fieldType'], $fieldProps['monoFieldName'], $fieldProps['monoFieldName']);
                $code[] = sprintf('        }, $%ss);', $accessorName);
                $code[] = '    }';
            } else {
                $code[] = '    /**';
                $code[] = sprintf('     * Sets %s by %s.', $fieldName, $accessorName);
                $code[] = sprintf('     * @param %s $%s %s for %s.', $accessorTypeDoc, $accessorName, ucfirst($accessorName), $fieldName);
                $code[] = '     */';
                $code[] = sprintf('    public function set%s(%s $%s): void', ucfirst($accessorFullName), $accessorTypePhp, $accessorName);
                $code[] = '    {';
                $code[] = sprintf('        $this->%s = %s::constructFromArray([\'%s\' => $%s]);', $fieldName, $fieldProps['fieldType'], $fieldProps['monoFieldName'], $fieldProps['monoFieldName']);
                $code[] = '    }';
            }

            if ($fieldProps['array']) {
                $code[] = '';
                $code[] = '    /**';
                $code[] = sprintf('     * Adds a new %s to %s by %s.', $fieldProps['fieldType'], $fieldName, $accessorName);
                $code[] = sprintf('     * @param %s $%s %s for the %s to add.', $accessorTypeDoc, $accessorName, ucfirst($accessorName), $fieldProps['fieldType']);
                $code[] = '     */';
                $code[] = sprintf('    public function add%s(%s $%s): void', ucfirst($accessorFullName), $accessorTypePhp, $accessorName);
                $code[] = '    {';
                $code[] = sprintf('        $this->%s[] = %s::constructFromArray([\'%s\' => $%s]);', $fieldName, $fieldProps['fieldType'], $fieldProps['monoFieldName'], $fieldProps['monoFieldName']);
                $code[] = '    }';
            }
        }
    }


    protected function getType(string $ref): string
    {
        //strip #/components/schemas/
        $type = substr($ref, strrpos($ref, '/') + 1);

        // There are some weird types like 'delivery windows for inbound shipments.', uppercase and concat
        $type = str_replace(['.', ','], '', $type);
        $words = explode(' ', $type);
        $words = array_map(function ($word) {
            return ucfirst($word);
        }, $words);
        $type = implode('', $words);

        // Classname 'Return' is not allowed in php <= 7
        if ($type == 'Return') {
            $type = 'ReturnObject';
        }

        return $type;
    }

    protected function getModelNamespace(): string
    {
        $namespace = substr(__NAMESPACE__, 0, strrpos(__NAMESPACE__, '\\'));
        return $namespace . '\Model';
    }

    protected function getEnumNamespace(): string
    {
        $namespace = substr(__NAMESPACE__, 0, strrpos(__NAMESPACE__, '\\'));
        return $namespace . '\Enum';
    }

    protected function getFieldsWithMonoFieldModelType(array $modelSchema): array
    {
        $fields = [];

        foreach ($modelSchema['properties'] ?? [] as $propName => $propDefinition) {
            $isArray = null;
            if (isset($propDefinition['$ref'])) {
                $propType = $this->getType($propDefinition['$ref']);
                $isArray = false;
            } elseif (isset($propDefinition['items']['$ref'])) {
                $propType = $this->getType($propDefinition['items']['$ref']);
                $isArray = true;
            } else {
                $propType = $propDefinition['type'] ?? null;
            }

            if ($propType === null || ! isset($this->specs['components']['schemas'][$propType])) {
                continue;
            }

            if (count($this->specs['components']['schemas'][$propType]['properties'] ?? []) != 1) {
                continue;
            }

            $subPropName = array_keys($this->specs['components']['schemas'][$propType]['properties'])[0];

            $subProp = $this->specs['components']['schemas'][$propType]['properties'][$subPropName];
            if (isset($subProp['type'])) {
                $subPropType = $subProp['type'];
            } elseif (isset($subProp['$ref'])) {
                $subPropType = $this->resolveReference($subProp['$ref'])['doc'];
            } else {
                throw new \Exception('Unknown sub property type');
            }

            $isGuaranteed = in_array($propName, $modelSchema['required'] ?? [])
                && in_array($subPropName, $this->specs['components']['schemas'][$propType]['required'] ?? []);

            $fields[$propName] = [
                'fieldType' => $propType,
                'monoFieldName' => $subPropName,
                'monoFieldType' => $subPropType,
                'array' => $isArray,
                'nullable' => ($modelSchema['x-tolerant-getters'] ?? false) && ! $isGuaranteed,
            ];
        }

        return $fields;
    }

    protected function kebabCaseToCamelCase(string $name): string
    {
        // Fix for bug in specs where name contains spaces (e.g. 'get packing list')
        $name = str_replace(' ', '-', $name);

        $nameElems = explode('-', $name);
        for ($i = 1; $i < count($nameElems); $i++) {
            $nameElems[$i] = ucfirst($nameElems[$i]);
        }
        return implode('', $nameElems);
    }

    protected function getEnumName(string $name): string
    {
        $name = preg_replace('/[\-\s\/]+/', '_', $name);

        if (isset(static::$overrideEnumNames[$name])) {
            $name = static::$overrideEnumNames[$name];
        }

        // We add the first `_` for enums starting with a integer character
        $prefix = is_numeric($name[0]) ? '_' : '';

        return $prefix . strtoupper($name);
    }

    protected function wrapComment(string $comment, string $linePrefix, int $maxLength = 120): string
    {
        $wordWrapped = wordwrap(strip_tags($comment), $maxLength - strlen($linePrefix));
        return $linePrefix . trim(str_replace("\n", "\n{$linePrefix}", $wordWrapped));
    }
}
