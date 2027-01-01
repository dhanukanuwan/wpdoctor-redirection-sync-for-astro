// Tests for scripts/lib/release-notes.mjs. Run with `pnpm test:scripts`.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { releaseNotes } from '../../scripts/lib/release-notes.mjs';

// As `changeset version` writes it, with @changesets/changelog-github.
const changelog = `# wpdoctor-redirection-sync-for-astro

## 0.2.0

### Minor Changes

- [#12](https://github.com/example/plugin/pull/12) [\`abc1234\`](https://github.com/example/plugin/commit/abc1234) Thanks [@someone](https://github.com/someone)! - Adds a thing.

### Patch Changes

- [#13](https://github.com/example/plugin/pull/13) [\`def5678\`](https://github.com/example/plugin/commit/def5678) Thanks [@someone](https://github.com/someone)! - Fixes a thing.

  With a second paragraph.

## 0.1.0

### Minor Changes

- First release.
`;

test('the section of the newest version', () => {
	assert.equal(
		releaseNotes(changelog, '0.2.0'),
		`### Minor Changes

- [#12](https://github.com/example/plugin/pull/12) [\`abc1234\`](https://github.com/example/plugin/commit/abc1234) Thanks [@someone](https://github.com/someone)! - Adds a thing.

### Patch Changes

- [#13](https://github.com/example/plugin/pull/13) [\`def5678\`](https://github.com/example/plugin/commit/def5678) Thanks [@someone](https://github.com/someone)! - Fixes a thing.

  With a second paragraph.
`,
	);
});

test('the section of the oldest version runs to the end', () => {
	assert.equal(releaseNotes(changelog, '0.1.0'), '### Minor Changes\n\n- First release.\n');
});

test('a version is matched whole, not as the start of another', () => {
	const notes = releaseNotes('## 0.1.10\n\n- Ten.\n\n## 0.1.1\n\n- One.\n', '0.1.1');
	assert.equal(notes, '- One.\n');
});

test('Windows line endings are read too', () => {
	assert.equal(releaseNotes('## 1.0.0\r\n\r\n- Done.\r\n', '1.0.0'), '- Done.\n');
});

test('a version without a section fails', () => {
	assert.throws(() => releaseNotes(changelog, '0.3.0'), /no section for 0\.3\.0/);
});

test('an empty section fails', () => {
	assert.throws(() => releaseNotes('## 0.2.0\n\n## 0.1.0\n\n- First.\n', '0.2.0'), /section for 0\.2\.0 is empty/);
});
