/** Short two-tone chime from Web Audio: no sound file to ship. Browsers stay silent until the page had a tap, which a cashier always gives. */
export function chime() {
    try {
        const ctx = new AudioContext();
        [880, 1320].forEach((hz, i) => {
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.frequency.value = hz;
            gain.gain.setValueAtTime(0.2, ctx.currentTime + i * 0.15);
            gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + i * 0.15 + 0.3);
            osc.connect(gain).connect(ctx.destination);
            osc.start(ctx.currentTime + i * 0.15);
            osc.stop(ctx.currentTime + i * 0.15 + 0.3);
        });
        setTimeout(() => ctx.close(), 1000);
    } catch {
        // No audio device or blocked: the popup still shows.
    }
}
