import { resolveConfig } from 'vite';

const config = await resolveConfig({}, 'build', 'production', 'production');
const start = config.plugins.find(plugin => plugin.name === 'laravel:fonts')?.buildStart;
if (typeof start !== 'function') {
    throw new Error('Laravel Vite font preparation needs updating for the installed plugin');
}

// Use the locked plugin's font loader, without emitting assets or compiling the application twice.
await start.call({ emitFile() {}, warn() {} });
