# Potts Family Book for webtrees

Potts Family Book adds a **Books** menu item to webtrees and lets tree managers publish family-history books as chapter-based HTML pages.

The module is designed for digitised family booklets, migration stories, ancestor biographies, local-history chapters and other long-form family history material that is easier to read as a book than as isolated GEDCOM facts.

## Version

`1.1.0-beta.5`

This beta adds a browser-native warning for unsaved book and chapter changes, including rich-text edits and partial note-only saves (#16). It retains the editor reliability changes in beta.4.

Beta.4 addresses chapter editor startup on webtrees 2.2 installations, including installations in subdirectories (#14). The chapter field has a single editor owner and a **Use plain HTML editor** option; if CKEditor cannot finish loading, chapter text is retained in the visible plain field. It also includes the TinyMCE compatibility work introduced in beta.3.

This beta also resolves GitHub Issue #11 by loading the individual-page **Family books** tab asynchronously. Book chapters are searched only after the tab is opened, so the initial individual page no longer waits for a full book scan.

This beta begins the transition from a chapter viewer into a family-history publishing platform. It introduces a structured chapter model that can accept manual writing today and connect cleanly to Potts Life Story Engine, webtrees reports, galleries, timelines, maps and citation tools in later releases.

## Features

- Adds a **Books** item to the main webtrees menu.
- Displays books with cover pages, hero images, tags, metadata and chapter contents.
- Supports chapter-based HTML pages.
- Uses chapter schema version 2 with chapter type, content source, settings and generated-output metadata.
- Migrates existing chapter records automatically without changing or deleting their HTML files.
- Provides manager-only book and chapter editing.
- Lets managers move chapters up/down and insert new chapters at the beginning, at the end, or after an existing chapter.
- Includes per-book image upload and image insertion tools.
- Supports person, family, source and media shortcodes, including modern webtrees `X...` record IDs and optional separate index labels for people.
- Uses webtrees names by default in generated **People mentioned in this book** indexes, with an optional shortcode override where needed.
- Supports webtrees embedded statistics variables such as `#totalFamilies#` in chapter HTML.
- Adds optional individual-page mentions through a **Family books** tab.
- Supports module translation files under `resources/lang/`.
- Includes public search, book-level search and search highlighting.
- Provides optional print/export view for browser printing or saving as PDF.
- Includes chapter research status, manager notes, backups, restore and health checks.
- Provides a proper module settings page from the webtrees module list/configuration area.

## Requirements

- webtrees 2.2.x recommended.
- PHP version supported by your webtrees installation.
- Write access for the web server user to `data/family-books/` if managers will edit books through the web interface.

## Installation

1. Download the release ZIP from GitHub.
2. Extract it.
3. Upload the `potts-family-books` folder to:

```text
modules_v4/potts-family-books
```

4. In webtrees, go to **Control panel → Modules** and enable **Potts Family Book**.
5. Open the **Books** menu item on your tree.
6. If you are logged in as a manager, use **Create a new book** or **Manage books** from the top of the library page.

## First setup

The public package includes a demonstration book:

```text
Example Book: The English Royal Family
```

It is included only as a guide to layout, images, chapters and shortcodes. You can leave it visible while testing, hide it from the module settings page, unpublish it, delete it, or replace it with your own book.

To manage books, log in as a tree manager and open:

```text
Books → Manage books
```

Managers also see direct **Create a new book** and **Manage books** buttons on the library page.

## Settings

Open **Control panel → Modules → Potts Family Book → Settings/configure** to configure:

- Library page title.
- Library introduction text.
- Whether the bundled example book is shown.
- Default visibility for newly created books.
- Whether print/export view is available.
- Whether the individual-page **Family books** tab is shown.
- Whether visitors can search books.
- Default inserted image layout.

## Book storage

Editable book content is stored outside the module folder in the protected webtrees data area:

```text
data/family-books/
```

Important files are:

```text
data/family-books/books.json
data/family-books/settings.json
data/family-books/chapter-notes.json
data/family-books/<book-slug>/<chapter-slug>.html
data/family-books/<book-slug>/images/
```

The module still includes a small starter/example book under `resources/books/`. On first run, if `data/family-books/books.json` does not exist, the module copies that starter content into `data/family-books/`. After that, the data folder is the live source of truth. Updating or replacing `modules_v4/potts-family-books/` should not overwrite created books.

### Migrating from an older beta

If you used an earlier beta that stored real books in:

```text
modules_v4/potts-family-books/resources/books/
```

copy that entire folder to:

```text
data/family-books/
```

before replacing the module folder with this version. This is especially important if you update modules by deleting and replacing the whole module directory.

## Creating a book

1. Open **Books** while logged in as a manager.
2. Select **Create a new book**, or open **Manage books** and use the **Create new book** section.
3. Enter a title, optional slug, author/compiler, year, description and tags.
4. Click **Manage** beside the new book.
5. Add, rename, reorder or insert chapters where they belong in the book.
6. Upload book images and insert them into chapters from the chapter editor.
7. Set chapter research status to **Published** when ready.
8. Mark the book as **Published** when visitors should see it.

Managers can see draft and unpublished content. Public visitors only see published books and chapters.

## Chapter order

Managers can reorder chapters from the selected book management page. Use **Move up** and **Move down** beside each chapter to change the reading order.

When adding a new chapter, choose whether it should be added at the end, at the beginning, or after an existing chapter. This makes it possible to insert a new chapter between two chapters without editing `books.json` manually.

Chapter order is stored using the existing `chapters` array order in `data/family-books/books.json`, so existing books do not need a migration.

## Images and photos

Photos are stored per book. When a manager uploads an image for a book, the module saves it into:

```text
data/family-books/<book-slug>/images/
```

After upload, open a chapter for editing and choose the image from the editor tools. The editor inserts a clean shortcode such as:

```text
[[book-image|images/example.jpg|Caption text|thumb-right]]
```

The module also lets managers set uploaded images as the book cover or hero image. webtrees media records can be inserted into chapters without copying the original media file into the book folder.

### Chapter editor compatibility

Family Books uses CKEditor on webtrees 2.2 and supports the local TinyMCE bundle supplied by webtrees' new rich-text module when available. The chapter editor keeps its own genealogy link and image attributes rather than relying on generic HTML block settings. It synchronises the editor, live preview and chapter form, and returns record links and image figures to their portable shortcode format on save. If the rich editor is disabled or cannot load, the original HTML textarea remains available. No external editor CDN is required.

Compatibility with the webtrees 2.3 development editor is being tested against the exact upstream TinyMCE introduction commit; this is not a claim of compatibility with all future 2.3 changes.

Directly pasting images into the rich editor is blocked, because pasted base64 images make chapter HTML very large and difficult to back up safely.

## Shortcodes

Inside chapter HTML, use shortcodes to link back to webtrees records:

```text
[[I1|Example person]]
[[F1|Example family]]
[[S1|Example source]]
[[M1|Example media record]]
```

Modern webtrees sites may use neutral record IDs such as `X123` for people, families, sources and media. These are supported too, because the module now resolves the record type from the current tree instead of relying only on the first letter of the ID:

```text
[[X123|Example person]]
[[X456|Example family]]
[[X789|Example source]]
```

Replace the example IDs with the actual webtrees record IDs from your tree.

Generated indexes such as **People mentioned in this book** now use the person’s normal webtrees name by default. This avoids index entries being affected by the grammatical form used in chapter prose.

For languages where a person’s name changes form inside a sentence, person links can still include an optional third value. The first value is shown in the chapter text and the third value overrides the generated index label. The manager person picker can add this third value automatically when selected chapter text differs from the webtrees name:

```text
[[I1|Alexandra Veľkého|Alexander Veľký]]
```

Book image shortcode example:

```text
[[book-image|images/example.jpg|Caption text|thumb-right]]
```

Supported image layouts include:

```text
thumb-right
thumb-left
thumb
medium
full
```

## webtrees statistics variables

Chapter HTML can include the same embedded statistics variables that webtrees supports in HTML blocks. These are processed when a chapter is displayed. Examples include:

```text
#gedcomTitle#
#totalIndividuals#
#totalFamilies#
```

The available variable names come from the webtrees statistics service, so they follow the same naming used by webtrees itself.

## Translation files

The module can load custom translation files from:

```text
resources/lang/<locale>/messages.php
resources/lang/<locale>/messages.po
```

For example:

```text
resources/lang/de/messages.po
resources/lang/sk/messages.php
resources/lang/fr/messages.po
```

The module first checks the full locale, then falls back to the two-letter language code. A `messages.php` file should return an array of source text to translated text. A `messages.po` file can use normal gettext-style `msgid` and `msgstr` entries.

## Privacy notes

The individual-page tab and person links rely on webtrees privacy checks. Do not publish sensitive notes, private images, living-person details or copyrighted material unless you have the right to do so.

Only trusted managers should be allowed to edit chapter HTML.

## GitHub packaging notes

The public repository should not include private family books, generated index files, reports or backups. If generated index files are not present, the manager editor will try to build person, family and source picker data from the current webtrees tree at runtime. If no runtime index is available, the insert buttons fall back to a manual ID prompt instead of blocking the manager workflow. The included `.gitignore` excludes common generated files such as:

```text
data/family-books/person-index.php
data/family-books/family-index.php
data/family-books/source-index.php
data/family-books/person-media-index.php
data/family-books/media-fact-index.php
data/family-books/book-health-report.json
data/family-books/_chapter-backups/
data/family-books/_deleted-chapters/
data/family-books/*.bak
data/family-books/*.csv
```

## Support

Use GitHub issues for bugs, suggestions and compatibility reports:

```text
https://github.com/PottsNet/potts-family-books/issues
```

## Licence

GPL-3.0-or-later.

## Upgrading

From `1.0.3-beta.8` onwards, created books are stored in `data/family-books/` rather than inside the module folder. Back up `data/family-books/` with the rest of your webtrees data. If you are upgrading from an older beta, copy `modules_v4/potts-family-books/resources/books/` to `data/family-books/` before replacing the module folder.
