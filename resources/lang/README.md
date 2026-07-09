# Translation files

Potts Family Book can load custom translations from this folder.

Use either of these formats:

```text
resources/lang/<locale>/messages.php
resources/lang/<locale>/messages.po
```

Examples:

```text
resources/lang/de/messages.po
resources/lang/fr/messages.php
resources/lang/sk/messages.po
```

The module checks the full locale first, then falls back to the two-letter language code. For example, `de-AT` will check `resources/lang/de-AT/` and then `resources/lang/de/`.

A PHP translation file should return an array:

```php
<?php
return [
    'Books' => 'Bücher',
];
```

A PO translation file should use normal gettext-style `msgid` and `msgstr` entries.
