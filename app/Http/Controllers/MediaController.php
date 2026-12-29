<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams uploaded media from the public disk, so an S3-compatible bucket (Cloudflare R2) can stay private.
 * Guest-facing folders are open to anyone (QR menu, queue TV, receipts); receipt photos and staff avatars need a signed-in user.
 */
class MediaController extends Controller
{
    private const OPEN = ['menu', 'bundles', 'categories', 'banners', 'logos', 'qris'];

    private const STAFF = ['goods-receipts', 'avatars'];

    public function __invoke(Request $request, string $path): StreamedResponse
    {
        $folder = strstr($path, '/', true);
        $allowed = in_array($folder, self::OPEN, true) || (in_array($folder, self::STAFF, true) && $request->user());
        // Store() names files by hash under one folder; anything else (dot segments, unknown folders) is not ours to serve.
        abort_unless($allowed && ! str_contains($path, '..') && preg_match('#^[a-z-]+/[A-Za-z0-9._-]+$#', $path), 404);
        $disk = Storage::disk('public');
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, null, [
            'Cache-Control' => (in_array($folder, self::OPEN, true) ? 'public' : 'private').', max-age=86400',
        ]);
    }
}
