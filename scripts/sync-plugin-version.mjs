// Copies the plugin's version, set by `changeset version` in its package.json,
// into the plugin header, the WPDOCTOR_AHB_VERSION constant and the readme's Stable tag.
// Runs as part of `pnpm version-packages`.
import { readFileSync, writeFileSync } from 'node:fs';

const dir = new URL('../', import.meta.url);
const { version } = JSON.parse(readFileSync(new URL('package.json', dir), 'utf8'));
const mainFile = new URL('wpdoctor-astro-headless-bridge.php', dir);
const readmeFile = new URL('readme.txt', dir);

const before = readFileSync(mainFile, 'utf8');
const after = before
	.replace(/^( \* Version:\s+).+$/m, `$1${version}`)
	.replace(/(define\( 'WPDOCTOR_AHB_VERSION', ')[^']+(' \);)/, `$1${version}$2`);

if (!after.includes(`Version:           ${version}`) || !after.includes(`'WPDOCTOR_AHB_VERSION', '${version}'`)) {
	console.error('sync-plugin-version: could not find the Version header or the WPDOCTOR_AHB_VERSION constant.');
	process.exit(1);
}

if (after !== before) {
	writeFileSync(mainFile, after);
	console.log(`sync-plugin-version: plugin set to ${version}`);
}

const readmeBefore = readFileSync(readmeFile, 'utf8');
const readmeAfter = readmeBefore.replace(/^(Stable tag:\s+).+$/m, `$1${version}`);

if (!readmeAfter.includes(`Stable tag: ${version}`)) {
	console.error('sync-plugin-version: could not find the Stable tag in readme.txt.');
	process.exit(1);
}

if (readmeAfter !== readmeBefore) {
	writeFileSync(readmeFile, readmeAfter);
	console.log(`sync-plugin-version: readme.txt Stable tag set to ${version}`);
}
