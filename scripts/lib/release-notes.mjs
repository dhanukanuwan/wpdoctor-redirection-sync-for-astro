// A version's release notes: its section of CHANGELOG.md, as `changeset version` writes it.
//
//   # wpdoctor-redirection-sync-for-astro
//
//   ## 0.2.0
//
//   ### Minor Changes
//
//   - …
//
//   ## 0.1.0
//   …
//
// The section is what follows the version's `## ` heading, up to the next `## ` heading or the end,
// without the heading itself and without blank lines around it.

/**
 * @param {string} changelog CHANGELOG.md's text.
 * @param {string} version   The version, such as 1.2.3.
 * @return {string} The section, ending in a newline.
 * @throws {Error} When the changelog has no section for the version, or an empty one.
 */
export function releaseNotes(changelog, version) {
	const lines = changelog.replace(/\r\n/g, '\n').split('\n');
	const start = lines.findIndex((line) => line.trim() === `## ${version}`);
	if (start === -1) {
		throw new Error(`CHANGELOG.md has no section for ${version}.`);
	}
	let end = lines.findIndex((line, index) => index > start && /^## /.test(line));
	if (end === -1) {
		end = lines.length;
	}
	const section = lines
		.slice(start + 1, end)
		.join('\n')
		.trim();
	if (section === '') {
		throw new Error(`CHANGELOG.md's section for ${version} is empty.`);
	}
	return `${section}\n`;
}
