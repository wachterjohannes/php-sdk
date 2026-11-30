<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Client\Extension\Files;

use Http\Discovery\Psr17FactoryDiscovery;
use Mcp\Client\Exception\RuntimeException;
use Mcp\Client\Transport\NoRedirects;
use Mcp\Schema\Extension\Files\DownloadTarget;
use Mcp\Schema\Extension\Files\FileInput;
use Mcp\Schema\Extension\Files\UploadTarget;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Sends and fetches the bytes of a file over HTTPS, outside JSON-RPC.
 *
 * Assumptions: only `url` targets with `credentials: "omit"` are supported, so no MCP credential is ever sent.
 * A multipart body is built in memory.
 *
 * @author Johannes Wachter <johannes@sulu.io>
 */
final class FileTransfer
{
    private const PUT_ATTEMPTS = 2;
    private const CHUNK = 65536;

    private readonly ClientInterface $http;
    private readonly RequestFactoryInterface $requests;
    private readonly StreamFactoryInterface $streams;

    public function __construct(
        private readonly FileTransferPolicy $policy,
        ?ClientInterface $http = null,
        ?RequestFactoryInterface $requests = null,
        ?StreamFactoryInterface $streams = null,
    ) {
        $this->http = null !== $http ? NoRedirects::apply($http) : NoRedirects::discover();
        $this->requests = $requests ?? Psr17FactoryDiscovery::findRequestFactory();
        $this->streams = $streams ?? Psr17FactoryDiscovery::findStreamFactory();
    }

    /**
     * @throws RuntimeException if the target is refused or the transfer fails
     */
    public function upload(UploadTarget $target, FileInput $file, StreamInterface $bytes): void
    {
        $url = $this->checkTarget($target->url, $target->path, $target->credentials, $target->expiresAt);

        if ($bytes->getSize() !== $file->size) {
            throw new RuntimeException(\sprintf('The file "%s" is not the declared %d bytes.', $file->id, $file->size));
        }

        if (null !== $target->form) {
            [$body, $contentType] = $this->multipart($target, $file, $bytes);
            $headers = $target->headers + ['Content-Type' => $contentType];
        } else {
            $body = $bytes;
            $headers = $target->headers;
        }

        $attempts = 'PUT' === $target->method ? self::PUT_ATTEMPTS : 1;

        for ($try = 1;; ++$try) {
            $request = $this->requests->createRequest($target->method, $url)->withBody($body);
            foreach ($headers as $name => $value) {
                $request = $request->withHeader($name, $value);
            }
            $request = $request->withHeader('Content-Length', (string) $body->getSize());

            try {
                $body->rewind();
                $response = $this->http->sendRequest($request);
            } catch (ClientExceptionInterface $e) {
                if ($try < $attempts) {
                    continue;
                }
                throw new RuntimeException(\sprintf('The upload of file "%s" failed.', $file->id), 0, $e);
            }

            $status = $response->getStatusCode();
            if ($status >= 200 && $status < 300) {
                return;
            }

            if ($try < $attempts && $status >= 500) {
                continue;
            }

            throw new RuntimeException(\sprintf('The upload target answered %d for file "%s".', $status, $file->id));
        }
    }

    /**
     * Fetches a file into $directory and returns its path.
     *
     * The directory must be one the client controls and nothing runs or loads configuration from. The file gets
     * a safe base name and never replaces an existing file.
     *
     * @throws RuntimeException if the target is refused, the transfer fails or the file fails a check
     */
    public function download(DownloadTarget $target, string $directory): string
    {
        $url = $this->checkTarget($target->url, $target->path, $target->credentials, $target->expiresAt);

        if (!is_dir($directory)) {
            throw new RuntimeException(\sprintf('The download directory "%s" does not exist.', $directory));
        }

        if (null !== $this->policy->maxDownloadBytes && $target->size > $this->policy->maxDownloadBytes) {
            throw new RuntimeException('The file is larger than this client saves.');
        }

        $request = $this->requests->createRequest('GET', $url);
        foreach ($target->headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        try {
            $response = $this->http->sendRequest($request);
        } catch (ClientExceptionInterface $e) {
            throw new RuntimeException('The download failed.', 0, $e);
        }

        if (200 !== $response->getStatusCode()) {
            throw new RuntimeException(\sprintf('The download target answered %d.', $response->getStatusCode()));
        }

        $path = $directory.\DIRECTORY_SEPARATOR.self::safeName($target->name);
        $handle = @fopen($path, 'x');
        if (false === $handle) {
            throw new RuntimeException('The file already exists or cannot be created.');
        }

        try {
            $this->copyChecked($response, $handle, $target);
        } catch (RuntimeException $e) {
            fclose($handle);
            @unlink($path);
            throw $e;
        }

        fclose($handle);
        @chmod($path, 0o600);

        return $path;
    }

    /**
     * @param resource $handle
     */
    private function copyChecked(ResponseInterface $response, $handle, DownloadTarget $target): void
    {
        $body = $response->getBody();
        $hash = hash_init('sha256');
        $total = 0;

        while (!$body->eof()) {
            $chunk = $body->read(self::CHUNK);
            $total += \strlen($chunk);

            if ($total > $target->size) {
                throw new RuntimeException('The download is larger than its declared size.');
            }

            hash_update($hash, $chunk);
            fwrite($handle, $chunk);
        }

        if ($total !== $target->size) {
            throw new RuntimeException('The download is smaller than its declared size.');
        }

        if (null !== $target->digest) {
            $actual = rtrim(strtr(base64_encode(hash_final($hash, true)), '+/', '-_'), '=');
            if (!hash_equals($target->digest->value, $actual)) {
                throw new RuntimeException('The digest of the download does not match.');
            }
        }
    }

    private function checkTarget(?string $url, ?string $path, string $credentials, ?string $expiresAt): string
    {
        if (null === $url || null !== $path || 'omit' !== $credentials) {
            throw new RuntimeException('This client supports only url targets with credentials "omit".');
        }

        if (!$this->policy->allows($url)) {
            throw new RuntimeException('The target is not on an allowed origin.');
        }

        if (null !== $expiresAt && strtotime($expiresAt) < time()) {
            throw new RuntimeException('The target has expired.');
        }

        return $url;
    }

    /**
     * @return array{StreamInterface, string}
     */
    private function multipart(UploadTarget $target, FileInput $file, StreamInterface $bytes): array
    {
        $form = $target->form;
        \assert(null !== $form);

        $boundary = bin2hex(random_bytes(16));
        $body = $this->streams->createStreamFromFile('php://temp', 'w+b');

        $quote = static fn (string $v): string => str_replace(['"', "\r", "\n"], ['%22', '%0D', '%0A'], $v);

        foreach ($form->fields as $field) {
            $body->write(\sprintf("--%s\r\nContent-Disposition: form-data; name=\"%s\"\r\n\r\n%s\r\n", $boundary, $quote($field['name']), $field['value']));
        }

        $base = null !== $file->name ? basename(str_replace('\\', '/', $file->name)) : '';
        $filename = '' === $base || '.' === $base || '..' === $base ? 'file' : $base;
        $type = 1 === preg_match('#^[A-Za-z0-9!\#$&^_.+-]+/[A-Za-z0-9!\#$&^_.+-]+$#', $file->mimeType) ? $file->mimeType : 'application/octet-stream';

        $body->write(\sprintf("--%s\r\nContent-Disposition: form-data; name=\"%s\"; filename=\"%s\"\r\nContent-Type: %s\r\n\r\n", $boundary, $quote($form->fileField), $quote($filename), $type));
        $bytes->rewind();
        while (!$bytes->eof()) {
            $body->write($bytes->read(self::CHUNK));
        }
        $body->write(\sprintf("\r\n--%s--\r\n", $boundary));

        return [$body, 'multipart/form-data; boundary='.$boundary];
    }

    private static function safeName(?string $name): string
    {
        $base = null !== $name ? basename(str_replace('\\', '/', $name)) : '';
        $base = ltrim(preg_replace('/[\x00-\x1F\x7F]/', '', $base) ?? '', '.');

        return '' === $base ? 'download' : $base;
    }
}
