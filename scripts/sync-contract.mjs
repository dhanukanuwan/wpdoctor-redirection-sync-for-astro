// Keeps tests/contract/ equal to contract/ in the packages repository, astro-headless-bridge: the
// test data the plugin and the Astro packages must agree on (see tests/contract/README.md).
//
//   node scripts/sync-contract.mjs            copy the packages repository's main into tests/contract/
//   node scripts/sync-contract.mjs --check    fail when tests/contract/ differs from it
//   ... --ref REF                             another branch, tag or commit of the packages repository
//
// CONTRACT_REF sets the default for --ref, for example to the packages repository's branch while
// a contract change is in review there.
//
// It reads the files through GitHub's API. While the packages repository is private it needs a
// token that can read it: CROSS_REPO_READ_TOKEN, else GITHUB_TOKEN, else the GitHub CLI's
// (`gh auth token`). Once the repository is public, none is needed.
//
// Exit codes: 0 equal (or copied), 1 the copy differs, 2 bad options or GitHub couldn't be read.
import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseArgs } from 'node:util';

const REPOSITORY = 'dhanukanuwan/astro-headless-bridge';
const FOLDER = 'contract';
const dir = fileURLToPath(new URL('../tests/contract/', import.meta.url));

function fail(message, code = 2) {
	console.error(`sync-contract: ${message}`);
	process.exit(code);
}

let values;
try {
	({ values } = parseArgs({
		options: {
			check: { type: 'boolean' },
			ref: { type: 'string', default: process.env.CONTRACT_REF?.trim() || 'main' },
		},
		strict: true,
		allowPositionals: false,
	}));
} catch (error) {
	fail(error.message);
}
if (!/^[\w./-]+$/.test(values.ref)) {
	fail(`--ref "${values.ref}" is not a branch, tag or commit name`);
}

function token() {
	const fromEnv = process.env.CROSS_REPO_READ_TOKEN?.trim() || process.env.GITHUB_TOKEN?.trim();
	if (fromEnv) {
		return fromEnv;
	}
	try {
		return execFileSync('gh', ['auth', 'token'], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim();
	} catch {
		return '';
	}
}

const auth = token();

async function get(path, accept) {
	const url = `https://api.github.com/repos/${REPOSITORY}/contents/${path}?ref=${encodeURIComponent(values.ref)}`;
	let response;
	try {
		response = await fetch(url, {
			headers: {
				Accept: accept,
				'User-Agent': 'contract-sync',
				'X-GitHub-Api-Version': '2022-11-28',
				...(auth ? { Authorization: `Bearer ${auth}` } : {}),
			},
			signal: AbortSignal.timeout(30_000),
		});
	} catch (error) {
		fail(`couldn't reach GitHub: ${error.message}`);
	}
	if (response.status === 404) {
		fail(
			`${REPOSITORY} has no ${path} at "${values.ref}", or ${auth ? 'the token' : 'an anonymous request'} can't read the repository.`,
		);
	}
	if (response.status === 401 || response.status === 403) {
		fail(
			`GitHub refused the request for ${path} (HTTP ${response.status}). Check the token in CROSS_REPO_READ_TOKEN or GITHUB_TOKEN, or the GitHub CLI's login.`,
		);
	}
	if (!response.ok) {
		fail(`GitHub answered HTTP ${response.status} for ${path} at "${values.ref}".`);
	}
	return accept.endsWith('raw') ? response.text() : response.json();
}

const listing = await get(FOLDER, 'application/vnd.github+json');
if (!Array.isArray(listing)) {
	fail(`${FOLDER} is not a folder in ${REPOSITORY}.`);
}
const upstream = {};
for (const entry of listing.filter((item) => item.type === 'file')) {
	upstream[entry.name] = await get(`${FOLDER}/${encodeURIComponent(entry.name)}`, 'application/vnd.github.raw');
}
if (Object.keys(upstream).length === 0) {
	fail(`${FOLDER} in ${REPOSITORY} has no files.`);
}

const local = existsSync(dir) ? readdirSync(dir) : [];
const changed = Object.keys(upstream).filter(
	(name) => !local.includes(name) || readFileSync(join(dir, name), 'utf8') !== upstream[name],
);
const extra = local.filter((name) => !(name in upstream));
const source = `${REPOSITORY}/${FOLDER} at ${values.ref}`;

if (values.check) {
	if (changed.length === 0 && extra.length === 0) {
		console.log(`sync-contract: tests/contract/ equals ${source}`);
		process.exit(0);
	}
	for (const name of changed) {
		const state = local.includes(name) ? `differs from ${source}` : `is missing; ${source} has it`;
		console.error(`sync-contract: tests/contract/${name} ${state}`);
	}
	for (const name of extra) {
		console.error(`sync-contract: tests/contract/${name} is not in ${source}`);
	}
	fail('the copy is out of date. Run pnpm contract:sync, and make the plugin pass against the new copy.', 1);
}

mkdirSync(dir, { recursive: true });
for (const name of changed) {
	writeFileSync(join(dir, name), upstream[name]);
}
for (const name of extra) {
	rmSync(join(dir, name));
}
const touched = [...changed, ...extra];
console.log(
	`sync-contract: ${touched.length > 0 ? `updated ${touched.join(', ')} from` : 'already equal to'} ${source}`,
);
