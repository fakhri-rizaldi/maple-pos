// usage: node scripts/visual-diff.mjs <ref.png> <actual.png> <masks.json> <out-diff.png>
// Prints {"ratio","different","compared"}; masked rectangles [x,y,w,h] are excluded from both counts. Exit 1 on size mismatch.
import { readFileSync, writeFileSync } from 'node:fs'
import pixelmatch from 'pixelmatch'
import { PNG } from 'pngjs'

const [refPath, actualPath, masksPath, outPath] = process.argv.slice(2)
const ref = PNG.sync.read(readFileSync(refPath))
const actual = PNG.sync.read(readFileSync(actualPath))
const { width, height } = ref

if (actual.width !== width || actual.height !== height) {
    console.error(`size mismatch: ref ${width}x${height}, actual ${actual.width}x${actual.height}`)
    process.exit(1)
}

// Paint each mask the same colour in both images so it can never count as a difference.
const flags = new Uint8Array(width * height)
for (const [x, y, w, h] of JSON.parse(readFileSync(masksPath, 'utf8'))) {
    for (let j = Math.max(0, y); j < Math.min(height, y + h); j++) {
        for (let i = Math.max(0, x); i < Math.min(width, x + w); i++) {
            for (const img of [ref, actual]) img.data.writeUInt32LE(0xffff00ff, (j * width + i) * 4)
            flags[j * width + i] = 1
        }
    }
}
const diff = new PNG({ width, height })
const different = pixelmatch(ref.data, actual.data, diff.data, width, height, { threshold: 0.1, includeAA: false })
writeFileSync(outPath, PNG.sync.write(diff))
const compared = width * height - flags.reduce((a, b) => a + b, 0)
console.log(JSON.stringify({ ratio: different / compared, different, compared }))
