# Potts Family Book 1.1.0-beta.3

Compatibility beta for the editor change planned in webtrees 2.3, addressing issue #12. The chapter editor continues to use CKEditor on webtrees 2.2. A newer installation with the enabled webtrees TinyMCE module uses its bundled TinyMCE editor, with a plain HTML fallback when the rich editor is unavailable.

The genealogy buttons retain person, family and source links, selected chapter text, book images and media attributes. The existing chapter normalization converts rich-editor figures and record chips back into portable shortcodes on save.

The automated Chromium tests exercise the real CKEditor bundle shipped with webtrees 2.2.8 and the TinyMCE bundle from upstream commit 87a58f89f6c5bae14af0b6568c78a72b3333472e, including selection, link and image insert, preview, save, PHP shortcode round-trip and missing/failed rich-editor fallback. This is targeted compatibility testing, not a test of a complete future webtrees 2.3 release or a production website.

Back up the webtrees database and `data/family-books/` before replacing the `modules_v4/potts-family-books/` directory. The module archive does not contain or replace your live books. The existing public update feed stays at beta.2 until the future core editor release is verified, so beta.3 is an optional prerelease for testing. Please report any issues in #12.
