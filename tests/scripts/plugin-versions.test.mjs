// Tests for scripts/lib/plugin-versions.mjs. Run with `pnpm test:scripts`.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { FILES, disagreements, read, sync } from '../../scripts/lib/plugin-versions.mjs';

const root = new URL('../../', import.meta.url);
const repository = Object.fromEntries(
	Object.entries(FILES).map(([key, path]) => [key, readFileSync(new URL(path, root), 'utf8')]),
);

/** The repository's files, with package.json's version set and every other copy of it too. */
function at(version) {
	const files = { ...repository, package: JSON.stringify({ ...JSON.parse(repository.package), version }) };
	return { ...files, ...sync(files) };
}

test('the repository agrees with itself', () => {
	assert.deepEqual(disagreements(repository), []);
});

test('read finds every place each value is written', () => {
	const found = read(at('1.2.3'));
	assert.deepEqual(
		found.version.map((place) => place.value),
		['1.2.3', '1.2.3', '1.2.3', '1.2.3'],
	);
	assert.deepEqual(
		found.php.map((place) => place.value),
		['8.3', '8.3', '8.3', '8.3'],
	);
	assert.deepEqual(
		found.wordpress.map((place) => place.value),
		['6.7', '6.7', '6.7'],
	);
});

test('sync writes the header, the constant and the Stable tag, and nothing else', () => {
	const files = at('0.4.0');
	assert.match(files.main, /^ \* Version:           0\.4\.0$/m);
	assert.match(files.main, /define\( 'WPDOCTOR_RSA_VERSION', '0\.4\.0' \);/);
	assert.match(files.readme, /^Stable tag: 0\.4\.0$/m);
	// Whatever version the repository is at: the Version packages pull request changes it.
	const current = JSON.parse(repository.package).version;
	assert.equal(files.main.replace(/0\.4\.0/g, current), repository.main);
	assert.equal(files.readme.replace(/0\.4\.0/g, current), repository.readme);
	assert.deepEqual(disagreements(files), []);
});

test('sync fails without a place to write the version', () => {
	assert.throws(() => sync({ ...repository, readme: repository.readme.replace(/^Stable tag:.*$/m, '') }), /Stable tag/);
	assert.throws(
		() => sync({ ...repository, main: repository.main.replace(/define\( 'WPDOCTOR_RSA_VERSION'.*$/m, '') }),
		/WPDOCTOR_RSA_VERSION/,
	);
	assert.throws(() => sync({ ...repository, package: '{"name":"x"}' }), /no version/);
});

const versionChanges = [
	['package.json', (files) => ({ ...files, package: files.package.replace('"1.2.3"', '"1.2.4"') })],
	[
		'the Version header',
		(files) => ({ ...files, main: files.main.replace(/Version: {11}1\.2\.3/, 'Version:           1.2.4') }),
	],
	[
		'the constant',
		(files) => ({
			...files,
			main: files.main.replace("'WPDOCTOR_RSA_VERSION', '1.2.3'", "'WPDOCTOR_RSA_VERSION', '1.2.4'"),
		}),
	],
	['the Stable tag', (files) => ({ ...files, readme: files.readme.replace('Stable tag: 1.2.3', 'Stable tag: 1.2.4') })],
];

for (const [where, change] of versionChanges) {
	test(`a version that differs in ${where} is reported`, () => {
		const problems = disagreements(change(at('1.2.3')));
		assert.equal(problems.length, 1);
		assert.match(problems[0], /^The version disagrees: /);
		assert.match(problems[0], /1\.2\.4 in /);
	});
}

const requirementChanges = [
	['the header', 'php', (files) => ({ ...files, main: files.main.replace(/(Requires PHP: +)8\.3/, '$18.4') })],
	[
		'the readme',
		'php',
		(files) => ({ ...files, readme: files.readme.replace('Requires PHP: 8.3', 'Requires PHP: 8.4') }),
	],
	[
		'Requirements::PHP',
		'php',
		(files) => ({ ...files, requirements: files.requirements.replace("const PHP = '8.3';", "const PHP = '8.4';") }),
	],
	['composer.json', 'php', (files) => ({ ...files, composer: files.composer.replace('">=8.3"', '">=8.4"') })],
	[
		'the header',
		'wordpress',
		(files) => ({ ...files, main: files.main.replace(/(Requires at least: )6\.7/, '$16.8') }),
	],
	[
		'the readme',
		'wordpress',
		(files) => ({ ...files, readme: files.readme.replace('Requires at least: 6.7', 'Requires at least: 6.8') }),
	],
	[
		'Requirements::WORDPRESS',
		'wordpress',
		(files) => ({
			...files,
			requirements: files.requirements.replace("const WORDPRESS = '6.7';", "const WORDPRESS = '6.8';"),
		}),
	],
];

for (const [where, what, change] of requirementChanges) {
	test(`the oldest ${what === 'php' ? 'PHP' : 'WordPress'} that differs in ${where} is reported`, () => {
		const problems = disagreements(change(repository));
		assert.equal(problems.length, 1);
		assert.match(problems[0], what === 'php' ? /^The oldest PHP disagrees: / : /^The oldest WordPress disagrees: /);
	});
}

test('a value that is missing is reported', () => {
	const problems = disagreements({ ...repository, readme: repository.readme.replace(/^Requires PHP:.*\n/m, '') });
	assert.deepEqual(problems, ['The oldest PHP is missing from readme.txt Requires PHP.']);
});
