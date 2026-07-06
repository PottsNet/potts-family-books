# Potts Family Book for webtrees

Potts Family Book adds a **Books** menu item to webtrees and lets tree managers publish family-history books as chapter-based HTML pages.

The module is designed for digitised family booklets, migration stories, ancestor biographies, local-history chapters and other long-form family history material that is easier to read as a book than as isolated GEDCOM facts.

## Version

`1.0.4`

This maintenance release fixes early public feedback from GitHub issues. It keeps the protected `data/family-books/` storage model, improves the chapter insert tools when generated index files are missing and adds optional nominative/index labels for people mentioned in a book.

## Features

- Adds a **Books** item to the main webtrees menu.
- Displays books with cover pages, hero images, tags, metadata and chapter contents.
- Supports chapter-based HTML pages.
- Provides manager-only book and chapter editing.
- Lets managers move chapters up/down and insert new chapters at the beginning, at the end, or after an existing chapter.
- Includes per-book image upload and image insertion tools.
- Supports person, family, source and media shortcodes, including optional separate index labels for people.
- Adds optional individual-page mentions through a **Family books** tab.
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

Directly pasting images into the rich editor is blocked, because pasted base64 images make chapter HTML very large and difficult to back up safely.

## Shortcodes

Inside chapter HTML, use shortcodes to link back to webtrees records:

```text
[[I1|Example person]]
[[F1|Example family]]
[[S1|Example source]]
[[M1|Example media record]]
```

Replace the example IDs with the actual webtrees record IDs from your tree.

For languages where a person’s name changes form inside a sentence, person links can include an optional third value. The first value is shown in the chapter text and the third value is used in generated indexes such as **People mentioned in this book**:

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

## Privacy notes

The individual-page tab and person links rely on webtrees privacy checks. Do not publish sensitive notes, private images, living-person details or copyrighted material unless you have the right to do so.

Only trusted managers should be allowed to edit chapter HTML.

## GitHub packaging notes

The public repository should not include private family books, generated index files, reports or backups. If generated index files are not present, the manager editor will try to build person, family and source picker data from the current webtrees tree at runtime. The included `.gitignore` excludes common generated files such as:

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
