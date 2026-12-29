# Changelog

## 1.1.0-beta.6 - 2026-12-30

- Add Spanish and Catalan translations for the supplied Family Book labels.
- Thanks to Bernat Josep Banyuls i Sala for the community translation contribution.

## 1.1.0-beta.5 - 2026-12-28

- Warn before navigating away from unsaved book details, new book/chapter fields or chapter content (#16).
- Compare the actual rich-editor content, accounting for the engine's initial HTML formatting and preserving guard state when switching to the plain editor.
- Do not warn for unchanged/reverted fields or a full save; protect remaining edits on note-only saves, cancelled submissions and restores.
- Add real browser regression coverage for the Show link and CKEditor/TinyMCE/plain HTML dirty-state checks.
- Include the existing composer.json compatibility manifest in the release ZIP.

## 1.1.0-beta.4 - 2026-12-28

- Fix competing chapter editor initialisers on webtrees 2.2 (#14), respecting the installation-relative asset URL introduced in beta.3.
- Only report CKEditor as ready after instanceReady; automatically restore the visible, editable chapter source if loading fails or times out, and offer an explicit plain HTML editor option.
- Retain saved content and changes made before startup or before switching to the plain editor.
- Add regressions against the official webtrees 2.2.6 editor and generic loading script in a subdirectory, missing/stalled/throwing initialisation and explicit fallback.

## 1.1.0-beta.3 - 2026-12-28

- Added a TinyMCE chapter editor compatibility adapter for the webtrees 2.3 development editor integration (#12).
- Retained CKEditor on webtrees 2.2 and the plain HTML fallback.
- Preserved genealogy record-link attributes, image metadata, iframe selection, live preview and chapter save through the existing shortcode normalizer.
- Added real browser regressions using official webtrees 2.2.8 CKEditor and the pinned upstream TinyMCE bundle.

## 1.1.0-beta.2 - 2026-07-25

### Fixed
- Resolved GitHub Issue #11 by enabling asynchronous loading for the individual-page **Family books** tab.
- Removed the full family-book chapter scan from `hasTabContent()`, which webtrees calls during the initial individual-page request.
- Deferred person-mention discovery to `getTabContent()`, so chapter files are read only when a visitor opens the tab.
- Kept the tab available when enabled; individuals with no linked book mentions now receive the existing empty-state message after opening it.

## 1.1.0-beta.1 - 2026-07-11

First publishing-platform foundation build.

### Added
- Introduced chapter schema version 2 with explicit `type`, `source`, `settings` and `output` metadata.
- Added chapter type choices for narrative, Life Story Engine, descendants, ancestors, timelines, galleries, maps and sources.
- Added content-source metadata for manual HTML, Potts Life Story Engine, webtrees reports, media galleries and external Markdown.
- Added chapter structure controls to the chapter editor and new-chapter form.
- Added automatic, non-destructive migration of legacy chapter entries when books are loaded or saved. Existing chapter HTML remains authoritative and unchanged.
- Added `schema_version: 2` to newly saved `books.json` files.

### Compatibility
- Existing books continue to display and edit normally. Legacy chapters are treated as `narrative` chapters sourced from `manual-html`.
- This build establishes the shared data contract for Potts Family Books and the future Potts Life Story Engine. Automated generation is not yet enabled in this beta.

## 1.0.6 - 2026-07-09

### Fixed
- Set the active chapter tab colour directly in the chapter contents markup and CSS so it no longer flashes Bootstrap blue before settling to the Family Books accent colour.
- Added `aria-current="page"` to the active chapter link in the table of contents.

## 1.0.5 - 2026-07-09

Maintenance release for the current public GitHub issue list.

- Added custom module translation loading from `resources/lang/<locale>/messages.php` and `resources/lang/<locale>/messages.po`, with full-locale and two-letter language fallback.
- Added processing for webtrees embedded statistics variables in chapter HTML, such as `#totalFamilies#`, using the webtrees statistics service.
- Added support for modern webtrees neutral `X...` record IDs by resolving the actual record type from the current tree rather than assuming people start with `I`, families with `F`, sources with `S` and media with `M`.
- Changed generated **People mentioned in this book** indexes to prefer the person’s normal webtrees name by default, while preserving the optional third shortcode value as an explicit index-label override.
- Fixed reference snippets and individual-page mentions so the optional third shortcode value is not displayed as part of the chapter text.
- Improved the manager insert tools so missing person, family or source index data falls back to manual webtrees ID entry instead of only showing an alert.
- Added a manager UI option to include a third person-index label when selected chapter text differs from the webtrees person name.
- Updated documentation for translation files, webtrees variables, modern record IDs, index fallback behaviour and people index labels.

## 1.0.4 - 2026-07-06

Maintenance release for early GitHub issue feedback.

- Added a live webtrees-tree fallback for person, family and source picker data when generated index files are not present in `data/family-books/`.
- Added support for optional person index labels using `[[I1|display name|index name]]`, so chapter text can use a grammatical form while **People mentioned in this book** can use the nominative/index form.
- Preserved optional index labels when record-link chips are opened in the rich editor and saved again.
- Expanded record-shortcode handling to accept alphanumeric webtrees IDs rather than only numeric IDs.
- Updated public documentation for the new shortcode format.

## 1.0.3 - 2026-07-05

Stable release of Potts Family Book.

- Promoted the tested `1.0.3-beta.9` build to a regular stable release.
- Keeps editable book content in `data/family-books/` so module updates do not overwrite user-created books.
- Includes chapter ordering controls so managers can move chapters up or down within a book.
- Includes chapter position selection when creating a new chapter, including adding at the beginning, at the end, or after an existing chapter.
- Includes Custom Module Manager update-service support through `latest-version.txt`.
- Public package includes only sample book data, not private family book content.

## 1.0.3-beta.9 - 2026-07-05

- Added chapter ordering controls so managers can move chapters up or down within a book.
- Added chapter position selection when creating a new chapter, including adding at the beginning, at the end, or after an existing chapter.
- Kept chapter order in `books.json` by preserving the chapter array order, so existing books continue to work without migration.

## 1.0.3-beta.8 - 2026-07-04

- Fixed an infinite recursion bug in `settingsFilePath()` introduced during the protected data-folder migration.
- Fixed `maintenanceReportFilePath()` to write the health report to `data/family-books/book-health-report.json`.

## 1.0.3-beta.7 - 2026-07-03

### Changed

- Moved live editable book storage from `resources/books/` inside the module to `data/family-books/` behind the webtrees data folder.
- Added first-run seeding from the bundled example book into `data/family-books/` when no data folder book library exists yet.
- Added protected image delivery through the module route so book images can live outside the public module asset folder.
- Updated manager/settings file paths and documentation to show the new protected data location.
- Updated package version metadata to `1.0.3-beta.7`.

## 1.0.3-beta.6 - 2026-07-02

### Changed

- Increased book image upload limit to 8 MB and made upload wording consistent.
- Added a clear backup warning to the module settings page because book content is stored under `resources/books/`.
- Collapsed advanced maintenance by default on the settings page and added settings-page styling that works in the administration layout.
- Changed book-image cards from “Insert in chapter” to “Copy chapter path” outside the chapter editor to avoid confusion.
- Added cover/hero image feedback reminding managers to save book details after setting an image.
- Removed the unused legacy `editor.phtml` view from the public package.

## 1.0.3-beta.5 - 2026-07-02

### Changed

- Improved the Manage family books layout so the existing book list and create-book workflow have clearer page hierarchy.
- Added a How photos work guide to explain that images are uploaded after selecting a book.
- Added clearer per-book image upload guidance showing where photos are stored.
- Added a selected-book summary panel with quick links to upload photos and manage chapters.
- Widened the create-book section and made the form less cramped on larger screens.
- Updated package version metadata to `1.0.3-beta.5`.

## 1.0.3-beta.4 - 2026-07-02

### Changed

- Changed the module title shown in the webtrees module list to `Potts Family Book`.
- Added a proper webtrees module configuration page using the module settings/configure action.
- Moved module settings and advanced maintenance out of the book management page.
- Removed the Settings button from the public book library page.
- Kept the public library page focused on reading, creating and managing books.
- Updated package version metadata to `1.0.3-beta.4`.

## 1.0.3-beta.3 - 2026-07-02

### Changed

- Reworked the manager page layout so the everyday workflow appears first: getting started, existing books and create new book.
- Moved settings into a cleaner full-width settings card below the main workspace.
- Moved release checks, research workflow and detailed health checks into an Advanced maintenance section.
- Replaced the manager Bootstrap row/column layout with module-specific grid classes to reduce theme layout conflicts.
- Improved the bundled example book cover image and changed library cover thumbnails to display the full cover instead of cropping it.
- Improved visibility of manager action buttons on the public library page.
- Updated package version metadata to `1.0.3-beta.3`.

## 1.0.3-beta.2 - 2026-07-02

### Changed

- Improved the first-run experience for new installations.
- Added manager call-to-action buttons on the public library page for creating books, managing books and opening settings.
- Added an empty-state message when no books have been created or published.
- Expanded the settings panel with library title, library introduction, show/hide example book, default new-book visibility and print/export controls.
- Added a getting-started panel to the manager screen.
- New books now open directly in the manager after creation.
- Updated package version metadata to `1.0.3-beta.2`.

## 1.0.3-beta.1 - 2026-07-02

### Changed

- Prepared the module for public GitHub release.
- Removed private bundled family books, generated indexes, reports, backups and CSV files from the release package.
- Added a small demonstration book using the English royal family as sample content.
- Replaced Potts/Carr-specific helper text in the manager screen with generic examples.
- Added GitHub latest-version and support URLs to the module metadata.
- Added upload validation using `getimagesize()` after image upload.
- Added `.gitignore`, `LICENSE`, `CHANGELOG.md` and `latest-version.txt`.

## 1.0.2

- Added chapter deletion and recovery.
- Public visitors only see published books and chapters.
- Existing chapter backups and image handling retained.
