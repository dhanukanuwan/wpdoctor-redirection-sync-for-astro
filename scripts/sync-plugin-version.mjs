// Copies the plugin's version, set by `changeset version` in its package.json,
// into the plugin header, the WPDOCTOR_AHB_VERSION constant and the readme's Stable tag.
// Runs as part of `pnpm version-packages`.
//
// With --check it writes nothing, and fails if the version, the oldest PHP or the oldest
// WordPress is not written the same in every file that holds it (scripts/lib/plugin-versions.mjs
// lists them). `pnpm check`, CI and the release run it.
//
// Usage: node scripts/sync-plugin-version.mjs [--check]
import { readFileSync, writeFileSync } from 'node:fs';
import { FILES, disagreements, sync } from './lib/plugin-versions.mjs';

const dir = new URL('../', import.meta.url);
const files = Object.fromEntries(
	Object.entries(FILES).map(([key, path]) => [key, readFileSync(new URL(path, dir), 'utf8')]),
);

const mode = process.argv[2];
if (mode !== undefined && mode !== '--check') {
	console.error('usage: node scripts/sync-plugin-version.mjs [--check]');
	process.exit(2);
}

if (mode === '--check') {
	const problems = disagreements(files);
	if (problems.length > 0) {
		for (const problem of problems) {
			console.error(`sync-plugin-version: ${problem}`);
		}
		console.error('sync-plugin-version: `node scripts/sync-plugin-version.mjs` copies the version from package.json.');
		process.exit(1);
	}
	console.log(`sync-plugin-version: version ${JSON.parse(files.package).version}, written the same everywhere`);
	process.exit(0);
}

let synced;
try {
	synced = sync(files);
} catch (error) {
	console.error(`sync-plugin-version: ${error.message}`);
	process.exit(1);
}

if (synced.main !== files.main) {
	writeFileSync(new URL(FILES.main, dir), synced.main);
	console.log(`sync-plugin-version: plugin set to ${synced.version}`);
}
if (synced.readme !== files.readme) {
	writeFileSync(new URL(FILES.readme, dir), synced.readme);
	console.log(`sync-plugin-version: readme.txt Stable tag set to ${synced.version}`);
}
