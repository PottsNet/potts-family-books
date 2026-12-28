# Potts Family Book 1.1.0-beta.5

Unsaved edit protection, addressing [issue #16](https://github.com/PottsNet/potts-family-books/issues/16). Leaving a book or chapter editor with unsaved changes now triggers the browser's native confirmation. It protects book details, new-book/new-chapter fields and chapter content in CKEditor, TinyMCE and plain HTML mode. A full save does not trigger the warning for the saved fields, but saving only the chapter status/note will not suppress a warning about unsaved chapter content or other edits. Temporary picker controls and unchanged/reverted fields do not trigger it.

This beta retains the editor startup and visible HTML fallback improvements from beta.4 ([issue #14](https://github.com/PottsNet/potts-family-books/issues/14)), plus the TinyMCE adapter introduced in beta.3. The existing composer.json compatibility manifest is included in the named installation ZIP. It declares webtrees 2.2.x and PHP 8.3+; this is not a claim of full webtrees 2.3 compatibility.

Before replacing the module folder, back up the database and `data/family-books/` (and any legacy book files remaining in the module resources directory). This is an optional prerelease, not a production-validated stable build. The normal update feed remains unchanged. Test edits, saves, cancelled navigation and switching to plain HTML on a non-production installation first.
