<?php declare(strict_types=1);

namespace Osumi\OsumiFramework\Plugins;

/** @internal Immutable typed JSON value created by the original-message analyzer. */
final readonly class OWebsocketJsonValue {
    /**
     * Store a typed value without applying PHP numeric or object-key coercion.
     * Object keys are internally prefixed with a colon; arrays contain a list of nodes.
     * Number values contain the exact JSON number lexeme, not a converted float.
     * This constructor is for the analyzer only, not a general application factory.
     *
     * @param OWebsocketJsonType $type Original JSON type.
     * @param array<array-key, self>|string|bool|null $value Internal typed representation.
     * @return void
     */
    public function __construct(public OWebsocketJsonType $type, private array|string|bool|null $value) {}

    /**
     * Get an object property by its exact decoded name.
     * A missing property returns PHP null; a JSON null is a node of type Null.
     *
     * @param string $name Decoded property name.
     * @return self|null Property node, or null for a missing property or non-object.
     */
    public function getProperty(string $name): ?self {
        return $this->type === OWebsocketJsonType::Object ? ($this->value[':' . $name] ?? null) : null;
    }

    /**
     * List decoded property names in original order without coercing numeric names.
     *
     * @return list<string>|null Names, or null for a non-object.
     */
    public function getPropertyNames(): ?array {
        if ($this->type !== OWebsocketJsonType::Object) {
            return null;
        }
        return array_map(static fn (string $key): string => substr($key, 1), array_keys($this->value));
    }

    /**
     * Return a copy-on-write list of immutable child nodes.
     *
     * @return list<self>|null Items, or null for a non-array.
     */
    public function getItems(): ?array {
        return $this->type === OWebsocketJsonType::Array ? $this->value : null;
    }

    /**
     * Return the decoded JSON string without coercion.
     *
     * @return string|null String value, or null for another type.
     */
    public function getString(): ?string {
        return $this->type === OWebsocketJsonType::String ? $this->value : null;
    }

    /**
     * Return the original number spelling, including exponent and sign.
     * No integer, float, safe-JavaScript or business range is implied.
     *
     * @return string|null Exact number lexeme, or null for another type.
     */
    public function getNumber(): ?string {
        return $this->type === OWebsocketJsonType::Number ? $this->value : null;
    }

    /**
     * Return the original JSON boolean without coercion.
     *
     * @return bool|null Boolean value, or null for another type.
     */
    public function getBoolean(): ?bool {
        return $this->type === OWebsocketJsonType::Boolean ? $this->value : null;
    }
}
