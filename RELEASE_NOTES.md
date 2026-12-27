# Potts Family Book 1.1.0-beta.4

Chapter editor reliability beta, addressing [issue #14](https://github.com/PottsNet/potts-family-books/issues/14). The chapter edit field no longer competes with webtrees' generic CKEditor initialiser. The module uses the correct installation-relative URL (introduced in beta.3), including for sites installed in a subdirectory.

The editor is reported ready only once it has actually started. If the editor fails to load or does not finish starting, the module exposes the original editable HTML field instead of a hidden or empty editor. A **Use plain HTML editor** button also lets editors deliberately switch without discarding chapter text.

This beta retains the TinyMCE compatibility adapter in beta.3 (issue #12), plus the existing genealogy links, image metadata, preview and PHP shortcode conversion. Browser regression testing covers the official webtrees 2.2.6 and 2.2.8 CKEditor builds, including the real core loader and subdirectory URLs, injected load/startup failure cases, switching to HTML, and the upstream TinyMCE bundle. This does not constitute confirmation on the reporting user's live installation.

Back up the database and `data/family-books/` (and any books remaining in the old module resources directory) before replacing the module folder. Release ZIP and SHA-256 checksum are provided. The normal update feed remains on beta.2; beta.4 is optional while the new editor compatibility and reported installation are being verified.
