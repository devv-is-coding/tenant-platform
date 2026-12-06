<?php

namespace App\Services\Storage;

use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToCheckDirectoryExistence;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use RuntimeException;

/**
 * Agencies' public files (gallery media and logos) on ImageKit, which stores
 * them and serves them, optimised, from its CDN (AGENCY_MEDIA_DRIVER=imagekit,
 * config/filesystems.php). Registered as the `imagekit` disk driver
 * (AppServiceProvider).
 *
 * Paths are relative to the disk's root. Tenancy sets that root to the
 * agency's own folder (`{IMAGEKIT_ROOT}/tenant{id}`), as it prefixes S3 keys,
 * so one agency's files never land in another's folder.
 *
 * Uploads keep the name they are given (Laravel's random hash name), never
 * ImageKit's unique suffix, so the path the app stores is the file's real
 * path on ImageKit. ImageKit's management calls take a file id, so deleting
 * a file or reading its details first finds it by its folder and name.
 *
 * Built on Laravel's HTTP client against ImageKit's REST API (the endpoints
 * its official SDK calls), so no SDK is installed. Files are always public:
 * ImageKit serves every file in the account from its URL endpoint.
 */
final class ImageKitAdapter implements FilesystemAdapter
{
    private const UPLOAD_URL = 'https://upload.imagekit.io/api/v1/files/upload';

    private const FILES_URL = 'https://api.imagekit.io/v1/files';

    /**
     * The files this disk uploaded, by full path, as ImageKit described them.
     * ImageKit lists a new file only after a moment, so a file deleted right
     * after its upload (an upload whose gallery row then failed) is found here.
     *
     * @var array<string, array{fileId: string, filePath: string, size: mixed}>
     */
    private array $uploaded = [];

    public function __construct(
        private readonly string $privateKey,
        private readonly string $urlEndpoint,
        private readonly string $root = '',
    ) {
        if ($privateKey === '' || $urlEndpoint === '') {
            throw new RuntimeException('The ImageKit disk needs IMAGEKIT_PRIVATE_KEY and IMAGEKIT_URL_ENDPOINT.');
        }
    }

    /**
     * Get the URL ImageKit serves the file from (Laravel's Storage::url()).
     */
    public function getUrl(string $path): string
    {
        $segments = array_map(rawurlencode(...), explode('/', ltrim($this->fullPath($path), '/')));

        return rtrim($this->urlEndpoint, '/').'/'.implode('/', $segments);
    }

    public function fileExists(string $path): bool
    {
        try {
            return $this->find($path) !== null;
        } catch (RuntimeException $exception) {
            throw UnableToCheckFileExistence::forLocation($path, $exception);
        }
    }

    public function directoryExists(string $path): bool
    {
        $fullPath = $this->fullPath($path);

        try {
            $folders = $this->listing(['path' => $this->folderOf($fullPath), 'type' => 'folder']);
        } catch (RuntimeException $exception) {
            throw UnableToCheckDirectoryExistence::forLocation($path, $exception);
        }

        foreach ($folders as $folder) {
            if (($folder['folderPath'] ?? null) === $fullPath) {
                return true;
            }
        }

        return false;
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $fullPath = $this->fullPath($path);
        $fileName = basename($fullPath);

        try {
            $response = $this->client(120)
                ->attach('file', $contents, $fileName)
                ->post(self::UPLOAD_URL, [
                    'fileName' => $fileName,
                    'folder' => $this->folderOf($fullPath),
                    'useUniqueFileName' => 'false',
                    'overwriteFile' => 'true',
                ]);
        } catch (ConnectionException $exception) {
            throw UnableToWriteFile::atLocation($path, $exception->getMessage(), $exception);
        }

        if ($response->failed()) {
            throw UnableToWriteFile::atLocation($path, $this->describe($response));
        }

        $fileId = $response->json('fileId');

        if ($response->json('filePath') !== $fullPath || ! is_string($fileId)) {
            throw UnableToWriteFile::atLocation($path, 'ImageKit stored the file somewhere else: '.json_encode($response->json('filePath')));
        }

        $this->uploaded[$fullPath] = ['fileId' => $fileId, 'filePath' => $fullPath, 'size' => $response->json('size')];
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        $body = stream_get_contents($contents);

        if ($body === false) {
            throw UnableToWriteFile::atLocation($path, 'The stream could not be read.');
        }

        $this->write($path, $body, $config);
    }

    /**
     * Read the file as ImageKit delivers it from its URL.
     */
    public function read(string $path): string
    {
        try {
            $response = Http::timeout(60)->get($this->getUrl($path));
        } catch (ConnectionException $exception) {
            throw UnableToReadFile::fromLocation($path, $exception->getMessage(), $exception);
        }

        if ($response->failed()) {
            throw UnableToReadFile::fromLocation($path, $this->describe($response));
        }

        return $response->body();
    }

    public function readStream(string $path)
    {
        $stream = fopen('php://temp', 'w+b');

        if ($stream === false) {
            throw UnableToReadFile::fromLocation($path, 'No temporary stream could be opened.');
        }

        fwrite($stream, $this->read($path));
        rewind($stream);

        return $stream;
    }

    /**
     * Delete the file; one that is not there is already deleted.
     */
    public function delete(string $path): void
    {
        try {
            $file = $this->find($path);

            if ($file === null) {
                return;
            }

            $response = $this->client()->delete(self::FILES_URL.'/'.rawurlencode($file['fileId']));
        } catch (RuntimeException|ConnectionException $exception) {
            throw UnableToDeleteFile::atLocation($path, $exception->getMessage(), $exception);
        }

        if ($response->failed() && $response->status() !== 404) {
            throw UnableToDeleteFile::atLocation($path, $this->describe($response));
        }

        unset($this->uploaded[$file['filePath']]);
    }

    public function deleteDirectory(string $path): void
    {
        throw UnableToDeleteDirectory::atLocation($path, 'The ImageKit disk does not delete folders.');
    }

    /**
     * ImageKit makes a folder when the first file is uploaded into it.
     */
    public function createDirectory(string $path, Config $config): void {}

    public function setVisibility(string $path, string $visibility): void
    {
        throw UnableToSetVisibility::atLocation($path, 'Every ImageKit file is public.');
    }

    public function visibility(string $path): FileAttributes
    {
        return new FileAttributes($path, null, 'public');
    }

    public function mimeType(string $path): FileAttributes
    {
        $mimeType = $this->details($path, 'mimeType')['mime'] ?? null;

        if (! is_string($mimeType)) {
            throw UnableToRetrieveMetadata::mimeType($path, 'ImageKit gave no MIME type.');
        }

        return new FileAttributes($path, mimeType: $mimeType);
    }

    public function lastModified(string $path): FileAttributes
    {
        $updatedAt = $this->details($path, 'lastModified')['updatedAt'] ?? null;
        $timestamp = is_string($updatedAt) ? strtotime($updatedAt) : false;

        if ($timestamp === false) {
            throw UnableToRetrieveMetadata::lastModified($path, 'ImageKit gave no modification time.');
        }

        return new FileAttributes($path, lastModified: $timestamp);
    }

    public function fileSize(string $path): FileAttributes
    {
        $size = $this->details($path, 'fileSize')['size'] ?? null;

        if (! is_int($size)) {
            throw UnableToRetrieveMetadata::fileSize($path, 'ImageKit gave no size.');
        }

        return new FileAttributes($path, $size);
    }

    /**
     * @return Generator<FileAttributes|DirectoryAttributes>
     */
    public function listContents(string $path, bool $deep): iterable
    {
        try {
            $entries = $this->listing(['path' => $this->fullPath($path)]);
        } catch (RuntimeException $exception) {
            throw UnableToListContents::atLocation($path, $deep, $exception);
        }

        foreach ($entries as $entry) {
            if (($entry['type'] ?? null) === 'folder' && is_string($entry['folderPath'] ?? null)) {
                $folder = $this->relativePath($entry['folderPath']);

                yield new DirectoryAttributes($folder);

                if ($deep) {
                    yield from $this->listContents($folder, true);
                }
            } elseif (is_string($entry['filePath'] ?? null)) {
                yield new FileAttributes($this->relativePath($entry['filePath']), is_int($entry['size'] ?? null) ? $entry['size'] : null, 'public');
            }
        }
    }

    public function move(string $source, string $destination, Config $config): void
    {
        throw UnableToMoveFile::because('The ImageKit disk does not move files.', $source, $destination);
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        throw UnableToCopyFile::because('The ImageKit disk does not copy files.', $source, $destination);
    }

    /**
     * Find the file at the path: its folder's files with its name, then the
     * one whose path matches exactly (the name search is not exact), or else
     * the file this disk just uploaded there, which ImageKit may not list yet.
     *
     * @return array{fileId: string, filePath: string, size?: mixed, mime?: mixed, updatedAt?: mixed}|null
     *
     * @throws RuntimeException when ImageKit cannot be asked
     */
    private function find(string $path): ?array
    {
        $fullPath = $this->fullPath($path);
        $name = str_replace('"', '\"', basename($fullPath));

        foreach ($this->listing(['path' => $this->folderOf($fullPath), 'type' => 'file', 'searchQuery' => "name = \"{$name}\""]) as $file) {
            if (($file['filePath'] ?? null) === $fullPath && is_string($file['fileId'] ?? null)) {
                return $file;
            }
        }

        return $this->uploaded[$fullPath] ?? null;
    }

    /**
     * Get the file's details, refusing a file that is not there.
     *
     * @return array<string, mixed>
     */
    private function details(string $path, string $type): array
    {
        try {
            $file = $this->find($path);
        } catch (RuntimeException $exception) {
            throw UnableToRetrieveMetadata::create($path, $type, $exception->getMessage(), $exception);
        }

        return $file ?? throw UnableToRetrieveMetadata::create($path, $type, 'There is no such file on ImageKit.');
    }

    /**
     * List the files or folders ImageKit holds for the query.
     *
     * @param  array<string, string>  $query
     * @return list<array<string, mixed>>
     *
     * @throws RuntimeException when ImageKit cannot be asked
     */
    private function listing(array $query): array
    {
        try {
            $response = $this->client()->get(self::FILES_URL, [...$query, 'limit' => 1000]);
        } catch (ConnectionException $exception) {
            throw new RuntimeException($exception->getMessage(), 0, $exception);
        }

        if ($response->failed()) {
            throw new RuntimeException($this->describe($response));
        }

        $entries = $response->json();

        return is_array($entries) ? array_values(array_filter($entries, is_array(...))) : [];
    }

    private function client(int $timeoutSeconds = 15): PendingRequest
    {
        return Http::withBasicAuth($this->privateKey, '')->acceptJson()->timeout($timeoutSeconds);
    }

    /**
     * The file's path on ImageKit: the disk's root, then the path, with a
     * leading slash, as ImageKit writes `filePath`.
     */
    private function fullPath(string $path): string
    {
        return '/'.implode('/', array_filter([...explode('/', $this->root), ...explode('/', $path)], fn (string $segment): bool => $segment !== ''));
    }

    private function relativePath(string $fullPath): string
    {
        $root = $this->fullPath('');

        return ltrim($root === '/' ? $fullPath : substr($fullPath, strlen($root)), '/');
    }

    private function folderOf(string $fullPath): string
    {
        $folder = dirname($fullPath);

        return $folder === '\\' || $folder === '.' ? '/' : $folder;
    }

    private function describe(Response $response): string
    {
        return "ImageKit answered {$response->status()}: ".mb_substr($response->body(), 0, 300);
    }
}
