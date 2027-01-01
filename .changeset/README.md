# Changesets

Each file in this folder describes a change and the version bump it needs. Add one with
`pnpm changeset`. The release workflow turns them into a version bump and a changelog entry.

The plugin is a private package: changesets versions it and tags each release (`v1.2.3`), and
never publishes it to npm. `pnpm version-packages` copies the version into the plugin header, the
`WPDOCTOR_RSA_VERSION` constant and the readme's Stable tag.
