<?php

use App\Actions\Catalog\StoreItemMediaAction;
use App\Enums\Role;
use App\Models\Item;
use App\Models\Media;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

/**
 * Put agencies' public files on an ImageKit disk, as AGENCY_MEDIA_DRIVER=imagekit
 * does, under the `testing` folder; no request may leave the test unfaked.
 */
function useImageKitDisk(): void
{
    config([
        'filesystems.disks.public' => [
            'driver' => 'imagekit',
            'private_key' => 'private_test_key',
            'url' => 'https://ik.imagekit.io/test-account',
            'root' => 'testing',
            'throw' => false,
            'report' => false,
        ],
        'tenancy.filesystem.root_override.public' => null,
        // The folder name used live, not the parallel workers' own (TestCase).
        'tenancy.filesystem.suffix_base' => 'tenant',
    ]);

    Storage::forgetDisk('public');
    Http::preventStrayRequests();
}

/**
 * The text fields of a multipart request, by name.
 *
 * @return array<string, mixed>
 */
function multipartFields(Request $request): array
{
    return collect($request->data())->pluck('contents', 'name')->all();
}

test('an upload goes to the agency\'s own ImageKit folder under its real name, and its URL is ImageKit\'s', function () {
    useImageKitDisk();
    Http::fake([
        'upload.imagekit.io/*' => fn (Request $request) => Http::response([
            'fileId' => 'file-1',
            'filePath' => multipartFields($request)['folder'].'/'.multipartFields($request)['fileName'],
        ]),
    ]);
    $tenant = tenantOnDomain();
    actingAs(User::factory()->role(Role::Staff)->for($tenant)->create());

    [$media, $item, $url, $recorded] = withinTenant($tenant, function (): array {
        $item = Item::factory()->create();
        $media = app(StoreItemMediaAction::class)->handle($item, ['file' => UploadedFile::fake()->image('tokyo.jpg')]);

        return [$media, $item, $media->url(), Media::sole()];
    });

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://upload.imagekit.io/api/v1/files/upload'
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('private_test_key:'))
        && multipartFields($request)['folder'] === "/testing/tenant{$tenant->id}/items/{$item->id}"
        && multipartFields($request)['fileName'] === basename($media->path)
        && multipartFields($request)['useUniqueFileName'] === 'false');

    expect($media->path)->toStartWith("items/{$item->id}/")
        ->and($recorded->only(['item_id', 'disk', 'path', 'file_name', 'mime_type']))->toBe([
            'item_id' => $item->id,
            'disk' => Media::DISK,
            'path' => $media->path,
            'file_name' => 'tokyo.jpg',
            'mime_type' => 'image/jpeg',
        ])
        ->and($url)->toBe("https://ik.imagekit.io/test-account/testing/tenant{$tenant->id}/{$media->path}");
});

test('an upload ImageKit refuses throws, and no gallery row is stored', function () {
    useImageKitDisk();
    Http::fake(['upload.imagekit.io/*' => Http::response(['message' => 'Invalid file'], 400)]);
    $tenant = tenantOnDomain();
    actingAs(User::factory()->role(Role::Staff)->for($tenant)->create());

    withinTenant($tenant, function (): void {
        expect(fn () => app(StoreItemMediaAction::class)->handle(Item::factory()->create(), ['file' => UploadedFile::fake()->image('tokyo.jpg')]))
            ->toThrow(RuntimeException::class, 'could not be stored');

        expect(Media::count())->toBe(0);
    });
});

test('deleting a file removes only the file at that exact path, not one with a similar name', function () {
    useImageKitDisk();
    $tenant = tenantOnDomain();
    $folder = "/testing/tenant{$tenant->id}/items/5";
    Http::fake([
        'api.imagekit.io/v1/files?*' => Http::response([
            ['fileId' => 'similar', 'filePath' => "{$folder}/photo-copy.jpg"],
            ['fileId' => 'exact', 'filePath' => "{$folder}/photo.jpg"],
        ]),
        'api.imagekit.io/v1/files/*' => Http::response(null, 204),
    ]);

    $deleted = withinTenant($tenant, fn (): bool => Storage::disk(Media::DISK)->delete('items/5/photo.jpg'));

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request['path'] === $folder
        && $request['searchQuery'] === 'name = "photo.jpg"');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request->url() === 'https://api.imagekit.io/v1/files/exact');
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/similar'));

    expect($deleted)->toBeTrue();
});

test('a file deleted right after its upload, before ImageKit lists it, is still deleted', function () {
    useImageKitDisk();
    $tenant = tenantOnDomain();
    Http::fake([
        'upload.imagekit.io/*' => Http::response(['fileId' => 'just-uploaded', 'filePath' => "/testing/tenant{$tenant->id}/items/5/photo.jpg"]),
        'api.imagekit.io/v1/files?*' => Http::response([]),
        'api.imagekit.io/v1/files/*' => Http::response(null, 204),
    ]);

    withinTenant($tenant, function (): void {
        Storage::disk(Media::DISK)->put('items/5/photo.jpg', 'contents');
        Storage::disk(Media::DISK)->delete('items/5/photo.jpg');
    });

    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request->url() === 'https://api.imagekit.io/v1/files/just-uploaded');
});

test('deleting a file ImageKit does not have sends no delete', function () {
    useImageKitDisk();
    $tenant = tenantOnDomain();
    Http::fake(['api.imagekit.io/v1/files?*' => Http::response([])]);

    $deleted = withinTenant($tenant, fn (): bool => Storage::disk(Media::DISK)->delete('items/5/gone.jpg'));

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'DELETE');

    expect($deleted)->toBeTrue();
});
