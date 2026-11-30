# File uploads and downloads

> **Experimental.** The extension `io.modelcontextprotocol/files` is a
> [draft of the File Uploads working group](https://github.com/modelcontextprotocol/experimental-ext-file-uploads/blob/main/specification/draft/file-uploads.md),
> not yet a SEP. It needs protocol revision `2026-07-28` and can change before it is final. The SDK follows the draft
> as of its first revision. Elicitation and resources are not part of it.

The extension moves files between a client and a tool without the bytes entering the model's context. A small file
travels inline in the call. A larger one goes straight to a storage target: the server answers the call with an
`upload_required` result, the client sends the bytes to the target and then retries the call.

## Server

Enable the extension, give the server a `requestState` key and mark the file parameter with `#[FileArgument]`.
The binder ties each upload request to the tool, its arguments and the caller.

```php
use Mcp\Schema\Extension\Files\FileInputDescriptor;
use Mcp\Schema\Extension\Files\FilesExtension;
use Mcp\Server\Extension\Files\FileArgument;
use Mcp\Server\Extension\Files\FileUploads;
use Mcp\Server\RequestContext;
use Mcp\Server\Stateless\OriginatingRequestBinder;

$settings = new FilesExtension(upload: true, maxInlineBytes: 64 * 1024);
$uploads = new FileUploads($settings, $provider);

$server = Server::builder()
    ->enableExtension($settings)
    ->setRequestState($key, binder: new OriginatingRequestBinder())
    ->addTool(
        static function (RequestContext $context, string $folder, #[FileArgument(accept: ['application/pdf'], maxSize: 10_000_000)] array $file) use ($uploads): mixed {
            $received = $uploads->receive($context, [$file], new FileInputDescriptor(['application/pdf'], 10_000_000));

            if (!is_array($received)) {
                return $received; // a rejection or an upload request
            }

            $bytes = $received[$file['id']]->contents();
            // ...
        },
        name: 'save_to_folder',
    )
    ->build();
```

`FileUploads::receive()` checks size, type and digest of inline files. For a file sent out of band it asks the
`UploadTargetProviderInterface` for a target, returns the upload request, and on the retry asks the provider to confirm
that the bytes arrived. The tool only runs after that. A provider should issue targets that write to a staging
location, enforce the declared size and accept one write.

Call `receive()` once with every file argument of the call. The upload request must list all files sent out of band.

A tool may return any `ExtensionResultInterface` from `tools/call`. The server sends it as it is.

Not covered yet: consuming a `requestState` once for tools that must not run twice, hiding tools with `x-mcp-file`
from clients that did not declare the extension, redacting inline `data` in logs, and re-checking the type of arrived
bytes (the provider does that).

Assumptions of the SDK: out-of-band uploads need the modern era and a `requestState` key. Handshake-era clients can
upload inline only. The binder is optional in the SDK but required by the draft, so configure it.

## Client

Declare the extension, hand the client the bytes of the files and name the origins it may send them to:

```php
$client = Client::builder()
    ->enableExtension(new FilesExtension(upload: true, download: true))
    ->addResultContinuation(new UploadContinuation(
        new FileTransfer(new FileTransferPolicy(['https://upload.example.com'])),
        new ArrayFileSource(paths: ['report' => '/path/to/report.pdf']),
    ))
    ->build();

$client->callTool('save_to_folder', ['folder' => 'x', 'file' => new FileInput('report', 'application/pdf', filesize($path), 'report.pdf')]);
```

Out of band needs an upload endpoint behind the target the server names. The example server stages files in a
directory and expects your endpoint to write the received bytes there.

The host must have the user's approval before it makes the call. The client does the upload and the retry. If an
upload fails, the call fails and the tool does not run.

`FileTransfer` supports `url` targets with `credentials: "omit"`, `PUT` and multipart `POST`. It refuses redirects,
targets outside the allowed origins and `path` or `include` targets. The SDK does not resolve addresses, so the
origin allowlist is required.

## Downloads

A tool lists files in the `_meta` of its result. The client reads them and fetches the files it wants:

```php
use Mcp\Schema\Extension\Files\DownloadTarget;

foreach (DownloadTarget::listFromMeta($result->meta) as $target) {
    $path = $transfer->download($target, '/var/downloads');
}
```

`download()` saves into a directory you control, under a safe base name, never over an existing file. It aborts when
the bytes exceed `size` and deletes the file when size or digest do not match. The form of download targets is still an
open question in the draft.
