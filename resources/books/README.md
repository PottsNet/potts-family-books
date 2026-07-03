# Book content folder

This folder contains starter/example book data only. Live editable book data is copied to and managed from `data/family-books/`.

The public GitHub package includes only a small demonstration book. Do not commit private family books, generated indexes, reports, backups or uploaded images unless you deliberately intend to publish them.

Files copied to `data/family-books/` on first run:

- `books.json` — book and chapter metadata
- `settings.json` — module settings
- `chapter-notes.json` — manager research status and notes
- `<book-slug>/` — chapter HTML and book images

Generated/private files such as `person-index.php`, `family-index.php`, reports, backups and deleted-chapter archives should live in `data/family-books/`, not in this packaged starter folder.

## Update note

Do not store live books here. Store or migrate live books to `data/family-books/` so module updates can replace the module folder safely.
