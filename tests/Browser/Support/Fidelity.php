<?php

namespace Tests\Browser\Support;

use Pest\Browser\Support\Screenshot;

/** Pixel-diffs a live page against the FigCraft reference PNG (docs/design/1x) of the same key. */
class Fidelity
{
    /** Gate per key: default 1%; a key may go up to 2% only for font rasterisation, with the reason beside it. */
    private const DEFAULT_THRESHOLD = 0.01;

    private const THRESHOLDS = [
    ];

    /** component-<name> keys resolve to components/<name>.png; a manifest entry may point at another key's PNG with "reference". */
    private static function reference(string $root, string $key, ?string $alias = null): string
    {
        $key = $alias ?? $key;

        return str_starts_with($key, 'component-') ? "$root/docs/design/1x/components/".substr($key, 10).'.png' : "$root/docs/design/1x/$key.png";
    }

    public static function assertMatches($page, string $key): void
    {
        $root = dirname(__DIR__, 3);
        $manifest = json_decode(file_get_contents("$root/docs/design/1x/manifest.json"), true)[$key];
        [$w, $h] = $manifest['viewport'];

        $page->resize($w, $h)->waitForEvent('networkidle');
        $blur = ($manifest['keep_focus'] ?? false) ? '' : 'document.activeElement?.blur();'; // references show no focus ring unless the set focuses a control itself
        $page->script("(async () => { await document.fonts.ready; $blur return true })()");
        $page->screenshot(false, "fidelity-$key");
        $actual = Screenshot::path("fidelity-$key");

        @mkdir("$root/tests/Browser/Fidelity/diffs", 0755, true);
        $masks = tempnam(sys_get_temp_dir(), 'masks');
        file_put_contents($masks, json_encode($manifest['masks']));
        $diff = "$root/tests/Browser/Fidelity/diffs/$key.png";
        exec(sprintf('node %s %s %s %s %s 2>&1', ...array_map('escapeshellarg', ["$root/scripts/visual-diff.mjs", self::reference($root, $key, $manifest['reference'] ?? null), $actual, $masks, $diff])), $out, $code);
        unlink($masks);

        expect($code)->toBe(0, implode("\n", $out));
        $result = json_decode($out[0], true);
        expect($result['compared'])->toBeGreaterThan(0, "$key: every pixel is masked");
        $threshold = self::THRESHOLDS[$key] ?? self::DEFAULT_THRESHOLD;
        file_put_contents("$root/tests/Browser/Fidelity/diffs/ratios.jsonl", json_encode(['key' => $key, 'ratio' => $result['ratio'], 'threshold' => $threshold])."\n", FILE_APPEND); // read by docs/design/1x/REPORT.md
        expect($result['ratio'])->toBeLessThanOrEqual($threshold, sprintf('%s: %.2f%% differs (limit %.2f%%), diff at %s', $key, $result['ratio'] * 100, $threshold * 100, $diff));
    }
}
