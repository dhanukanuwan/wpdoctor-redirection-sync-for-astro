// The plugin's version and requirements, each of which is written in more than one file.
//
// - The version: package.json (set by `changeset version`), the plugin header, the
//   WPDOCTOR_RSA_VERSION constant and the readme's Stable tag.
// - The oldest PHP: the header's and the readme's "Requires PHP", Requirements::PHP and
//   composer.json's "php" requirement.
// - The oldest WordPress: the header's and the readme's "Requires at least" and
//   Requirements::WORDPRESS.
//
// The functions take and return the files' text, keyed by FILES, so they are tested without
// touching the repository.

export const FILES = {
	package: 'package.json',
	main: 'wpdoctor-redirection-sync-for-astro.php',
	readme: 'readme.txt',
	requirements: 'src/Requirements.php',
	composer: 'composer.json',
};

const HEADER_VERSION = /^( \* Version:[ \t]+)(\S+)[ \t]*$/m;
const CONSTANT_VERSION = /(define\( 'WPDOCTOR_RSA_VERSION', ')([^']*)(' \);)/;
const STABLE_TAG = /^(Stable tag:[ \t]+)(\S+)[ \t]*$/m;

function match(text, pattern, group = 2) {
	const found = pattern.exec(text);
	return found === null ? null : found[group];
}

function composerPhp(text) {
	try {
		const php = JSON.parse(text).require?.php;
		return typeof php === 'string' ? php.replace(/^>=\s*/, '') : null;
	} catch {
		return null;
	}
}

/**
 * Every place each value is written, with the value found there, or null where it is missing.
 *
 * @param {Record<keyof typeof FILES, string>} files The files' text.
 * @return {Record<'version'|'php'|'wordpress', Array<{where: string, value: string|null}>>}
 */
export function read(files) {
	let packageVersion = null;
	try {
		const version = JSON.parse(files.package).version;
		packageVersion = typeof version === 'string' ? version : null;
	} catch {
		packageVersion = null;
	}

	return {
		version: [
			{ where: 'package.json "version"', value: packageVersion },
			{ where: `${FILES.main} Version header`, value: match(files.main, HEADER_VERSION) },
			{ where: `${FILES.main} WPDOCTOR_RSA_VERSION`, value: match(files.main, CONSTANT_VERSION) },
			{ where: `${FILES.readme} Stable tag`, value: match(files.readme, STABLE_TAG) },
		],
		php: [
			{ where: `${FILES.main} Requires PHP header`, value: match(files.main, /^ \* Requires PHP:[ \t]+(\S+)/m, 1) },
			{ where: `${FILES.readme} Requires PHP`, value: match(files.readme, /^Requires PHP:[ \t]+(\S+)/m, 1) },
			{ where: 'Requirements::PHP', value: match(files.requirements, /const PHP = '([^']+)';/, 1) },
			{ where: 'composer.json "php" requirement', value: composerPhp(files.composer) },
		],
		wordpress: [
			{
				where: `${FILES.main} Requires at least header`,
				value: match(files.main, /^ \* Requires at least:[ \t]+(\S+)/m, 1),
			},
			{ where: `${FILES.readme} Requires at least`, value: match(files.readme, /^Requires at least:[ \t]+(\S+)/m, 1) },
			{ where: 'Requirements::WORDPRESS', value: match(files.requirements, /const WORDPRESS = '([^']+)';/, 1) },
		],
	};
}

const NAMES = { version: 'The version', php: 'The oldest PHP', wordpress: 'The oldest WordPress' };

/**
 * What disagrees, one line each; empty when every value is written the same everywhere.
 *
 * @param {Record<keyof typeof FILES, string>} files The files' text.
 * @return {string[]}
 */
export function disagreements(files) {
	const problems = [];
	for (const [key, places] of Object.entries(read(files))) {
		const missing = places.filter((place) => place.value === null);
		for (const place of missing) {
			problems.push(`${NAMES[key]} is missing from ${place.where}.`);
		}
		const values = new Set(places.filter((place) => place.value !== null).map((place) => place.value));
		if (values.size > 1) {
			const list = places
				.filter((place) => place.value !== null)
				.map((place) => `${place.value} in ${place.where}`)
				.join(', ');
			problems.push(`${NAMES[key]} disagrees: ${list}.`);
		}
	}
	return problems;
}

/**
 * The plugin header, the constant and the readme's Stable tag set to package.json's version.
 *
 * @param {Record<keyof typeof FILES, string>} files The files' text.
 * @return {{main: string, readme: string, version: string}} The two files' new text.
 * @throws {Error} When package.json has no version, or a place to write it is missing.
 */
export function sync(files) {
	const [{ value: version }] = read(files).version;
	if (version === null) {
		throw new Error('package.json has no version.');
	}
	if (!HEADER_VERSION.test(files.main) || !CONSTANT_VERSION.test(files.main)) {
		throw new Error(`could not find the Version header or the WPDOCTOR_RSA_VERSION constant in ${FILES.main}.`);
	}
	if (!STABLE_TAG.test(files.readme)) {
		throw new Error(`could not find the Stable tag in ${FILES.readme}.`);
	}
	return {
		version,
		main: files.main.replace(HEADER_VERSION, `$1${version}`).replace(CONSTANT_VERSION, `$1${version}$3`),
		readme: files.readme.replace(STABLE_TAG, `$1${version}`),
	};
}
