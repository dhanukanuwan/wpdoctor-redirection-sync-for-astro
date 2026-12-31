// Prints a version's release notes: its section of CHANGELOG.md. The release workflow uses them as
// the GitHub release's notes, which the plugin's "View details" window shows as its changelog.
//
// Usage: node scripts/release-notes.mjs <version>
import { readFileSync } from 'node:fs';
import { releaseNotes } from './lib/release-notes.mjs';

const version = process.argv[2];
if (version === undefined || process.argv.length > 3) {
	console.error('usage: node scripts/release-notes.mjs <version>');
	process.exit(2);
}

let changelog;
try {
	changelog = readFileSync(new URL('../CHANGELOG.md', import.meta.url), 'utf8');
} catch {
	console.error('release-notes: there is no CHANGELOG.md. `pnpm version-packages` writes it.');
	process.exit(1);
}

try {
	process.stdout.write(releaseNotes(changelog, version));
} catch (error) {
	console.error(`release-notes: ${error.message}`);
	process.exit(1);
}
