# Book content folder

This folder contains the module's editable book data.

The public GitHub package includes only a small demonstration book. Do not commit private family books, generated indexes, reports, backups or uploaded images unless you deliberately intend to publish them.

Files usually managed by the module:

- `books.json` — book and chapter metadata
- `settings.json` — module settings
- `chapter-notes.json` — manager research status and notes
- `<book-slug>/` — chapter HTML and book images

Generated/private files such as `person-index.php`, `family-index.php`, reports, backups and deleted-chapter archives are ignored by `.gitignore`.

## Update warning

Before updating or replacing the module folder, back up this entire `resources/books/` directory. It contains created books, chapter HTML files and uploaded images.
