<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Schema\Extension\Files;

use Mcp\Schema\Exception\InvalidArgumentException;

/**
 * Form fields for a target that accepts only multipart/form-data.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class UploadForm implements \JsonSerializable
{
    /**
     * @param list<array{name: string, value: string}> $fields    sent before the file, in array order
     * @param string                                   $fileField name of the form field that carries the file
     */
    public function __construct(
        public readonly array $fields,
        public readonly string $fileField,
    ) {
        self::checkName($fileField);

        foreach ($fields as $field) {
            self::checkName($field['name']);

            if ($field['name'] === $fileField) {
                throw new InvalidArgumentException('A form field must not use the name of the file field.');
            }

            if (1 === preg_match('/[\r\n\0]/', $field['value'])) {
                throw new InvalidArgumentException('A form field value must not contain CR, LF or NUL.');
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        TargetRules::onlyKnownMembers($data, ['fields', 'fileField']);

        if (!\is_array($data['fields'] ?? null) || !\is_string($data['fileField'] ?? null)) {
            throw new InvalidArgumentException('A form needs a "fields" list and a string "fileField".');
        }

        $fields = [];
        foreach ($data['fields'] as $field) {
            if (!\is_array($field) || !\is_string($field['name'] ?? null) || !\is_string($field['value'] ?? null) || [] !== array_diff(array_keys($field), ['name', 'value'])) {
                throw new InvalidArgumentException('A form field needs a string "name" and a string "value".');
            }
            $fields[] = ['name' => $field['name'], 'value' => $field['value']];
        }

        return new self($fields, $data['fileField']);
    }

    /**
     * @return array{fields: list<array{name: string, value: string}>, fileField: string}
     */
    public function jsonSerialize(): array
    {
        return ['fields' => $this->fields, 'fileField' => $this->fileField];
    }

    private static function checkName(string $name): void
    {
        if ('' === $name || 1 === preg_match('/[\x00-\x1F\x7F"\\\\]/', $name)) {
            throw new InvalidArgumentException('A form field name must not be empty or contain a control character, a quote or a backslash.');
        }
    }
}
