<?php

// The public disk holds uploaded media; MEDIA_DISK=s3 points it at an S3-compatible bucket (Cloudflare R2 on Render).
function publicDiskWith(array $env): array
{
    foreach ($env as $k => $v) {
        putenv("$k=$v");
        $_ENV[$k] = $_SERVER[$k] = $v;
    }
    try {
        return (require dirname(__DIR__, 2).'/config/filesystems.php')['disks']['public'];
    } finally {
        foreach (array_keys($env) as $k) {
            putenv($k);
            unset($_ENV[$k], $_SERVER[$k]);
        }
    }
}

it('keeps media in the local folder by default', function () {
    expect(publicDiskWith(['MEDIA_DISK' => '']))->toMatchArray(['driver' => 'local', 'url' => '/storage']);
});

it('sends media to an S3-compatible bucket when MEDIA_DISK is s3', function () {
    $disk = publicDiskWith(['MEDIA_DISK' => 's3', 'MEDIA_BUCKET' => 'maple-media', 'MEDIA_ENDPOINT' => 'https://acc.r2.cloudflarestorage.com', 'MEDIA_URL' => 'https://media.example.com']);

    expect($disk)->toMatchArray(['driver' => 's3', 'bucket' => 'maple-media', 'endpoint' => 'https://acc.r2.cloudflarestorage.com', 'url' => 'https://media.example.com', 'region' => 'auto', 'use_path_style_endpoint' => true, 'visibility' => 'public']);
});

it('streams through the app when the bucket has no public URL', function () {
    expect(publicDiskWith(['MEDIA_DISK' => 's3', 'MEDIA_URL' => ''])['url'])->toBe('/media');
});
