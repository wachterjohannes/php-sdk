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
 * Where and how a client sends the bytes of one file.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class UploadTarget implements \JsonSerializable
{
    /**
     * @param string                    $fileId      the FileInput id this target belongs to
     * @param string|null               $url         absolute https URL, exclusive with $path
     * @param string|null               $path        path under the MCP address, exclusive with $url
     * @param array<string, string>     $headers     headers the client sends with the transfer
     * @param 'omit'|'include'          $credentials whether the client attaches its MCP credential
     * @param string|null               $expiresAt   RFC 3339 timestamp, the advisory latest start of the transfer
     * @param 'PUT'|'POST'              $method
     * @param array<string, mixed>|null $meta        not used for the transfer
     */
    public function __construct(
        public readonly string $fileId,
        public readonly string $credentials,
        public readonly ?string $url = null,
        public readonly ?string $path = null,
        public readonly string $method = 'PUT',
        public readonly ?UploadForm $form = null,
        public readonly array $headers = [],
        public readonly ?string $expiresAt = null,
        public readonly ?array $meta = null,
    ) {
        TargetRules::checkLocation($url, $path);
        TargetRules::checkCredentials($credentials);
        TargetRules::checkExpiry($expiresAt);
        TargetRules::checkHeaders($headers, null !== $path || 'include' === $credentials);

        if ('PUT' !== $method && 'POST' !== $method) {
            throw new InvalidArgumentException('The method must be "PUT" or "POST".');
        }

        if (null !== $form) {
            if ('POST' !== $method) {
                throw new InvalidArgumentException('A form target requires the method "POST".');
            }

            foreach (array_keys($headers) as $name) {
                if (\in_array(strtolower($name), ['content-type', 'content-encoding', 'content-range', 'content-digest', 'repr-digest'], true)) {
                    throw new InvalidArgumentException(\sprintf('A form target must not set the header "%s".', $name));
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws InvalidArgumentException
     */
    public static function fromArray(array $data): self
    {
        $data = TargetRules::withoutNulls($data);
        TargetRules::onlyKnownMembers($data, ['fileId', 'url', 'path', 'method', 'form', 'headers', 'credentials', 'expiresAt', '_meta']);

        foreach (['fileId', 'url', 'path', 'method', 'expiresAt'] as $key) {
            if (isset($data[$key]) && !\is_string($data[$key])) {
                throw new InvalidArgumentException(\sprintf('The target member "%s" must be a string.', $key));
            }
        }

        if (!isset($data['fileId'])) {
            throw new InvalidArgumentException('An upload target needs a "fileId".');
        }

        if (isset($data['form']) && !\is_array($data['form'])) {
            throw new InvalidArgumentException('The target member "form" must be an object.');
        }

        if (isset($data['headers']) && !\is_array($data['headers'])) {
            throw new InvalidArgumentException('The target member "headers" must be an object.');
        }

        if (isset($data['_meta']) && !\is_array($data['_meta'])) {
            throw new InvalidArgumentException('The target member "_meta" must be an object.');
        }

        return new self(
            $data['fileId'],
            TargetRules::checkCredentials($data['credentials'] ?? null),
            $data['url'] ?? null,
            $data['path'] ?? null,
            $data['method'] ?? 'PUT',
            isset($data['form']) ? UploadForm::fromArray($data['form']) : null,
            $data['headers'] ?? [],
            $data['expiresAt'] ?? null,
            $data['_meta'] ?? null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $data = ['fileId' => $this->fileId];

        if (null !== $this->url) {
            $data['url'] = $this->url;
        }

        if (null !== $this->path) {
            $data['path'] = $this->path;
        }

        if ('PUT' !== $this->method) {
            $data['method'] = $this->method;
        }

        if (null !== $this->form) {
            $data['form'] = $this->form;
        }

        if ([] !== $this->headers) {
            $data['headers'] = $this->headers;
        }

        $data['credentials'] = $this->credentials;

        if (null !== $this->expiresAt) {
            $data['expiresAt'] = $this->expiresAt;
        }

        if (null !== $this->meta) {
            $data['_meta'] = $this->meta;
        }

        return $data;
    }
}
