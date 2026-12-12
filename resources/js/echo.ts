import { configureEcho } from '@laravel/echo-react';

// Lazy: no socket opens until a page calls useEcho. Without a key (Reverb not set up) pages skip live updates.
if (import.meta.env.VITE_REVERB_APP_KEY) {
    configureEcho({ broadcaster: 'reverb' });
}
