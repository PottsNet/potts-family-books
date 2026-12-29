<?php

declare(strict_types=1);

namespace JasonPotts\WebtreesModules\FamilyBooks;

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\FlashMessages;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Statistics;
use Fisharebest\Webtrees\Menu;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\View;
use Fisharebest\Webtrees\Webtrees;
use Fisharebest\Localization\Translation;
use Fisharebest\Webtrees\Module\AbstractModule;
use Fisharebest\Webtrees\Module\ModuleCustomInterface;
use Fisharebest\Webtrees\Module\ModuleCustomTrait;
use Fisharebest\Webtrees\Module\ModuleConfigInterface;
use Fisharebest\Webtrees\Module\ModuleConfigTrait;
use Fisharebest\Webtrees\Module\ModuleGlobalInterface;
use Fisharebest\Webtrees\Module\ModuleGlobalTrait;
use Fisharebest\Webtrees\Module\ModuleMenuInterface;
use Fisharebest\Webtrees\Module\ModuleTabInterface;
use Fisharebest\Webtrees\Module\ModuleMenuTrait;
use Fisharebest\Webtrees\Module\ModuleTabTrait;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use function response;

return new class extends AbstractModule implements ModuleCustomInterface, ModuleConfigInterface, ModuleGlobalInterface, ModuleMenuInterface, ModuleTabInterface, RequestHandlerInterface
{
    use ModuleCustomTrait;
    use ModuleConfigTrait;
    use ModuleGlobalTrait;
    use ModuleMenuTrait;
    use ModuleTabTrait;

    private const ROUTE_URL = '/tree/{tree}/family-books';
    private const VERSION = '1.1.0-beta.6';
    private const BOOK_DATA_DIR = 'family-books';
    private const MAX_IMAGE_UPLOAD_BYTES = 8388608; // 8 MB

    public function title(): string
    {
        return I18N::translate('Potts Family Book');
    }

    public function description(): string
    {
        return I18N::translate('Display family history books as HTML pages inside webtrees.');
    }

    public function customModuleAuthorName(): string
    {
        return 'Jason Potts';
    }

    public function customModuleVersion(): string
    {
        return self::VERSION;
    }

    public function customModuleLatestVersion(): string
    {
        return $this->customModuleVersion();
    }

    public function customModuleLatestVersionUrl(): string
    {
        return 'https://raw.githubusercontent.com/PottsNet/potts-family-books/main/latest-version.txt';
    }

    public function customModuleSupportUrl(): string
    {
        return 'https://github.com/PottsNet/potts-family-books/issues';
    }

    /**
     * Load module translations from resources/lang/.
     *
     * webtrees calls this method for enabled custom modules and merges the
     * returned phrases into its normal translation catalogue.  Translators can
     * add either resources/lang/<locale>/messages.po or
     * resources/lang/<locale>/messages.php, with a two-letter language fallback
     * such as resources/lang/de/messages.po for de-DE/de-AT users.
     *
     * @return array<string,string>
     */
    public function customTranslations(string $language): array
    {
        $language = trim(str_replace('_', '-', $language));
        if ($language === '') {
            return [];
        }

        $language_codes = array_values(array_unique(array_filter([
            $language,
            strtolower($language),
            substr($language, 0, 2),
            strtolower(substr($language, 0, 2)),
        ])));

        foreach ($language_codes as $language_code) {
            $folder = $this->resourcesFolder() . 'lang/' . $language_code . '/';

            $php_file = $folder . 'messages.php';
            if (is_file($php_file)) {
                try {
                    $translations = include $php_file;
                    if (is_array($translations)) {
                        /** @var array<string,string> $translations */
                        return $translations;
                    }
                } catch (\Throwable $ex) {
                    return [];
                }
            }

            $po_file = $folder . 'messages.po';
            if (is_file($po_file) && class_exists(Translation::class)) {
                try {
                    return (new Translation($po_file))->asArray();
                } catch (\Throwable $ex) {
                    return [];
                }
            }
        }

        return [];
    }

    public function getAdminAction(ServerRequestInterface $request): ResponseInterface
    {
        $this->layout = 'layouts/administration';

        $settings = $this->loadSettings();
        $books = $this->loadBooks();
        $books_writable = is_writable($this->booksPath()) && is_writable($this->booksFilePath());
        $health_report = $this->healthCheck($books);
        $stable_release_summary = $this->stableReleaseSummary($books, $health_report, $books_writable);

        return $this->viewResponse($this->name() . '::settings', [
            'title'                    => I18N::translate('Potts Family Book settings'),
            'settings'                 => $settings,
            'health_report'            => $health_report,
            'stable_release_summary'   => $stable_release_summary,
            'settings_file'            => $this->settingsFilePath(),
            'maintenance_report_file'  => $this->maintenanceReportFilePath(),
            'books_file'               => $this->booksFilePath(),
            'books_root'               => $this->booksPath() . DIRECTORY_SEPARATOR,
            'is_writable'              => $books_writable,
            'config_url'               => $this->getConfigLink(),
        ]);
    }

    public function postAdminAction(ServerRequestInterface $request): ResponseInterface
    {
        $parsed_body = $request->getParsedBody();
        $body = is_array($parsed_body) ? $parsed_body : [];
        $action = (string) ($body['action'] ?? 'update-settings');

        try {
            if ($action === 'rebuild-maintenance') {
                [$messages, $errors] = $this->saveMaintenanceReport();
            } else {
                [$messages, $errors] = $this->saveSettingsAction($body);
            }
        } catch (\Throwable $ex) {
            $messages = [];
            $errors = ['The settings action failed: ' . $ex->getMessage()];
        }

        foreach ($messages as $message) {
            FlashMessages::addMessage($message, 'success');
        }

        foreach ($errors as $error) {
            FlashMessages::addMessage($error, 'danger');
        }

        return redirect($this->getConfigLink());
    }

    public function boot(): void
    {
        $route_map = Registry::routeFactory()->routeMap();
        $route_map->get($this->bookRouteName(), self::ROUTE_URL, $this);
        $route_map->post($this->bookPostRouteName(), self::ROUTE_URL, $this);
        View::registerNamespace($this->name(), $this->resourcesFolder() . 'views/');
    }

    public function resourcesFolder(): string
    {
        return __DIR__ . '/resources/';
    }

    /**
     * User-created books live in webtrees/data/family-books so module updates
     * can replace the module folder without overwriting book content.
     */
    private function booksRootPath(): string
    {
        $data_dir = defined(Webtrees::class . '::DATA_DIR') ? Webtrees::DATA_DIR : dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR;
        $root = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $data_dir), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . self::BOOK_DATA_DIR;

        $this->ensureBooksRootPath($root);

        return $root;
    }

    private function booksPath(string $relative = ''): string
    {
        $relative = trim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative), DIRECTORY_SEPARATOR);

        return $relative === '' ? $this->booksRootPath() : $this->booksRootPath() . DIRECTORY_SEPARATOR . $relative;
    }

    private function packagedBooksRootPath(): string
    {
        return $this->resourcesFolder() . 'books';
    }

    private function ensureBooksRootPath(string $root): void
    {
        if (!is_dir($root)) {
            @mkdir($root, 0775, true);
        }

        // First run migration/seed. If data/family-books has no books.json yet,
        // copy the bundled starter/example content into the protected data folder.
        if (is_dir($root) && !is_file($root . DIRECTORY_SEPARATOR . 'books.json') && is_dir($this->packagedBooksRootPath())) {
            $this->copyDirectoryIfMissing($this->packagedBooksRootPath(), $root);
        }
    }

    private function copyDirectoryIfMissing(string $source, string $target): void
    {
        if (!is_dir($source) || !is_dir($target)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }

            $relative = substr($item->getPathname(), strlen($source) + 1);
            $destination = $target . DIRECTORY_SEPARATOR . $relative;

            if ($item->isDir()) {
                if (!is_dir($destination)) {
                    @mkdir($destination, 0775, true);
                }
                continue;
            }

            if ($item->isFile() && !is_file($destination)) {
                $folder = dirname($destination);
                if (!is_dir($folder)) {
                    @mkdir($folder, 0775, true);
                }
                @copy($item->getPathname(), $destination);
            }
        }
    }

    private function booksFilePath(): string
    {
        return $this->booksPath('books.json');
    }

    public function defaultMenuOrder(): int
    {
        return 95;
    }

    private function bookRouteName(): string
    {
        return $this->name() . '-route';
    }

    private function bookPostRouteName(): string
    {
        return $this->name() . '-route-post';
    }

    public function getMenu(Tree $tree): ?Menu
    {
        $url = route($this->bookRouteName(), ['tree' => $tree->name()]);

        return new Menu(I18N::translate('Books'), e($url), $this->name());
    }


    public function defaultTabOrder(): int
    {
        return 95;
    }

    public function hasTabContent(Individual $individual): bool
    {
        if (!$this->settingsBool('show_person_tab')) {
            return false;
        }

        if (method_exists($individual, 'canShow') && !$individual->canShow()) {
            return false;
        }

        // webtrees calls hasTabContent() while building every individual page.
        // Searching all book chapters here makes the whole page wait, even when
        // the visitor never opens this tab. Keep this check deliberately cheap
        // and discover the actual mentions in getTabContent() after the click.
        return true;
    }

    public function isGrayedOut(Individual $individual): bool
    {
        return false;
    }

    public function canLoadAjax(): bool
    {
        return true;
    }

    public function getPreLoadContent(): string
    {
        return '';
    }

    public function getTabContent(Individual $individual): string
    {
        $tree = $individual->tree();
        $mentions = $this->individualBookMentions($tree, $individual->xref());

        return view($this->name() . '::individual-mentions', [
            'tree'       => $tree,
            'individual' => $individual,
            'mentions'   => $mentions,
            'books_url'  => route($this->bookRouteName(), ['tree' => $tree->name()]),
        ]);
    }

    public function headContent(): string
    {
        return '<style>
            /* Match the classic webtrees main-menu icon layout: icon above the label. */
            .' . $this->name() . ' > .nav-link,
            .' . $this->name() . ' > a,
            .' . $this->name() . ' .nav-link {
                text-align: center;
            }
            .' . $this->name() . ' > .nav-link::before,
            .' . $this->name() . ' > a::before,
            .' . $this->name() . ' .nav-link::before {
                content: "";
                display: block;
                width: 32px;
                height: 32px;
                margin: 0 auto 0.25rem;
                background-image: url(' . $this->assetUrl("icons/family-books-menu-32.png") . ');
                background-repeat: no-repeat;
                background-size: 32px 32px;
                background-position: center;
            }
            .dropdown-menu .' . $this->name() . ' .nav-link::before,
            .dropdown-menu .' . $this->name() . ' > a::before {
                display: inline-block;
                width: 16px;
                height: 16px;
                margin: 0 0.35rem 0 0;
                vertical-align: -0.15em;
                background-size: 16px 16px;
            }

            .family-books-index,
            .family-books-page,
            .family-books-cover-page { max-width: 1220px; }
            .family-books-library-hero,
            .family-books-book-hero {
                border-radius: 0.75rem;
                overflow: hidden;
                border: 1px solid #d9d9d9;
                background: linear-gradient(135deg, #f7fbff 0%, #edf3fb 50%, #ffffff 100%);
                margin-bottom: 1.5rem;
                box-shadow: 0 0.35rem 1.2rem rgba(0,0,0,0.06);
            }
            .family-books-library-hero-inner {
                padding: 1.5rem;
            }
            .family-books-library-hero h2,
            .family-books-book-hero h2 {
                margin: 0 0 0.5rem;
                font-weight: 700;
            }
            .family-books-library-hero p,
            .family-books-book-hero p { color: #555; }
            .family-books-library-stats {
                display: flex;
                flex-wrap: wrap;
                gap: 0.75rem;
                margin-top: 1rem;
            }
            .family-books-stat {
                background: rgba(255,255,255,0.85);
                border: 1px solid #e2e2e2;
                border-radius: 999px;
                padding: 0.35rem 0.75rem;
                color: #444;
                font-size: 0.92rem;
            }
            .family-books-grid { align-items: stretch; }
            .family-books-index .card,
            .family-books-page .card,
            .family-books-cover-page .card { margin-bottom: 1rem; }
            .family-books-index .card {
                border-color: #d8d8d8;
                transition: box-shadow 0.15s ease-in-out, transform 0.15s ease-in-out;
                overflow: hidden;
            }
            .family-books-index .card:hover {
                box-shadow: 0 0.35rem 0.9rem rgba(0,0,0,0.08);
                transform: translateY(-1px);
            }
            .family-books-index .card-title a { text-decoration: none; }
            .family-books-card-image {
                height: 230px;
                background: #f7f2e8;
                border-bottom: 1px solid #e2e2e2;
                display: flex;
                align-items: center;
                justify-content: center;
                overflow: hidden;
                padding: 0.5rem;
            }
            .family-books-card-image img {
                width: 100%;
                height: 100%;
                object-fit: contain;
            }
            .family-books-card-fallback {
                width: 100%;
                height: 100%;
                display: flex;
                align-items: center;
                justify-content: center;
                background: linear-gradient(135deg, #eef5ff, #fff);
                font-size: 3rem;
            }
            .family-books-card-meta { font-size: 0.9rem; color: #666; }
            .family-books-tags { display: flex; flex-wrap: wrap; gap: 0.35rem; margin: 0.75rem 0; }
            .family-books-tag {
                display: inline-block;
                border-radius: 999px;
                background: #eef4ff;
                color: #27517d;
                border: 1px solid #d5e3f7;
                padding: 0.2rem 0.55rem;
                font-size: 0.82rem;
            }
            .family-books-book-hero {
                position: relative;
                min-height: 360px;
                display: flex;
                align-items: stretch;
                background: #111;
            }
            .family-books-book-hero-image {
                position: absolute;
                inset: 0;
                background-position: center;
                background-size: cover;
                opacity: 0.45;
                filter: saturate(0.85);
            }
            .family-books-book-hero-overlay {
                position: relative;
                z-index: 1;
                width: 100%;
                display: flex;
                align-items: flex-end;
                padding: 2rem;
                background: linear-gradient(90deg, rgba(0,0,0,0.72), rgba(0,0,0,0.35), rgba(0,0,0,0.1));
            }
            .family-books-book-hero-content { max-width: 760px; color: #fff; }
            .family-books-book-hero-content h2 { color: #fff; font-size: 2.4rem; }
            .family-books-book-hero-content p { color: rgba(255,255,255,0.88); }
            .family-books-book-meta { margin: 0.75rem 0 1rem; color: rgba(255,255,255,0.88); }
            .family-books-book-meta span + span::before { content: " • "; opacity: 0.8; }
            .family-books-cover-layout { display: grid; grid-template-columns: minmax(0, 2fr) minmax(260px, 1fr); gap: 1rem; }
            .family-books-contents-list .list-group-item { display: flex; justify-content: space-between; gap: 0.75rem; align-items: center; }
            .family-books-chapter-number { color: #777; font-size: 0.85rem; white-space: nowrap; }
            .family-books-chapter-header {
                border-bottom: 1px solid #ececec;
                margin-bottom: 1.25rem;
                padding-bottom: 0.75rem;
            }
            .family-books-chapter-kicker { color: #666; font-size: 0.9rem; margin-bottom: 0.35rem; }
            .family-books-chapter { line-height: 1.65; font-size: 1.05rem; }
            .family-books-chapter img { max-width: 100%; height: auto; }
            .family-books-chapter h2,
            .family-books-chapter h3 { margin-top: 1.5rem; }
            .family-books-page,
            .family-books-cover-page,
            .family-books-index,
            .family-books-manage,
            .family-books-print-page {
                --family-books-accent: #155e75;
                --family-books-accent-border: #d89a2b;
            }
            .family-books-toc { position: sticky; top: 1rem; }
            .family-books-toc .list-group-item.active,
            .family-books-toc .list-group-item.active:hover,
            .family-books-toc .list-group-item.active:focus {
                background-color: var(--family-books-accent) !important;
                border-color: var(--family-books-accent) !important;
                color: #fff !important;
                font-weight: 700;
            }
            .family-books-toc .list-group-item.active {
                border-left: 0.25rem solid var(--family-books-accent-border) !important;
                padding-left: calc(1rem - 0.25rem);
            }
            .family-books-nav { display: flex; justify-content: space-between; gap: 1rem; margin: 2rem 0 1rem; }
            .family-books-cover { text-align: center; margin: 1rem 0 2rem; }
            .family-books-cover h1 { font-size: 2.1rem; font-weight: 700; margin-bottom: 1rem; }
            .family-books-cover .book-subtitle { font-size: 1.25rem; color: #555; }
            .family-books-photo { margin: 1.5rem auto; text-align: center; }
            .family-books-photo img { max-width: 100%; height: auto; border: 1px solid #ddd; border-radius: 0.25rem; padding: 0.25rem; background: #fff; }
            .family-books-photo-thumb img { max-width: 170px; max-height: 220px; object-fit: cover; }
            .family-books-photo-medium img { max-width: 420px; }
            .family-books-photo-full img { width: 100%; }
            .family-books-photo-left { float: left; max-width: 190px; margin: 0.25rem 1rem 1rem 0; }
            .family-books-photo-right { float: right; max-width: 190px; margin: 0.25rem 0 1rem 1rem; }
            .family-books-photo-left img, .family-books-photo-right img { max-width: 170px; max-height: 220px; object-fit: cover; }
            .family-books-chapter::after { content: ""; display: block; clear: both; }
            .family-books-photo.family-books-child-portrait img { max-width: 180px; max-height: 260px; object-fit: contain; }
            .family-books-photo figcaption { margin-top: 0.5rem; font-size: 0.95rem; color: #555; font-style: italic; }
            .family-books-quote { border-left: 4px solid #d5e3f7; margin: 1.25rem 0; padding: 0.75rem 1rem; background: #f7fbff; color: #333; font-style: italic; }
            .family-books-chapter ul { margin-bottom: 1rem; }
            .family-books-chapter .photo-list { padding-left: 1.25rem; }
            .family-books-chapter .photo-list li { margin-bottom: 0.45rem; }
            .family-books-chapter .editor-note { border-left: 4px solid #ccc; padding-left: 1rem; color: #333; }
            .family-books-person-link { font-weight: 600; }
            .family-books-admin-actions { margin-top: 1rem; display: flex; gap: 0.5rem; flex-wrap: wrap; align-items: center; }
            .family-books-library-manager-actions .btn { min-width: 11rem; }
            .family-books-admin-note { color: #556; font-size: 0.92rem; align-self: center; }
            .family-books-admin-settings { max-width: 1100px; }
            .family-books-empty-state .card-body,
            .family-books-getting-started .card-body { padding: 1.25rem; }
            .family-books-getting-started ol { padding-left: 1.2rem; }
            .family-books-getting-started li { margin-bottom: 0.35rem; }
            .family-books-photo-workflow .card-body { padding: 1rem 1.25rem; }
            .family-books-photo-steps {
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
                gap: 1rem;
            }
            .family-books-photo-steps p { margin: 0.35rem 0 0; color: #555; }
            .family-books-card-header-split {
                display: flex;
                flex-wrap: wrap;
                justify-content: space-between;
                gap: 0.5rem 1rem;
                align-items: center;
            }
            .family-books-manage .card { margin-bottom: 1rem; }
            .family-books-manage textarea { min-height: 7rem; }
            .family-books-manage-workspace {
                display: grid;
                grid-template-columns: minmax(0, 1.35fr) minmax(320px, 0.85fr);
                gap: 1rem;
                align-items: start;
                margin-bottom: 1rem;
            }
            .family-books-manage-workspace-start { display: block; }
            .family-books-manage-workspace-start .family-books-main-column { margin-bottom: 1rem; }
            .family-books-manage-workspace-start .family-books-side-column {
                display: grid;
                grid-template-columns: minmax(0, 1.35fr) minmax(280px, 0.75fr);
                gap: 1rem;
                align-items: start;
            }
            .family-books-manage-workspace-start .family-books-create-card { grid-row: span 2; }
            .family-books-main-column-full { grid-column: 1 / -1; }
            .family-books-side-column { min-width: 0; }
            .family-books-existing-card .list-group-item { padding: 0.9rem 1rem; }
            .family-books-book-actions { display: inline-flex; gap: 0.35rem; }
            .family-books-selected-book-summary .card-body {
                display: flex;
                flex-wrap: wrap;
                justify-content: space-between;
                gap: 1rem;
                align-items: center;
            }
            .family-books-selected-book-summary h3 { margin: 0.1rem 0 0.35rem; font-size: 1.35rem; }
            .family-books-selected-book-actions { display: flex; flex-wrap: wrap; gap: 0.4rem; }
            .family-books-upload-help { font-size: 0.95rem; }
            .family-books-create-card .card-body { padding: 1.25rem; }
            .family-books-create-grid { grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); }
            .family-books-photo-help-card .card-body,
            .family-books-editing-notes .card-body { font-size: 0.95rem; }
            .family-books-settings-card,
            .family-books-advanced-maintenance { margin-top: 1rem; }
            .family-books-settings-grid {
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
                gap: 1rem;
            }
            .family-books-settings-wide { grid-column: 1 / -1; }
            .family-books-settings-checks {
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
                gap: 0.5rem 1rem;
                margin-bottom: 1rem;
            }
            .family-books-maintenance-panel {
                border: 1px solid #e2e2e2;
                border-radius: 0.5rem;
                background: #fff;
                padding: 0.75rem 1rem;
                margin-bottom: 0.75rem;
            }
            .family-books-maintenance-panel > summary { cursor: pointer; }
            .family-books-maintenance-alerts,
            .family-books-research-grid {
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
                gap: 0.75rem;
            }
            .family-books-admin-actions .btn-outline-primary,
            .family-books-admin-actions .btn-outline-secondary {
                background: #fff;
                border-color: #a7c4cc;
                color: #164f5d;
                opacity: 1;
            }
            .family-books-admin-actions .btn-outline-primary:hover,
            .family-books-admin-actions .btn-outline-secondary:hover {
                background: #edf7f9;
                color: #0f3e49;
            }
            .family-books-chapter-editor textarea { min-height: 28rem; font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; font-size: 0.92rem; }
            .family-books-editor-panel { border: 1px solid #cfe2ff; border-radius: 0.5rem; background: #f7fbff; padding: 0.75rem; margin-bottom: 0.75rem; }
            .family-books-editor-panel h4 { font-size: 1rem; margin: 0 0 0.5rem; }
            .family-books-editor-tools { display: flex; flex-wrap: wrap; gap: 0.35rem; margin: 0.35rem 0 0.6rem; }
            .family-books-editor-tools .btn { margin-bottom: 0.15rem; }
            .family-books-editor-insert-row { display: grid; grid-template-columns: minmax(180px, 1fr) minmax(140px, 190px) auto auto; gap: 0.35rem; max-width: 980px; margin-top: 0.35rem; }
            .family-books-person-picker { border: 1px solid #d0d7de; border-radius: 0.5rem; background: #fff; padding: 0.75rem; margin: 0.5rem 0; max-width: 720px; }
            .family-books-person-results { max-height: 18rem; overflow: auto; border: 1px solid #e5e7eb; border-radius: 0.375rem; margin-top: 0.4rem; }
            .family-books-person-result { display: block; width: 100%; text-align: left; padding: 0.45rem 0.6rem; border: 0; border-bottom: 1px solid #f1f3f5; background: #fff; }
            .family-books-person-result:hover, .family-books-person-result:focus { background: #f0f6ff; }
            .family-books-person-result .xref { color: #6c757d; font-size: 0.85rem; margin-left: 0.35rem; }
            .family-books-search-panel { border: 1px solid #dfe7f3; border-radius: 0.5rem; background: #fbfdff; padding: 1rem; margin: 1rem 0; }
            .family-books-search-form { display: flex; gap: 0.5rem; flex-wrap: wrap; align-items: center; }
            .family-books-search-form input[type=search] { min-width: min(100%, 320px); flex: 1 1 320px; }
            .family-books-search-results .list-group-item p { margin-bottom: 0; color: #555; }
            .family-books-search-results mark { padding: 0 0.12rem; border-radius: 0.15rem; background: #fff3cd; }
            .family-books-search-meta { display: block; color: #6c757d; font-size: 0.85rem; margin-bottom: 0.2rem; }
            .family-books-reading-meta { display: inline-flex; flex-wrap: wrap; gap: 0.35rem; align-items: center; color: #6c757d; font-size: 0.88rem; }
            .family-books-reading-pill { display: inline-block; border: 1px solid #dfe7f3; border-radius: 999px; padding: 0.12rem 0.5rem; background: #fbfdff; color: #495057; font-size: 0.82rem; }
            .family-books-mentions-list { display: flex; flex-wrap: wrap; gap: 0.35rem; }
            .family-books-mentioned-person { display: inline-flex; align-items: center; gap: 0.25rem; border: 1px solid #d5e3f7; border-radius: 999px; padding: 0.25rem 0.55rem; background: #f7fbff; text-decoration: none; }
            .family-books-mentioned-person small { color: #6c757d; }
            .family-books-visual-editor { min-height: 34rem; border: 1px solid #ced4da; border-radius: 0.375rem; padding: 1rem; background: #fff; line-height: 1.6; overflow: auto; }
            .family-books-visual-editor:focus { outline: 0; border-color: #86b7fe; box-shadow: 0 0 0 0.25rem rgba(13,110,253,.25); }
            .family-books-visual-editor figure { margin: 1rem 0; padding: 0.5rem; border: 1px dashed #bbb; background: #fafafa; text-align: center; }
            .family-books-visual-editor img { max-width: 100%; height: auto; }
            .family-books-source-editor.d-none, .family-books-visual-editor.d-none { display: none !important; }
            .family-books-image-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(135px, 1fr)); gap: 0.75rem; }
            .family-books-image-card { border: 1px solid #ddd; border-radius: 0.35rem; padding: 0.5rem; background: #fff; }
            .family-books-image-card img { width: 100%; height: 90px; object-fit: cover; border: 1px solid #eee; background: #f8f8f8; }
            .family-books-image-card .small { word-break: break-word; }
            .family-books-chapter-list .list-group-item { display: flex; justify-content: space-between; gap: 0.75rem; align-items: center; }
            .family-books-chapter-list .chapter-title { min-width: 0; }
            .family-books-manage .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 1rem; }
            .family-books-draft-badge { display: inline-block; margin-left: 0.35rem; padding: 0.1rem 0.45rem; border-radius: 999px; background: #fff3cd; border: 1px solid #ffe69c; color: #735300; font-size: 0.78rem; }
            .family-books-status-badge { display: inline-block; margin: 0.2rem 0.25rem 0 0; padding: 0.12rem 0.5rem; border-radius: 999px; background: #eef6ff; border: 1px solid #cfe2ff; color: #244c77; font-size: 0.78rem; font-weight: 600; }
            .family-books-status-badge.status-ready { background: #e8f5e9; border-color: #c8e6c9; color: #1b5e20; }
            .family-books-status-badge.status-needs-source, .family-books-status-badge.status-image-missing { background: #fff3cd; border-color: #ffe69c; color: #6b5200; }
            .family-books-status-badge.status-needs-review, .family-books-status-badge.status-draft { background: #f1f3f5; border-color: #dee2e6; color: #495057; }
            .family-books-research-note-excerpt { color: #6c757d; font-size: 0.85rem; margin-top: 0.15rem; }
            .family-books-research-card textarea { min-height: 6rem; }
            .family-books-research-dashboard .progress { height: 0.65rem; }
            .family-books-research-dashboard .family-books-status-badge { margin-bottom: 0.35rem; }
            .family-books-research-dashboard-list { max-height: 22rem; overflow: auto; }
            .family-books-research-metric { border: 1px solid #e2e2e2; border-radius: 0.5rem; background: #fff; padding: 0.75rem; height: 100%; }
            .family-books-research-metric strong { display: block; font-size: 1.45rem; line-height: 1.1; }
            .family-books-book-research-summary { border: 1px solid #dfe7f3; border-radius: 0.5rem; background: #fbfdff; padding: 0.75rem; margin-bottom: 0.75rem; }
            .family-books-book-research-summary .progress { height: 0.55rem; }
            .family-books-health-summary { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 0.5rem; margin-bottom: 1rem; }
            .family-books-health-count { border: 1px solid #e2e2e2; border-radius: 0.5rem; background: #fff; padding: 0.75rem; }
            .family-books-health-count strong { display: block; font-size: 1.6rem; }
            .family-books-health-list { max-height: 18rem; overflow: auto; font-size: 0.92rem; }
            .family-books-print-page { max-width: 980px; margin: 0 auto; background: #fff; }
            .family-books-print-actions { display: flex; gap: 0.5rem; flex-wrap: wrap; margin: 0 0 1rem; }
            .family-books-print-cover { border-bottom: 2px solid #e5e5e5; margin-bottom: 2rem; padding: 2rem 0; text-align: center; }
            .family-books-print-cover h1 { font-size: 2.4rem; font-weight: 700; margin-bottom: 0.5rem; }
            .family-books-print-cover .subtitle { font-size: 1.25rem; color: #555; margin-bottom: 1rem; }
            .family-books-print-cover-image { max-width: 420px; max-height: 360px; object-fit: contain; margin: 1rem auto; display: block; border: 1px solid #ddd; padding: 0.35rem; background: #fff; }
            .family-books-print-toc { margin: 1.5rem 0 2rem; }
            .family-books-print-toc ol { columns: 2 18rem; padding-left: 1.5rem; }
            .family-books-print-chapter { margin: 2rem 0; padding-top: 1rem; border-top: 1px solid #e6e6e6; }
            .family-books-print-chapter h2 { font-size: 1.65rem; margin-bottom: 1rem; }
            .family-books-print-meta { color: #666; }
            @media (max-width: 991.98px) {
                .family-books-manage-workspace,
                .family-books-manage-workspace-start .family-books-side-column { display: block; }
            }
            @media (max-width: 767.98px) {
                .family-books-book-hero { min-height: 300px; }
                .family-books-book-hero-overlay { padding: 1.25rem; }
                .family-books-book-hero-content h2 { font-size: 1.9rem; }
                .family-books-cover-layout { display: block; }
                .family-books-toc { position: static; }
            }
            @media print {
                .family-books-toc, .family-books-nav, .family-books-admin-actions, .family-books-print-actions, .wt-header-wrapper, .wt-footer, .wt-page-title, .family-books-book-hero { display: none !important; }
                .family-books-index, .family-books-page, .family-books-cover-page, .family-books-print-page { max-width: none; }
                .family-books-chapter { font-size: 12pt; }
                .family-books-print-cover { page-break-after: always; }
                .family-books-print-chapter { page-break-before: always; border-top: 0; }
                .family-books-print-chapter:first-of-type { page-break-before: auto; }
                .family-books-print-page a { color: inherit; text-decoration: none; }
                .family-books-print-page img { max-width: 100% !important; height: auto !important; }
            }
        </style>';
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $tree = $request->getAttribute('tree');
        assert($tree instanceof Tree);

        $query = $request->getQueryParams();
        $book_slug = $this->cleanSlug((string) ($query['book'] ?? ''));
        $chapter_slug = $this->cleanSlug((string) ($query['chapter'] ?? ''));
        $base_url = route($this->bookRouteName(), ['tree' => $tree->name()]);

        if ((string) ($query['asset'] ?? '') === 'image') {
            return $this->bookImageResponse($request, $tree);
        }

        $can_manage = Auth::isManager($tree);
        $settings = $this->loadSettings();
        $search_query = $this->cleanSearchTerm((string) ($query['search'] ?? ''));
        if (!$can_manage && !($settings['public_search'] ?? true)) {
            $search_query = '';
        }

        $posted_action = '';
        if (strtoupper($request->getMethod()) === 'POST') {
            $parsed_body = $request->getParsedBody();
            if (is_array($parsed_body)) {
                $posted_action = (string) ($parsed_body['action'] ?? '');
            }
        }

        $manager_actions = ['update-book', 'create-book', 'update-chapter', 'restore-chapter', 'update-chapter-note', 'create-chapter', 'move-chapter', 'delete-chapter', 'upload-image', 'update-settings', 'rebuild-maintenance'];
        if ((string) ($query['manage'] ?? '') !== '' || in_array($posted_action, $manager_actions, true)) {
            return $this->handleManage($request, $tree, $base_url);
        }

        $books = $this->prepareBooksForDisplay($this->visibleBooks($this->loadBooks(), $can_manage, $settings), $base_url, $can_manage);

        if ($book_slug === '') {
            return $this->bookViewResponse($this->name() . '::books', [
                'title'      => I18N::translate('Family books'),
                'books'          => $books,
                'base_url'       => $base_url,
                'can_manage'     => $can_manage,
                'manage_url'     => $this->urlWithQuery($base_url, ['manage' => '1']),
                'create_url'     => $this->urlWithQuery($base_url, ['manage' => '1']) . '#family-books-create-book',
                'settings_url'   => null,
                'search_query'   => $search_query,
                'search_results' => $search_query !== '' ? $this->searchBooks($books, $base_url, $search_query, null) : [],
                'settings'       => $settings,
                'search_enabled' => $can_manage || ($settings['public_search'] ?? true),
            ], $tree);
        }

        $book = $this->findBook($books, $book_slug);

        if ($book === null) {
            return $this->bookViewResponse($this->name() . '::books', [
                'title'    => I18N::translate('Book not found'),
                'books'          => $books,
                'base_url'       => $base_url,
                'can_manage'     => $can_manage,
                'manage_url'     => $can_manage ? $this->urlWithQuery($base_url, ['manage' => '1']) : null,
                'create_url'     => $can_manage ? $this->urlWithQuery($base_url, ['manage' => '1']) . '#family-books-create-book' : null,
                'settings_url'   => null,
                'message'        => I18N::translate('The selected book could not be found.'),
                'search_query'   => $search_query,
                'search_results' => [],
                'settings'       => $settings,
                'search_enabled' => $can_manage || ($settings['public_search'] ?? true),
            ], $tree);
        }

        $chapters = $this->visibleChapters($book_slug, is_array($book['chapters'] ?? null) ? $book['chapters'] : [], $can_manage);
        $print_enabled = (bool) ($settings['allow_print_export'] ?? true);
        $print_url = $print_enabled ? $this->urlWithQuery($base_url, ['book' => $book_slug, 'print' => '1']) : '';

        if ((string) ($query['print'] ?? '') !== '') {
            if (!$print_enabled) {
                return $this->bookViewResponse($this->name() . '::cover', [
                    'title'           => (string) ($book['title'] ?? I18N::translate('Family book')),
                    'book'            => $book,
                    'chapters'        => $chapters,
                    'base_url'        => $base_url,
                    'can_manage'      => $can_manage,
                    'manage_url'      => $can_manage ? $this->urlWithQuery($base_url, ['manage' => '1']) : null,
                    'manage_book_url' => $can_manage ? $this->urlWithQuery($base_url, ['manage' => '1', 'edit' => $book_slug]) : null,
                    'print_url'       => '',
                    'message'         => I18N::translate('Print/export view is currently disabled.'),
                    'people_mentions' => $this->bookPeopleMentioned($book, $tree),
                    'book_search_query' => $search_query,
                    'book_search_results' => [],
                    'settings'        => $settings,
                    'search_enabled'  => $can_manage || ($settings['public_search'] ?? true),
                ], $tree);
            }
            return $this->bookViewResponse($this->name() . '::print', [
                'title'          => (string) ($book['title'] ?? I18N::translate('Family book')) . ' - ' . I18N::translate('Print view'),
                'book'           => $book,
                'chapters'       => $chapters,
                'print_chapters' => $this->printBookChapters($book_slug, $chapters, $tree),
                'base_url'       => $base_url,
                'book_home_url'  => $this->bookUrl($base_url, $book_slug),
                'cover_image_url'=> (string) ($book['cover_image_url'] ?? ''),
                'generated_date' => date('j F Y'),
            ], $tree);
        }

        if ($chapter_slug === '') {
            return $this->bookViewResponse($this->name() . '::cover', [
                'title'           => (string) ($book['title'] ?? I18N::translate('Family book')),
                'book'            => $book,
                'chapters'            => $chapters,
                'base_url'            => $base_url,
                'can_manage'          => $can_manage,
                'manage_url'          => $this->urlWithQuery($base_url, ['manage' => '1']),
                'manage_book_url'     => $this->urlWithQuery($base_url, ['manage' => '1', 'edit' => $book_slug]),
                'print_url'           => $print_url,
                'people_mentions'     => $this->bookPeopleMentioned($book, $tree),
                'book_search_query'   => $search_query,
                'book_search_results' => $search_query !== '' ? $this->searchBooks([$book], $base_url, $search_query, $book_slug) : [],
                'settings'            => $settings,
                'search_enabled'      => $can_manage || ($settings['public_search'] ?? true),
            ], $tree);
        }

        $chapter = $this->findChapter($chapters, $chapter_slug);
        $chapter_index = $this->chapterIndex($chapters, $chapter_slug);

        if ($chapter === null) {
            return $this->bookViewResponse($this->name() . '::chapter', [
                'title'         => (string) ($book['title'] ?? I18N::translate('Family book')),
                'book'          => $book,
                'chapters'      => $chapters,
                'chapter'       => ['slug' => '', 'title' => I18N::translate('Chapter not found')],
                'chapter_index' => null,
                'chapter_count' => count($chapters),
                'content'       => '<p>' . htmlspecialchars(I18N::translate('The selected chapter could not be found.'), ENT_QUOTES, 'UTF-8') . '</p>',
                'base_url'      => $base_url,
                'current_url'   => $this->bookUrl($base_url, $book_slug, $chapter_slug),
                'previous_url'  => null,
                'previous_text' => null,
                'next_url'      => null,
                'next_text'       => null,
                'can_manage'        => $can_manage,
                'manage_book_url'   => $this->urlWithQuery($base_url, ['manage' => '1', 'edit' => $book_slug]),
                'manage_chapter_url' => null,
                'print_url'          => $print_url,
            ], $tree);
        }

        $content = $this->loadChapterHtml($book_slug, $chapter_slug, $tree);
        [$previous, $next] = $this->previousAndNext($chapters, $chapter_slug);

        return $this->bookViewResponse($this->name() . '::chapter', [
            'title'         => (string) ($book['title'] ?? I18N::translate('Family book')) . ' - ' . (string) ($chapter['title'] ?? ''),
            'book'          => $book,
            'chapters'      => $chapters,
            'chapter'       => $chapter,
            'chapter_index' => $chapter_index,
            'chapter_count' => count($chapters),
            'content'       => $content,
            'base_url'      => $base_url,
            'current_url'   => $this->bookUrl($base_url, $book_slug, $chapter_slug),
            'previous_url'  => $previous ? $this->bookUrl($base_url, $book_slug, (string) $previous['slug']) : null,
            'previous_text' => $previous['title'] ?? null,
            'next_url'        => $next ? $this->bookUrl($base_url, $book_slug, (string) $next['slug']) : null,
            'next_text'       => $next['title'] ?? null,
            'can_manage'        => $can_manage,
            'manage_book_url'   => $this->urlWithQuery($base_url, ['manage' => '1', 'edit' => $book_slug]),
            'manage_chapter_url' => $this->urlWithQuery($base_url, ['manage' => '1', 'edit' => $book_slug, 'chapter' => $chapter_slug]),
            'print_url'          => $print_url,
        ], $tree);
    }

    /**
     * Render a view using the normal webtrees layout.
     *
     * webtrees 2.1 layouts expect a $tree variable to exist. If it is not
     * supplied, the page can fail with "Undefined variable $tree".
     *
     * @param array<string,mixed> $data
     */
    private function bookViewResponse(string $view, array $data, Tree $tree): ResponseInterface
    {
        $data['tree'] = $tree;

        return $this->viewResponse($view, $data);
    }

    private function bookImageResponse(ServerRequestInterface $request, Tree $tree): ResponseInterface
    {
        $query = $request->getQueryParams();
        $path = $this->cleanBookDataImagePath((string) ($query['file'] ?? ''));

        if ($path === null || !$this->canServeBookImage($path, $tree)) {
            return response('Image not found')->withStatus(404);
        }

        $file = realpath($this->booksPath($path));
        $base = realpath($this->booksPath());

        if ($file === false || $base === false || strpos($file, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) {
            return response('Image not found')->withStatus(404);
        }

        $body = (string) file_get_contents($file);

        return response($body)
            ->withHeader('Content-Type', $this->imageContentType($file))
            ->withHeader('Content-Length', (string) filesize($file))
            ->withHeader('Cache-Control', 'private, max-age=3600');
    }

    private function bookDataImageUrl(string $base_url, string $path): ?string
    {
        $path = $this->cleanBookDataImagePath($path);
        if ($path === null || !is_file($this->booksPath($path))) {
            return null;
        }

        return $this->urlWithQuery($base_url, ['asset' => 'image', 'file' => $path]);
    }

    private function cleanBookDataImagePath(string $path): ?string
    {
        $path = trim(str_replace('\\', '/', html_entity_decode($path, ENT_QUOTES, 'UTF-8')));
        $path = ltrim(urldecode($path), '/');

        if ($path === '' || str_contains($path, '..') || preg_match('/^[a-zA-Z0-9._\-\/ %()]+$/', $path) !== 1) {
            return null;
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
            return null;
        }

        return $path;
    }

    private function canServeBookImage(string $path, Tree $tree): bool
    {
        if (Auth::isManager($tree)) {
            return true;
        }

        if (preg_match('/^([a-zA-Z0-9._-]+)\/images\//', $path, $matches) === 1) {
            $book = $this->findBook($this->loadBooks(), $matches[1]);

            return is_array($book) && $this->isBookPublished($book);
        }

        if (str_starts_with($path, 'shared-images/')) {
            return $this->sharedImageReferencedByPublishedBook($path);
        }

        return false;
    }

    private function sharedImageReferencedByPublishedBook(string $path): bool
    {
        foreach ($this->visibleBooks($this->loadBooks(), false, $this->loadSettings()) as $book) {
            foreach (['cover_image', 'hero_image'] as $field) {
                if (trim((string) ($book[$field] ?? '')) === $path) {
                    return true;
                }
            }

            $book_slug = $this->cleanSlug((string) ($book['slug'] ?? ''));
            if ($book_slug === '') {
                continue;
            }

            if (!preg_match('/^shared-images\/(pics|page_images)\/(.+)$/', $path, $matches)) {
                continue;
            }

            $legacy_ref = '/' . $matches[1] . '/' . $matches[2];
            foreach (($book['chapters'] ?? []) as $chapter) {
                $chapter_slug = $this->cleanSlug((string) ($chapter['slug'] ?? ''));
                $file = $chapter_slug !== '' ? $this->chapterFilePath($book_slug, $chapter_slug) : null;
                if ($file !== null && is_file($file) && str_contains((string) file_get_contents($file), $legacy_ref)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function imageContentType(string $file): string
    {
        return match (strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            default => 'application/octet-stream',
        };
    }

    private function handleManage(ServerRequestInterface $request, Tree $tree, string $base_url): ResponseInterface
    {
        if (!Auth::isManager($tree)) {
            $settings = $this->loadSettings();
            $books = $this->prepareBooksForDisplay($this->visibleBooks($this->loadBooks(), false, $settings), $base_url);

            return $this->bookViewResponse($this->name() . '::books', [
                'title'      => I18N::translate('Family books'),
                'books'      => $books,
                'base_url'   => $base_url,
                'message'    => I18N::translate('You need manager access to manage family books.'),
                'can_manage' => false,
                'manage_url' => null,
                'create_url' => null,
                'settings_url' => null,
                'search_query' => '',
                'search_results' => [],
                'settings' => $this->loadSettings(),
                'search_enabled' => false,
            ], $tree);
        }

        $query = $request->getQueryParams();
        $settings = $this->loadSettings();
        $chapter_notes = $this->loadChapterNotes();
        $chapter_status_options = $this->chapterStatusOptions();
        $messages = [];
        $errors = [];

        $body = [];
        $posted_action = '';

        if (strtoupper($request->getMethod()) === 'POST') {
            $parsed_body = $request->getParsedBody();
            if (is_array($parsed_body)) {
                $body = $parsed_body;
            }
            $posted_action = (string) ($body['action'] ?? '');

            try {
                [$messages, $errors] = $this->saveManageAction($body, $request);
            } catch (\Throwable $ex) {
                $errors[] = 'The save action failed: ' . $ex->getMessage();
            }

            // After a successful chapter save, stay on the chapter editor so
            // the editor remains where they were working. Earlier versions returned
            // to the book manager to avoid timeouts, but the editor now has size
            // limits and pasted-image protection.
            if ($errors === [] && $posted_action === 'update-settings') {
                $settings = $this->loadSettings();
                $query['manage'] = '1';
                $query['settings'] = '1';
            }

            if ($errors === [] && $posted_action === 'create-book') {
                $created_slug = $this->cleanSlug((string) ($body['new_slug'] ?? ''));
                if ($created_slug === '') {
                    $created_slug = $this->slugFromTitle((string) ($body['new_title'] ?? ''));
                }
                $query['manage'] = '1';
                $query['edit'] = $created_slug;
            }

            if ($errors === [] && in_array($posted_action, ['update-chapter', 'restore-chapter', 'update-chapter-note'], true)) {
                $query['manage'] = '1';
                $query['edit'] = $this->cleanSlug((string) ($body['book_slug'] ?? ''));
                $query['chapter'] = $this->cleanSlug((string) ($body['chapter_slug'] ?? ''));
            }

            // Chapter list actions should return to the selected book's chapter list.
            if ($errors === [] && in_array($posted_action, ['create-chapter', 'move-chapter', 'delete-chapter'], true)) {
                $query['manage'] = '1';
                $query['edit'] = $this->cleanSlug((string) ($body['book_slug'] ?? ''));
                unset($query['chapter'], $query['backup']);
            }

            // Keep image uploads on the selected book's management page even if the
            // browser, theme, or server strips the query string from the form post.
            if ($posted_action === 'upload-image') {
                $query['manage'] = '1';
                $query['edit'] = $this->cleanSlug((string) ($body['book_slug'] ?? ''));
                unset($query['chapter']);
            }
        }

        $books = $this->loadBooks();
        $prepared_books = $this->prepareBooksForDisplay($books, $base_url, true);

        foreach ($prepared_books as $index => $book) {
            $slug = (string) ($book['slug'] ?? '');
            $prepared_books[$index]['edit_url'] = $this->urlWithQuery($base_url, ['manage' => '1', 'edit' => $slug]);
            $prepared_books[$index]['folder_path'] = 'data/family-books/' . $slug;
            $prepared_books[$index]['published'] = $this->isBookPublished($book);

            $chapters = is_array($prepared_books[$index]['chapters'] ?? null) ? $prepared_books[$index]['chapters'] : [];
            foreach ($chapters as $chapter_index => $chapter) {
                $chapter_slug = (string) ($chapter['slug'] ?? '');
                $chapters[$chapter_index]['edit_url'] = $this->urlWithQuery($base_url, ['manage' => '1', 'edit' => $slug, 'chapter' => $chapter_slug]);
                $chapters[$chapter_index]['file_path'] = 'data/family-books/' . $slug . '/' . $chapter_slug . '.html';
                $note = $this->chapterNoteFor($chapter_notes, $slug, $chapter_slug);
                $chapters[$chapter_index]['research_status'] = (string) ($note['status'] ?? '');
                $chapters[$chapter_index]['research_status_label'] = $this->chapterStatusLabel((string) ($note['status'] ?? ''));
                $chapters[$chapter_index]['research_note_excerpt'] = $this->truncateText(trim(preg_replace('/\s+/', ' ', (string) ($note['note'] ?? '')) ?? ''), 140);
            }
            $prepared_books[$index]['chapters'] = $chapters;
        }

        $research_dashboard = $this->researchDashboard($prepared_books, $chapter_notes);

        foreach ($prepared_books as $index => $book) {
            $slug = (string) ($book['slug'] ?? '');
            if ($slug !== '' && isset($research_dashboard['books'][$slug]) && is_array($research_dashboard['books'][$slug])) {
                $prepared_books[$index]['research_summary'] = $research_dashboard['books'][$slug];
            }
        }

        $edit_slug = $this->cleanSlug((string) ($query['edit'] ?? ''));
        $edit_chapter_slug = $this->cleanSlug((string) ($query['chapter'] ?? ''));
        $edit_book = $edit_slug !== '' ? $this->findBook($prepared_books, $edit_slug) : null;
        $edit_chapter = null;
        $edit_chapter_content = '';
        $edit_chapter_file = '';
        $edit_chapter_writable = false;
        $edit_chapter_backups = [];
        $selected_backup = null;
        $edit_chapter_note = $this->defaultChapterNote();
        $edit_book_images = $edit_book !== null ? $this->bookImages($edit_slug, $base_url) : [];

        if ($edit_book !== null && $edit_chapter_slug !== '') {
            $edit_chapter = $this->findChapter(is_array($edit_book['chapters'] ?? null) ? $edit_book['chapters'] : [], $edit_chapter_slug);
            if ($edit_chapter !== null) {
                $edit_chapter_content = $this->chapterHtmlForEditor($edit_slug, $this->loadRawChapterHtml($edit_slug, $edit_chapter_slug), $tree);
                $edit_chapter_file = $this->booksPath($edit_slug . '/' . $edit_chapter_slug . '.html');
                $edit_chapter_writable = $this->isChapterFileWritable($edit_slug, $edit_chapter_slug);
                $edit_chapter_backups = $this->chapterBackups($edit_slug, $edit_chapter_slug);
                $edit_chapter_note = $this->chapterNoteFor($chapter_notes, $edit_slug, $edit_chapter_slug);
                $selected_backup_id = preg_replace('/[^0-9A-Za-z._-]/', '', (string) ($query['backup'] ?? '')) ?? '';
                $selected_backup = $selected_backup_id !== '' ? $this->chapterBackupForId($edit_slug, $edit_chapter_slug, $selected_backup_id) : null;
            }
        }

        $books_writable = is_writable($this->booksPath()) && is_writable($this->booksFilePath());
        $health_report = $this->healthCheck($books);
        $stable_release_summary = $this->stableReleaseSummary($books, $health_report, $books_writable);

        return $this->bookViewResponse($this->name() . '::manage', [
            'title'       => I18N::translate('Manage family books'),
            'books'       => $prepared_books,
            'edit_book'   => $edit_book,
            'edit_chapter' => $edit_chapter,
            'edit_chapter_content' => $edit_chapter_content,
            'edit_chapter_file' => $edit_chapter_file,
            'edit_chapter_writable' => $edit_chapter_writable,
            'edit_chapter_backups' => $edit_chapter_backups,
            'selected_backup' => $selected_backup,
            'edit_chapter_note' => $edit_chapter_note,
            'chapter_status_options' => $chapter_status_options,
            'chapter_type_options' => $this->chapterTypeOptions(),
            'chapter_source_options' => $this->chapterSourceOptions(),
            'chapter_notes_file' => $this->chapterNotesFilePath(),
            'research_dashboard' => $research_dashboard,
            'edit_book_images' => $edit_book_images,
            'person_index' => $edit_chapter !== null ? $this->personIndex($tree) : [],
            'family_index' => $edit_chapter !== null ? $this->familyIndex($tree) : [],
            'source_index' => $edit_chapter !== null ? $this->sourceIndex($tree) : [],
            'person_media_index' => $edit_chapter !== null ? $this->personMediaIndex() : [],
            'media_fact_index' => $edit_chapter !== null ? $this->mediaFactIndex() : [],
            'media_download_url_template' => $edit_chapter !== null ? $this->mediaDownloadUrl($tree, '__XREF__') : '',
            'settings'    => $settings,
            'health_report' => $health_report,
            'stable_release_summary' => $stable_release_summary,
            'settings_file' => $this->settingsFilePath(),
            'maintenance_report_file' => $this->maintenanceReportFilePath(),
            'base_url'    => $base_url,
            'manage_url'  => $this->urlWithQuery($base_url, ['manage' => '1']),
            'messages'    => $messages,
            'errors'      => $errors,
            'books_file'  => $this->booksFilePath(),
            'books_root'  => $this->booksPath() . DIRECTORY_SEPARATOR,
            'is_writable' => $books_writable,
        ], $tree);
    }

    /**
     * @param array<string,mixed> $body
     * @return array{0:array<int,string>,1:array<int,string>}
     */
    private function saveManageAction(array $body, ServerRequestInterface $request): array
    {
        $action = (string) ($body['action'] ?? '');
        $books = $this->loadBooks();
        $messages = [];
        $errors = [];

        if ($action === 'update-book') {
            $slug = $this->cleanSlug((string) ($body['slug'] ?? ''));
            $found = false;

            foreach ($books as $index => $book) {
                if (($book['slug'] ?? '') === $slug) {
                    $books[$index] = $this->bookWithUpdatedMetadata($book, $body);
                    $found = true;
                    break;
                }
            }

            if (!$found) {
                $errors[] = 'The selected book could not be found.';
            } elseif ($this->saveBooks($books)) {
                $messages[] = 'Book details saved.';
            } else {
                $errors[] = 'The book details could not be saved. Check file permissions on data/family-books/books.json.';
            }
        } elseif ($action === 'create-book') {
            [$book, $create_errors] = $this->bookFromCreateForm($body, $books);
            $errors = array_merge($errors, $create_errors);

            if ($errors === []) {
                $books[] = $book;
                $folder = $this->booksPath((string) $book['slug']);
                $chapter_file = $folder . '/01-introduction.html';

                if (!is_dir($folder) && !mkdir($folder, 0775, true)) {
                    $errors[] = 'The book folder could not be created. Check folder permissions.';
                } elseif (!is_file($chapter_file)) {
                    $starter = '<p>Start writing the introduction for this book here.</p>' . PHP_EOL . PHP_EOL . '<p>You can link people using shortcodes such as [[I1|Example person]].</p>' . PHP_EOL;
                    if (file_put_contents($chapter_file, $starter) === false) {
                        $errors[] = 'The starter chapter file could not be created. Check folder permissions.';
                    }
                }

                if ($errors === []) {
                    if ($this->saveBooks($books)) {
                        $messages[] = 'New book created with a starter Introduction chapter.';
                    } else {
                        $errors[] = 'The new book could not be added to books.json. Check file permissions.';
                    }
                }
            }
        } elseif ($action === 'update-chapter') {
            [$messages, $errors] = $this->saveChapterUpdate($body, $books);
        } elseif ($action === 'restore-chapter') {
            [$messages, $errors] = $this->restoreChapterBackup($body);
        } elseif ($action === 'update-chapter-note') {
            [$messages, $errors] = $this->saveChapterNoteAction($body);
        } elseif ($action === 'create-chapter') {
            [$messages, $errors] = $this->saveChapterCreate($body, $books);
        } elseif ($action === 'move-chapter') {
            [$messages, $errors] = $this->saveChapterMove($body, $books);
        } elseif ($action === 'delete-chapter') {
            [$messages, $errors] = $this->saveChapterDelete($body, $books);
        } elseif ($action === 'upload-image') {
            [$messages, $errors] = $this->saveImageUpload($body, $request);
        } elseif ($action === 'update-settings') {
            [$messages, $errors] = $this->saveSettingsAction($body);
        } elseif ($action === 'rebuild-maintenance') {
            [$messages, $errors] = $this->saveMaintenanceReport();
        }

        return [$messages, $errors];
    }

    /**
     * @param array<string,mixed> $body
     * @param array<int,array<string,mixed>> $books
     * @return array{0:array<int,string>,1:array<int,string>}
     */
    private function saveChapterUpdate(array $body, array $books): array
    {
        $book_slug = $this->cleanSlug((string) ($body['book_slug'] ?? ''));
        $chapter_slug = $this->cleanSlug((string) ($body['chapter_slug'] ?? ''));
        $title = $this->cleanText((string) ($body['chapter_title'] ?? ''));
        $chapter_type = $this->normaliseChapterType((string) ($body['chapter_type'] ?? 'narrative'));
        $chapter_source = $this->normaliseChapterSource((string) ($body['chapter_source'] ?? 'manual-html'));
        $raw_content = (string) ($body['chapter_content'] ?? '');
        $messages = [];
        $errors = [];

        if (strlen($raw_content) > 750000) {
            return [[], ['The chapter content was too large to save safely. This usually means an image was pasted into the editor instead of uploaded through Book images. Upload the image, then insert it from the image list.']];
        }

        if (preg_match('/src=["\']data:/i', $raw_content) === 1) {
            return [[], ['The chapter contains an embedded pasted image. Please upload images using Book images, then insert them into the chapter.']];
        }

        $raw_content = $this->normaliseChapterHtmlFromEditor($book_slug, $raw_content);
        $content = $this->cleanChapterHtml($raw_content);

        if ($book_slug === '' || $chapter_slug === '') {
            return [[], ['The selected chapter could not be identified.']];
        }

        if ($title === '') {
            $errors[] = 'Enter a chapter title.';
        }

        $book_index = $this->findBookIndex($books, $book_slug);
        if ($book_index === null) {
            $errors[] = 'The selected book could not be found.';
        }

        $chapter_index = null;
        if ($book_index !== null) {
            $chapters = is_array($books[$book_index]['chapters'] ?? null) ? $books[$book_index]['chapters'] : [];
            $chapter_index = $this->findChapterIndex($chapters, $chapter_slug);
            if ($chapter_index === null) {
                $errors[] = 'The selected chapter could not be found in books.json.';
            }
        }

        if ($errors !== []) {
            return [$messages, $errors];
        }

        $path = $this->chapterFilePath($book_slug, $chapter_slug);
        if ($path === null) {
            return [$messages, ['The chapter file path was not safe or could not be found.']];
        }

        if (is_file($path)) {
            $this->backupChapterFile($book_slug, $chapter_slug, $path);
            @copy($path, $path . '.bak');
        }

        if (file_put_contents($path, $content) === false) {
            $errors[] = 'The chapter content could not be saved. Check file permissions on the chapter HTML file.';
        }

        $books[$book_index]['chapters'][$chapter_index]['title'] = $title;
        $books[$book_index]['chapters'][$chapter_index]['type'] = $chapter_type;
        $books[$book_index]['chapters'][$chapter_index]['source'] = [
            'provider' => $chapter_source,
            'reference' => $chapter_slug . '.html',
        ];
        $books[$book_index]['chapters'][$chapter_index]['settings'] = is_array($books[$book_index]['chapters'][$chapter_index]['settings'] ?? null)
            ? $books[$book_index]['chapters'][$chapter_index]['settings']
            : [];
        $books[$book_index]['chapters'][$chapter_index]['output'] = [
            'format' => 'html',
            'path' => $chapter_slug . '.html',
            'generated_at' => $chapter_source === 'manual-html' ? null : date(DATE_ATOM),
        ];
        if (!$this->saveBooks($books)) {
            $errors[] = 'The chapter title could not be saved to books.json. Check file permissions.';
        }

        if ($errors === []) {
            [$note_messages, $note_errors] = $this->saveChapterNoteFromBody($body, false);
            $errors = array_merge($errors, $note_errors);
            if ($errors === []) {
                $messages[] = 'Chapter saved.';
                $messages = array_merge($messages, $note_messages);
            }
        }

        return [$messages, $errors];
    }


    private function chapterNotesFilePath(): string
    {
        return $this->booksPath('chapter-notes.json');
    }

    /**
     * @return array<string,string>
     */
    private function chapterStatusOptions(): array
    {
        return [
            'draft' => 'Draft',
            'needs-review' => 'Needs review',
            'needs-source' => 'Needs source',
            'image-missing' => 'Image missing',
            'ready' => 'Ready',
            'published' => 'Published',
        ];
    }

    private function chapterStatusLabel(string $status): string
    {
        $options = $this->chapterStatusOptions();

        return $options[$status] ?? '';
    }


    /**
     * @param array<int,array<string,mixed>> $books
     * @param array<string,array<string,string>> $chapter_notes
     * @return array<string,mixed>
     */
    private function researchDashboard(array $books, array $chapter_notes): array
    {
        $status_options = $this->chapterStatusOptions();
        $status_counts = array_fill_keys(array_keys($status_options), 0);
        $book_summaries = [];
        $needs_attention = [];
        $total_chapters = 0;
        $complete_chapters = 0;
        $noted_chapters = 0;
        $last_update_timestamp = 0;
        $last_update_label = '';

        foreach ($books as $book) {
            if (!is_array($book)) {
                continue;
            }

            $book_slug = (string) ($book['slug'] ?? '');
            if ($book_slug === '') {
                continue;
            }

            $book_counts = array_fill_keys(array_keys($status_options), 0);
            $book_total = 0;
            $book_complete = 0;
            $book_noted = 0;
            $chapters = is_array($book['chapters'] ?? null) ? $book['chapters'] : [];

            foreach ($chapters as $chapter_index => $chapter) {
                if (!is_array($chapter)) {
                    continue;
                }

                $chapter_slug = (string) ($chapter['slug'] ?? '');
                if ($chapter_slug === '') {
                    continue;
                }

                $note = $this->chapterNoteFor($chapter_notes, $book_slug, $chapter_slug);
                $status = (string) ($note['status'] ?? 'needs-review');
                if (!array_key_exists($status, $status_options)) {
                    $status = 'needs-review';
                }

                $status_counts[$status] = ((int) ($status_counts[$status] ?? 0)) + 1;
                $book_counts[$status] = ((int) ($book_counts[$status] ?? 0)) + 1;
                $total_chapters++;
                $book_total++;

                if (in_array($status, ['ready', 'published'], true)) {
                    $complete_chapters++;
                    $book_complete++;
                }

                $note_text = trim((string) ($note['note'] ?? ''));
                if ($note_text !== '') {
                    $noted_chapters++;
                    $book_noted++;
                }

                $updated = (string) ($note['updated'] ?? '');
                if ($updated !== '') {
                    $ts = strtotime($updated) ?: 0;
                    if ($ts > $last_update_timestamp) {
                        $last_update_timestamp = $ts;
                        $last_update_label = date('d M Y, g:i A', $ts);
                    }
                }

                if (in_array($status, ['draft', 'needs-review', 'needs-source', 'image-missing'], true)) {
                    $needs_attention[] = [
                        'book_slug' => $book_slug,
                        'book_title' => (string) ($book['title'] ?? $book_slug),
                        'chapter_slug' => $chapter_slug,
                        'chapter_title' => (string) ($chapter['title'] ?? $chapter_slug),
                        'chapter_number' => $chapter_index + 1,
                        'status' => $status,
                        'status_label' => $this->chapterStatusLabel($status),
                        'note_excerpt' => $this->truncateText(trim(preg_replace('/\s+/', ' ', $note_text) ?? ''), 180),
                        'edit_url' => (string) ($chapter['edit_url'] ?? ''),
                    ];
                }
            }

            $book_summaries[$book_slug] = [
                'book_slug' => $book_slug,
                'book_title' => (string) ($book['title'] ?? $book_slug),
                'total' => $book_total,
                'complete' => $book_complete,
                'noted' => $book_noted,
                'percent_complete' => $book_total > 0 ? (int) round(($book_complete / $book_total) * 100) : 0,
                'status_counts' => $book_counts,
            ];
        }

        usort($needs_attention, static function (array $a, array $b): int {
            $priority = ['needs-source' => 0, 'image-missing' => 1, 'needs-review' => 2, 'draft' => 3];
            $pa = $priority[(string) ($a['status'] ?? '')] ?? 9;
            $pb = $priority[(string) ($b['status'] ?? '')] ?? 9;
            if ($pa !== $pb) {
                return $pa <=> $pb;
            }
            return strcmp((string) ($a['book_title'] ?? ''), (string) ($b['book_title'] ?? ''))
                ?: ((int) ($a['chapter_number'] ?? 0) <=> (int) ($b['chapter_number'] ?? 0));
        });

        return [
            'total_chapters' => $total_chapters,
            'complete_chapters' => $complete_chapters,
            'noted_chapters' => $noted_chapters,
            'percent_complete' => $total_chapters > 0 ? (int) round(($complete_chapters / $total_chapters) * 100) : 0,
            'status_counts' => $status_counts,
            'books' => $book_summaries,
            'needs_attention' => $needs_attention,
            'last_update' => $last_update_label,
        ];
    }

    /**
     * @return array<string,string>
     */
    private function defaultChapterNote(): array
    {
        return [
            'status' => 'needs-review',
            'note' => '',
            'updated' => '',
        ];
    }

    private function chapterNoteKey(string $book_slug, string $chapter_slug): string
    {
        return $this->cleanSlug($book_slug) . '/' . $this->cleanSlug($chapter_slug);
    }

    /**
     * @return array<string,array<string,string>>
     */
    private function loadChapterNotes(): array
    {
        $file = $this->chapterNotesFilePath();
        if (!is_file($file)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data)) {
            return [];
        }

        $notes = is_array($data['chapters'] ?? null) ? $data['chapters'] : $data;
        $clean = [];
        foreach ($notes as $key => $note) {
            if (!is_string($key) || !is_array($note)) {
                continue;
            }

            $key = trim(str_replace('\\', '/', $key));
            if (preg_match('/^[a-z0-9-]+\/[a-z0-9-]+$/', $key) !== 1) {
                continue;
            }

            $status = (string) ($note['status'] ?? 'needs-review');
            if (!array_key_exists($status, $this->chapterStatusOptions())) {
                $status = 'needs-review';
            }

            $clean[$key] = [
                'status' => $status,
                'note' => $this->cleanPrivateNote((string) ($note['note'] ?? '')),
                'updated' => $this->cleanText((string) ($note['updated'] ?? '')),
            ];
        }

        return $clean;
    }

    /**
     * @param array<string,array<string,string>> $notes
     * @return array<string,string>
     */
    private function chapterNoteFor(array $notes, string $book_slug, string $chapter_slug): array
    {
        $key = $this->chapterNoteKey($book_slug, $chapter_slug);
        $note = $notes[$key] ?? [];
        $default = $this->defaultChapterNote();

        return array_merge($default, is_array($note) ? $note : []);
    }

    /**
     * @param array<string,array<string,string>> $notes
     */
    private function saveChapterNotes(array $notes): bool
    {
        ksort($notes);
        $file = $this->chapterNotesFilePath();
        $data = [
            'updated' => date('c'),
            'chapters' => $notes,
        ];

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return false;
        }

        if (is_file($file)) {
            @copy($file, $file . '.bak');
        }

        return file_put_contents($file, $json . PHP_EOL) !== false;
    }

    private function cleanPrivateNote(string $note): string
    {
        $note = strip_tags($note);
        $note = str_replace(["\r\n", "\r"], "\n", $note);
        $note = preg_replace("/\n{3,}/", "\n\n", $note) ?? $note;
        $note = preg_replace('/[ \t]+/', ' ', $note) ?? $note;
        $note = trim($note);

        return $this->truncateText($note, 12000);
    }

    /**
     * @return array{0:array<int,string>,1:array<int,string>}
     */
    private function saveChapterNoteAction(array $body): array
    {
        return $this->saveChapterNoteFromBody($body, true);
    }

    /**
     * @return array{0:array<int,string>,1:array<int,string>}
     */
    private function saveChapterNoteFromBody(array $body, bool $standalone): array
    {
        $book_slug = $this->cleanSlug((string) ($body['book_slug'] ?? ''));
        $chapter_slug = $this->cleanSlug((string) ($body['chapter_slug'] ?? ''));

        if ($book_slug === '' || $chapter_slug === '') {
            return [[], ['The chapter note could not be identified.']];
        }

        $book = $this->findBook($this->loadBooks(), $book_slug);
        if ($book === null) {
            return [[], ['The selected book could not be found for the chapter note.']];
        }

        $chapters = is_array($book['chapters'] ?? null) ? $book['chapters'] : [];
        if ($this->findChapterIndex($chapters, $chapter_slug) === null) {
            return [[], ['The selected chapter could not be found for the chapter note.']];
        }

        $status = (string) ($body['chapter_status'] ?? 'needs-review');
        if (!array_key_exists($status, $this->chapterStatusOptions())) {
            $status = 'needs-review';
        }

        $note = $this->cleanPrivateNote((string) ($body['chapter_private_note'] ?? ''));
        $notes = $this->loadChapterNotes();
        $key = $this->chapterNoteKey($book_slug, $chapter_slug);
        $notes[$key] = [
            'status' => $status,
            'note' => $note,
            'updated' => date('c'),
        ];

        if (!$this->saveChapterNotes($notes)) {
            return [[], ['The chapter note could not be saved. Check write permissions on data/family-books/chapter-notes.json.']];
        }

        return [$standalone ? ['Chapter research status saved.'] : ['Chapter research status saved.'], []];
    }

    private function backupRootPath(): string
    {
        return $this->booksPath('_chapter-backups');
    }

    private function chapterBackupFolder(string $book_slug, string $chapter_slug, bool $create = false): ?string
    {
        $book_slug = $this->cleanSlug($book_slug);
        $chapter_slug = $this->cleanSlug($chapter_slug);

        if ($book_slug === '' || $chapter_slug === '') {
            return null;
        }

        $root = $this->backupRootPath();
        if (!is_dir($root) && $create && !mkdir($root, 0775, true)) {
            return null;
        }

        $folder = $root . DIRECTORY_SEPARATOR . $book_slug . DIRECTORY_SEPARATOR . $chapter_slug;
        if (!is_dir($folder) && $create && !mkdir($folder, 0775, true)) {
            return null;
        }

        if (!is_dir($folder)) {
            return null;
        }

        return $folder;
    }

    private function backupChapterFile(string $book_slug, string $chapter_slug, string $current_path): ?string
    {
        if (!is_file($current_path)) {
            return null;
        }

        $folder = $this->chapterBackupFolder($book_slug, $chapter_slug, true);
        if ($folder === null) {
            return null;
        }

        $timestamp = date('Ymd-His');
        $base = $timestamp . '-' . $chapter_slug . '.html';
        $destination = $folder . DIRECTORY_SEPARATOR . $base;
        $counter = 2;
        while (is_file($destination)) {
            $base = $timestamp . '-' . $chapter_slug . '-' . $counter . '.html';
            $destination = $folder . DIRECTORY_SEPARATOR . $base;
            $counter++;
        }

        return @copy($current_path, $destination) ? $destination : null;
    }

    /**
     * @return array<int,array<string,string|int>>
     */
    private function chapterBackups(string $book_slug, string $chapter_slug): array
    {
        $folder = $this->chapterBackupFolder($book_slug, $chapter_slug, false);
        if ($folder === null) {
            return [];
        }

        $files = glob($folder . DIRECTORY_SEPARATOR . '*.html') ?: [];
        $backups = [];
        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }

            $id = basename($file);
            if (preg_match('/^[0-9]{8}-[0-9]{6}-[a-z0-9.-]+\.html$/i', $id) !== 1) {
                continue;
            }

            $mtime = filemtime($file) ?: 0;
            $backups[] = [
                'id' => $id,
                'path' => $file,
                'date' => $mtime > 0 ? date('d M Y, g:i A', $mtime) : $id,
                'timestamp' => $mtime,
                'size' => filesize($file) ?: 0,
            ];
        }

        usort($backups, static function (array $a, array $b): int {
            return ((int) ($b['timestamp'] ?? 0)) <=> ((int) ($a['timestamp'] ?? 0));
        });

        return $backups;
    }

    /**
     * @return array<string,string|int>|null
     */
    private function chapterBackupForId(string $book_slug, string $chapter_slug, string $backup_id): ?array
    {
        $backup_id = basename($backup_id);
        if (preg_match('/^[0-9]{8}-[0-9]{6}-[a-z0-9.-]+\.html$/i', $backup_id) !== 1) {
            return null;
        }

        foreach ($this->chapterBackups($book_slug, $chapter_slug) as $backup) {
            if ((string) ($backup['id'] ?? '') === $backup_id) {
                $content = (string) file_get_contents((string) $backup['path']);
                $backup['content'] = $content;
                $backup['plain_text'] = $this->plainTextForSearch($content);
                return $backup;
            }
        }

        return null;
    }

    /**
     * @param array<string,mixed> $body
     * @return array{0:array<int,string>,1:array<int,string>}
     */
    private function restoreChapterBackup(array $body): array
    {
        $book_slug = $this->cleanSlug((string) ($body['book_slug'] ?? ''));
        $chapter_slug = $this->cleanSlug((string) ($body['chapter_slug'] ?? ''));
        $backup_id = basename((string) ($body['restore_backup_id'] ?? $body['backup_id'] ?? ''));

        if ($book_slug === '' || $chapter_slug === '' || $backup_id === '') {
            return [[], ['The chapter backup could not be identified.']];
        }

        $current_path = $this->chapterFilePath($book_slug, $chapter_slug);
        if ($current_path === null || !is_file($current_path)) {
            return [[], ['The current chapter file could not be found.']];
        }

        $backup = $this->chapterBackupForId($book_slug, $chapter_slug, $backup_id);
        if ($backup === null || !is_file((string) ($backup['path'] ?? ''))) {
            return [[], ['The selected backup file could not be found.']];
        }

        $this->backupChapterFile($book_slug, $chapter_slug, $current_path);
        @copy($current_path, $current_path . '.bak');

        if (@copy((string) $backup['path'], $current_path)) {
            return [['Chapter restored from backup ' . $backup_id . '. A backup of the previous current version was created first.'], []];
        }

        return [[], ['The chapter could not be restored. Check file permissions on the chapter HTML file.']];
    }

    /**
     * @param array<string,mixed> $body
     * @param array<int,array<string,mixed>> $books
     * @return array{0:array<int,string>,1:array<int,string>}
     */
    private function saveChapterCreate(array $body, array $books): array
    {
        $book_slug = $this->cleanSlug((string) ($body['book_slug'] ?? ''));
        $title = $this->cleanText((string) ($body['new_chapter_title'] ?? ''));
        $slug = $this->cleanSlug((string) ($body['new_chapter_slug'] ?? ''));
        $chapter_type = $this->normaliseChapterType((string) ($body['new_chapter_type'] ?? 'narrative'));
        $chapter_source = $this->normaliseChapterSource((string) ($body['new_chapter_source'] ?? 'manual-html'));
        $messages = [];
        $errors = [];

        if ($book_slug === '') {
            $errors[] = 'The selected book could not be identified.';
        }

        if ($title === '') {
            $errors[] = 'Enter a title for the new chapter.';
        }

        if ($slug === '') {
            $slug = $this->slugFromTitle($title);
        }

        if ($slug === '') {
            $errors[] = 'Enter a valid chapter slug, using lowercase letters, numbers and hyphens only.';
        }

        $book_index = $this->findBookIndex($books, $book_slug);
        if ($book_index === null) {
            $errors[] = 'The selected book could not be found.';
        }

        if ($book_index !== null) {
            $chapters = is_array($books[$book_index]['chapters'] ?? null) ? $books[$book_index]['chapters'] : [];
            if ($this->findChapterIndex($chapters, $slug) !== null) {
                $errors[] = 'A chapter with that slug already exists in this book.';
            }
        }

        if ($errors !== []) {
            return [$messages, $errors];
        }

        $path = $this->chapterFilePath($book_slug, $slug, true);
        if ($path === null) {
            return [$messages, ['The chapter file path was not safe or the book folder could not be found.']];
        }

        if (is_file($path)) {
            return [$messages, ['A chapter HTML file with that slug already exists.']];
        }

        $position = (string) ($body['new_chapter_position'] ?? 'end');
        $insert_at_start = $position === 'start';
        $insert_after_slug = '';

        if (str_starts_with($position, 'after:')) {
            $insert_after_slug = $this->cleanSlug(substr($position, 6));
            if ($insert_after_slug === '') {
                $errors[] = 'The selected chapter position was not valid.';
            } elseif ($book_index !== null && $this->findChapterIndex($chapters, $insert_after_slug) === null) {
                $errors[] = 'The selected chapter position could not be found.';
            }
        } elseif (!in_array($position, ['end', 'start'], true)) {
            $errors[] = 'The selected chapter position was not valid.';
        }

        if ($errors !== []) {
            return [$messages, $errors];
        }

        $starter = '<p>Start writing this chapter here.</p>' . PHP_EOL . PHP_EOL . '<p>You can link people using shortcodes such as [[I1|Example person]].</p>' . PHP_EOL;
        if (file_put_contents($path, $starter) === false) {
            $errors[] = 'The new chapter file could not be created. Check folder permissions.';
        }

        if ($errors !== []) {
            return [$messages, $errors];
        }

        $new_chapter = [
            'slug' => $slug,
            'title' => $title,
            'type' => $chapter_type,
            'source' => [
                'provider' => $chapter_source,
                'reference' => $slug . '.html',
            ],
            'settings' => [],
            'output' => [
                'format' => 'html',
                'path' => $slug . '.html',
                'generated_at' => null,
            ],
        ];

        if ($insert_at_start) {
            array_splice($chapters, 0, 0, [$new_chapter]);
        } elseif ($insert_after_slug !== '') {
            $insert_after_index = $this->findChapterIndex($chapters, $insert_after_slug);
            if ($insert_after_index === null) {
                return [$messages, ['The selected chapter position could not be found.']];
            }
            array_splice($chapters, $insert_after_index + 1, 0, [$new_chapter]);
        } else {
            $chapters[] = $new_chapter;
        }

        $books[$book_index]['chapters'] = array_values($chapters);

        if (!$this->saveBooks($books)) {
            @unlink($path);
            $errors[] = 'The new chapter could not be added to books.json. Check file permissions.';
        }

        if ($errors === []) {
            $messages[] = 'New chapter created.';
        }

        return [$messages, $errors];
    }

    /**
     * @param array<string,mixed> $body
     * @param array<int,array<string,mixed>> $books
     * @return array{0:array<int,string>,1:array<int,string>}
     */
    private function saveChapterMove(array $body, array $books): array
    {
        $book_slug = $this->cleanSlug((string) ($body['book_slug'] ?? ''));
        $chapter_slug = $this->cleanSlug((string) ($body['chapter_slug'] ?? ''));
        $direction = (string) ($body['direction'] ?? '');

        if ($book_slug === '' || $chapter_slug === '') {
            return [[], ['The selected chapter could not be identified.']];
        }

        if (!in_array($direction, ['up', 'down'], true)) {
            return [[], ['The chapter move direction was not valid.']];
        }

        $book_index = $this->findBookIndex($books, $book_slug);
        if ($book_index === null) {
            return [[], ['The selected book could not be found.']];
        }

        $chapters = is_array($books[$book_index]['chapters'] ?? null) ? array_values($books[$book_index]['chapters']) : [];
        $chapter_index = $this->findChapterIndex($chapters, $chapter_slug);
        if ($chapter_index === null) {
            return [[], ['The selected chapter could not be found in books.json.']];
        }

        $target_index = $direction === 'up' ? $chapter_index - 1 : $chapter_index + 1;
        if ($target_index < 0 || $target_index >= count($chapters)) {
            return [[], ['The selected chapter is already in that position.']];
        }

        $moving_chapter = $chapters[$chapter_index];
        $chapters[$chapter_index] = $chapters[$target_index];
        $chapters[$target_index] = $moving_chapter;
        $books[$book_index]['chapters'] = array_values($chapters);

        if (!$this->saveBooks($books)) {
            return [[], ['The chapter order could not be saved. Check file permissions on data/family-books/books.json.']];
        }

        return [['Chapter order updated.'], []];
    }

    private function deletedChapterRootPath(): string
    {
        return $this->booksPath('_deleted-chapters');
    }

    /**
     * Delete a chapter from the book while preserving its HTML and metadata in
     * a recoverable archive. Images are not deleted because another chapter may
     * still use them.
     *
     * @param array<string,mixed> $body
     * @param array<int,array<string,mixed>> $books
     * @return array{0:array<int,string>,1:array<int,string>}
     */
    private function saveChapterDelete(array $body, array $books): array
    {
        $book_slug = $this->cleanSlug((string) ($body['book_slug'] ?? ''));
        $chapter_slug = $this->cleanSlug((string) ($body['chapter_slug'] ?? ''));
        $messages = [];
        $errors = [];

        if ($book_slug === '' || $chapter_slug === '') {
            return [[], ['The selected chapter could not be identified.']];
        }

        $book_index = $this->findBookIndex($books, $book_slug);
        if ($book_index === null) {
            return [[], ['The selected book could not be found.']];
        }

        $chapters = is_array($books[$book_index]['chapters'] ?? null) ? $books[$book_index]['chapters'] : [];
        $chapter_index = $this->findChapterIndex($chapters, $chapter_slug);
        if ($chapter_index === null) {
            return [[], ['The selected chapter could not be found in books.json.']];
        }

        if (count($chapters) <= 1) {
            return [[], ['A book must contain at least one chapter. Add another chapter before deleting this one.']];
        }

        $chapter = is_array($chapters[$chapter_index] ?? null) ? $chapters[$chapter_index] : [];
        $chapter_title = (string) ($chapter['title'] ?? $chapter_slug);
        $current_path = $this->chapterFilePath($book_slug, $chapter_slug);
        $timestamp = date('Ymd-His');
        $archive_folder = $this->deletedChapterRootPath() . DIRECTORY_SEPARATOR . $book_slug . DIRECTORY_SEPARATOR . $chapter_slug;

        if (!is_dir($archive_folder) && !mkdir($archive_folder, 0775, true)) {
            return [[], ['The deleted-chapter archive folder could not be created. Check folder permissions.']];
        }

        $archive_html = $archive_folder . DIRECTORY_SEPARATOR . $timestamp . '-' . $chapter_slug . '.html';
        $moved_current_file = false;

        if ($current_path !== null && is_file($current_path)) {
            // Also create a normal edit-history backup before moving the file.
            $this->backupChapterFile($book_slug, $chapter_slug, $current_path);

            if (!@rename($current_path, $archive_html)) {
                return [[], ['The chapter HTML file could not be moved to the deleted-chapter archive. Check file permissions.']];
            }
            $moved_current_file = true;
        }

        $notes = $this->loadChapterNotes();
        $note_key = $this->chapterNoteKey($book_slug, $chapter_slug);
        $archived_note = isset($notes[$note_key]) && is_array($notes[$note_key]) ? $notes[$note_key] : $this->defaultChapterNote();

        $metadata = [
            'deleted' => date('c'),
            'book_slug' => $book_slug,
            'book_title' => (string) ($books[$book_index]['title'] ?? $book_slug),
            'chapter_slug' => $chapter_slug,
            'chapter_title' => $chapter_title,
            'original_file' => 'data/family-books/' . $book_slug . '/' . $chapter_slug . '.html',
            'archived_html' => $moved_current_file ? basename($archive_html) : '',
            'research_note' => $archived_note,
        ];
        $metadata_json = json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $metadata_file = $archive_folder . DIRECTORY_SEPARATOR . $timestamp . '-' . $chapter_slug . '.json';
        $metadata_saved = $metadata_json !== false && file_put_contents($metadata_file, $metadata_json . PHP_EOL) !== false;

        array_splice($chapters, $chapter_index, 1);
        $books[$book_index]['chapters'] = array_values($chapters);

        if (!$this->saveBooks($books)) {
            if ($moved_current_file && $current_path !== null) {
                @rename($archive_html, $current_path);
            }
            @unlink($metadata_file);
            return [[], ['The chapter could not be removed from books.json. The chapter file was restored to its original location.']];
        }

        if (array_key_exists($note_key, $notes)) {
            unset($notes[$note_key]);
            if (!$this->saveChapterNotes($notes)) {
                $messages[] = 'The chapter was deleted, but its old private research note could not be removed from chapter-notes.json.';
            }
        }

        $old_bak = $current_path !== null ? $current_path . '.bak' : null;
        if ($old_bak !== null && is_file($old_bak)) {
            @rename($old_bak, $archive_folder . DIRECTORY_SEPARATOR . $timestamp . '-' . $chapter_slug . '.previous.bak.html');
        }

        $relative_archive = 'data/family-books/_deleted-chapters/' . $book_slug . '/' . $chapter_slug . '/';
        $messages[] = 'Chapter “' . $chapter_title . '” deleted. Its content was preserved in ' . $relative_archive;
        if (!$moved_current_file) {
            $messages[] = 'The chapter HTML file was already missing, so only the book entry and research note were removed.';
        }
        if (!$metadata_saved) {
            $messages[] = 'The chapter content was archived, but the accompanying deletion metadata file could not be written.';
        }

        return [$messages, $errors];
    }

    /**
     * @param array<string,mixed> $body
     * @return array{0:array<int,string>,1:array<int,string>}
     */
    private function saveImageUpload(array $body, ServerRequestInterface $request): array
    {
        $messages = [];
        $errors = [];
        $book_slug = $this->cleanSlug((string) ($body['book_slug'] ?? ''));

        if ($book_slug === '') {
            return [$messages, ['The selected book could not be identified.']];
        }

        if ($this->findBook($this->loadBooks(), $book_slug) === null) {
            return [$messages, ['The selected book could not be found.']];
        }

        $files = $request->getUploadedFiles();
        $upload = $files['image_upload'] ?? null;
        if (is_array($upload)) {
            $upload = reset($upload) ?: null;
        }

        if (!is_object($upload) || !method_exists($upload, 'getError') || !method_exists($upload, 'getClientFilename') || !method_exists($upload, 'moveTo')) {
            return [$messages, ['Choose an image file to upload.']];
        }

        $error = (int) $upload->getError();
        if ($error !== UPLOAD_ERR_OK) {
            return [$messages, ['The image upload failed. PHP upload error code: ' . (string) $error]];
        }

        if (method_exists($upload, 'getSize')) {
            $size = (int) $upload->getSize();
            if ($size > self::MAX_IMAGE_UPLOAD_BYTES) {
                return [$messages, ['The uploaded image is too large. Please keep image uploads under 8 MB. Resize large scans before uploading.']];
            }
        }

        $client_filename = (string) $upload->getClientFilename();
        $filename = $this->cleanUploadFileName($client_filename);

        if ($filename === '') {
            return [$messages, ['The uploaded file name was not valid.']];
        }

        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
            return [$messages, ['Only JPG, PNG, GIF and WEBP images can be uploaded.']];
        }

        $folder = $this->booksPath($book_slug . '/images');
        if (!is_dir($folder) && !mkdir($folder, 0775, true)) {
            return [$messages, ['The image folder could not be created. Check folder permissions.']];
        }

        if (!is_writable($folder)) {
            return [$messages, ['The image folder is not writable by the web server.']];
        }

        $target = $this->uniqueImagePath($folder, $filename);

        try {
            $upload->moveTo($target);
        } catch (\Throwable $ex) {
            return [$messages, ['The image could not be saved. Check the book image folder permissions and try again.']];
        }

        $image_info = @getimagesize($target);
        $allowed_mimes = [
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'gif'  => 'image/gif',
            'webp' => 'image/webp',
        ];
        $detected_mime = is_array($image_info) ? (string) ($image_info['mime'] ?? '') : '';
        if ($image_info === false || !isset($allowed_mimes[$extension]) || $detected_mime !== $allowed_mimes[$extension]) {
            @unlink($target);
            return [$messages, ['The uploaded file was not a valid image of the selected type.']];
        }

        $saved_name = basename($target);
        $messages[] = 'Image uploaded: ' . $saved_name;
        $messages[] = 'Use this chapter image path: images/' . $saved_name;
        $messages[] = 'Use this cover/hero path: ' . $book_slug . '/images/' . $saved_name;

        return [$messages, $errors];
    }

    private function cleanUploadFileName(string $filename): string
    {
        $filename = trim(str_replace('\\', '/', $filename));
        $filename = basename($filename);
        $filename = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $filename) ?? '';
        $filename = trim($filename, '.-_');

        if ($filename === '') {
            return '';
        }

        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        $name = pathinfo($filename, PATHINFO_FILENAME);
        $name = $this->truncateText($name, 80);

        return $extension !== '' ? $name . '.' . strtolower($extension) : $name;
    }

    private function uniqueImagePath(string $folder, string $filename): string
    {
        $path = $folder . DIRECTORY_SEPARATOR . $filename;
        if (!is_file($path)) {
            return $path;
        }

        $name = pathinfo($filename, PATHINFO_FILENAME);
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        $counter = 2;

        do {
            $candidate = $name . '-' . (string) $counter . ($extension !== '' ? '.' . $extension : '');
            $path = $folder . DIRECTORY_SEPARATOR . $candidate;
            $counter++;
        } while (is_file($path));

        return $path;
    }

    /**
     * @return array<int,array<string,string>>
     */
    private function bookImages(string $book_slug, string $base_url): array
    {
        $book_slug = $this->cleanSlug($book_slug);
        if ($book_slug === '') {
            return [];
        }

        $images = [];
        $seen = [];

        $add_image = static function (array $image) use (&$images, &$seen): void {
            $key = (string) ($image['key'] ?? ($image['chapter_src'] ?? $image['url'] ?? ''));
            if ($key === '' || isset($seen[$key])) {
                return;
            }

            $seen[$key] = true;
            $images[] = $image;
        };

        // Images uploaded directly into this book's own images folder.
        $root = realpath($this->booksPath($book_slug . '/images'));
        if ($root !== false && is_dir($root)) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                    continue;
                }

                $extension = strtolower($file->getExtension());
                if (!in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
                    continue;
                }

                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                if ($relative === '' || str_contains($relative, '..') || preg_match('/^[a-zA-Z0-9._\-\/ %()]+$/', $relative) !== 1) {
                    continue;
                }

                $asset_path = $book_slug . '/images/' . $relative;
                $add_image([
                    'key' => 'book:' . $relative,
                    'filename' => basename($relative),
                    'relative' => $relative,
                    'label' => $relative,
                    'chapter_src' => 'images/' . $relative,
                    'book_path' => $book_slug . '/images/' . $relative,
                    'url' => $this->bookDataImageUrl($base_url, $asset_path) ?? '',
                    'source' => 'Book images',
                ]);
            }
        }

        // Imported KiwiTrees books often use shared folders such as /pics and
        // /page_images instead of a per-book images folder. Include the shared
        // images actually referenced by this book so the image manager is useful.
        $book = $this->findBook($this->loadBooks(), $book_slug);
        $chapter_files = [];

        if (is_array($book)) {
            foreach (['cover_image', 'hero_image'] as $field) {
                $path = trim((string) ($book[$field] ?? ''));
                if (preg_match('/^shared-images\/(pics|page_images)\/(.+)$/i', $path, $matches) === 1) {
                    $folder = $matches[1];
                    $file = rawurldecode($matches[2]);
                    $url = $this->legacyImageUrl($base_url, $folder, $file);
                    if ($url !== null) {
                        $add_image([
                            'key' => 'shared:' . $folder . '/' . $file,
                            'filename' => basename($file),
                            'relative' => $folder . '/' . $file,
                            'label' => $folder . '/' . $file,
                            'chapter_src' => '/' . $folder . '/' . $file,
                            'book_path' => 'shared-images/' . $folder . '/' . $file,
                            'url' => $url,
                            'source' => 'Shared images',
                        ]);
                    }
                }
            }

            foreach (($book['chapters'] ?? []) as $chapter) {
                $slug = $this->cleanSlug((string) ($chapter['slug'] ?? ''));
                if ($slug === '') {
                    continue;
                }

                $file = $this->booksPath($book_slug . '/' . $slug . '.html');
                if (is_file($file)) {
                    $chapter_files[] = $file;
                }
            }
        }

        foreach ($chapter_files as $chapter_file) {
            $html = (string) file_get_contents($chapter_file);

            if (preg_match_all('/\b(?:src|href)=([' . "'\"" . '])\/?(pics|page_images)\/([^' . "'\"" . ']+)\1/i', $html, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $match) {
                    $folder = $match[2];
                    $file = rawurldecode(html_entity_decode($match[3], ENT_QUOTES, 'UTF-8'));
                    $url = $this->legacyImageUrl($base_url, $folder, $file);
                    if ($url === null) {
                        continue;
                    }

                    $add_image([
                        'key' => 'shared:' . $folder . '/' . $file,
                        'filename' => basename($file),
                        'relative' => $folder . '/' . $file,
                        'label' => $folder . '/' . $file,
                        'chapter_src' => '/' . $folder . '/' . $file,
                        'book_path' => 'shared-images/' . $folder . '/' . $file,
                        'url' => $url,
                        'source' => 'Shared images',
                    ]);
                }
            }

            if (preg_match_all('/\b(?:src|href)=([' . "'\"" . '])(https?:\/\/[^' . "'\"" . ']+media-download[^' . "'\"" . ']+)\1/i', $html, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $match) {
                    $url = html_entity_decode($match[2], ENT_QUOTES, 'UTF-8');
                    $xref = 'webtrees media';
                    if (preg_match('/[?&]xref=(M[0-9]+)/i', $url, $xref_match) === 1) {
                        $xref = strtoupper($xref_match[1]);
                    }

                    $add_image([
                        'key' => 'media:' . $url,
                        'filename' => $xref,
                        'relative' => $xref,
                        'label' => $xref . ' webtrees media',
                        'chapter_src' => $url,
                        'book_path' => $url,
                        'url' => $url,
                        'source' => 'webtrees media',
                    ]);
                }
            }
        }

        usort($images, static function (array $a, array $b): int {
            return strcmp((string) ($a['label'] ?? $a['relative'] ?? ''), (string) ($b['label'] ?? $b['relative'] ?? ''));
        });

        return $images;
    }

    /**
     * @param array<string,mixed> $book
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    private function bookWithUpdatedMetadata(array $book, array $body): array
    {
        foreach (['title', 'subtitle', 'author', 'editor', 'year', 'description', 'about', 'cover_image', 'hero_image'] as $field) {
            $book[$field] = $this->cleanText((string) ($body[$field] ?? ''));
        }

        $book['tags'] = $this->cleanTags((string) ($body['tags'] ?? ''));
        $book['published'] = isset($body['published']);

        return $book;
    }

    /**
     * @param array<string,mixed> $body
     * @param array<int,array<string,mixed>> $existing_books
     * @return array{0:array<string,mixed>,1:array<int,string>}
     */
    private function bookFromCreateForm(array $body, array $existing_books): array
    {
        $title = $this->cleanText((string) ($body['new_title'] ?? ''));
        $slug = $this->cleanSlug((string) ($body['new_slug'] ?? ''));
        $errors = [];

        if ($title === '') {
            $errors[] = 'Enter a title for the new book.';
        }

        if ($slug === '') {
            $slug = $this->slugFromTitle($title);
        }

        if ($slug === '') {
            $errors[] = 'Enter a valid slug, using lowercase letters, numbers and hyphens only.';
        }

        foreach ($existing_books as $book) {
            if (($book['slug'] ?? '') === $slug) {
                $errors[] = 'A book with that slug already exists.';
                break;
            }
        }

        $folder = $this->booksPath($slug);
        if (is_dir($folder)) {
            $errors[] = 'A folder already exists for that slug.';
        }

        $book = [
            'slug' => $slug,
            'title' => $title,
            'subtitle' => $this->cleanText((string) ($body['new_subtitle'] ?? '')),
            'author' => $this->cleanText((string) ($body['new_author'] ?? '')),
            'editor' => $this->cleanText((string) ($body['new_editor'] ?? '')),
            'year' => $this->cleanText((string) ($body['new_year'] ?? '')),
            'description' => $this->cleanText((string) ($body['new_description'] ?? '')),
            'about' => $this->cleanText((string) ($body['new_about'] ?? '')),
            'cover_image' => $this->cleanText((string) ($body['new_cover_image'] ?? '')),
            'hero_image' => $this->cleanText((string) ($body['new_hero_image'] ?? '')),
            'tags' => $this->cleanTags((string) ($body['new_tags'] ?? '')),
            'published' => isset($body['new_published']),
            'chapters' => [
                [
                    'slug' => '01-introduction',
                    'title' => 'Introduction',
                    'type' => 'narrative',
                    'source' => [
                        'provider' => 'manual-html',
                        'reference' => '01-introduction.html',
                    ],
                    'settings' => [],
                    'output' => [
                        'format' => 'html',
                        'path' => '01-introduction.html',
                        'generated_at' => null,
                    ],
                ],
            ],
        ];

        return [$book, $errors];
    }

    /**
     * @param array<int,array<string,mixed>> $books
     */
    private function saveBooks(array $books): bool
    {
        $file = $this->booksFilePath();
        $books = $this->normaliseBooksSchema($books);
        $data = [
            'schema_version' => 2,
            'books' => array_values($books),
        ];

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($json === false) {
            return false;
        }

        if (is_file($file)) {
            @copy($file, $file . '.bak');
        }

        return file_put_contents($file, $json . PHP_EOL) !== false;
    }


    private function settingsFilePath(): string
    {
        return $this->booksPath('settings.json');
    }

    private function maintenanceReportFilePath(): string
    {
        return $this->booksPath('book-health-report.json');
    }

    /**
     * @return array<string,mixed>
     */
    private function defaultSettings(): array
    {
        return [
            'library_title' => 'Family books',
            'library_intro' => 'Explore digitised family history books, photographs and stories preserved for current and future generations.',
            'show_example_book' => true,
            'default_book_visibility' => 'draft',
            'allow_print_export' => true,
            'show_person_tab' => true,
            'public_search' => true,
            'people_on_cover_limit' => 80,
            'default_image_layout' => 'thumb-right',
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function loadSettings(): array
    {
        $settings = $this->defaultSettings();
        $file = $this->settingsFilePath();

        if (is_file($file)) {
            $data = json_decode((string) file_get_contents($file), true);
            if (is_array($data)) {
                $settings = array_merge($settings, $data);
            }
        }

        $settings['library_title'] = $this->cleanText((string) ($settings['library_title'] ?? 'Family books'));
        if ($settings['library_title'] === '') {
            $settings['library_title'] = 'Family books';
        }

        $settings['library_intro'] = $this->cleanText((string) ($settings['library_intro'] ?? ''));
        if ($settings['library_intro'] === '') {
            $settings['library_intro'] = 'Explore digitised family history books, photographs and stories preserved for current and future generations.';
        }

        $settings['show_example_book'] = (bool) ($settings['show_example_book'] ?? true);
        $settings['allow_print_export'] = (bool) ($settings['allow_print_export'] ?? true);
        $settings['show_person_tab'] = (bool) ($settings['show_person_tab'] ?? true);
        $settings['public_search'] = (bool) ($settings['public_search'] ?? true);
        $settings['people_on_cover_limit'] = max(0, min(500, (int) ($settings['people_on_cover_limit'] ?? 80)));

        $default_visibility = (string) ($settings['default_book_visibility'] ?? 'draft');
        if (!in_array($default_visibility, ['draft', 'published'], true)) {
            $default_visibility = 'draft';
        }
        $settings['default_book_visibility'] = $default_visibility;

        $layout = (string) ($settings['default_image_layout'] ?? 'thumb-right');
        if (!in_array($layout, ['thumb-right', 'thumb-left', 'thumb', 'medium', 'full'], true)) {
            $layout = 'thumb-right';
        }
        $settings['default_image_layout'] = $layout;

        return $settings;
    }

    private function settingsBool(string $key): bool
    {
        $settings = $this->loadSettings();

        return (bool) ($settings[$key] ?? false);
    }

    /**
     * @return array{0:array<int,string>,1:array<int,string>}
     */
    private function saveSettingsAction(array $body): array
    {
        $settings = $this->defaultSettings();
        $settings['library_title'] = $this->cleanText((string) ($body['library_title'] ?? 'Family books'));
        if ($settings['library_title'] === '') {
            $settings['library_title'] = 'Family books';
        }

        $settings['library_intro'] = $this->cleanText((string) ($body['library_intro'] ?? ''));
        $settings['show_example_book'] = isset($body['show_example_book']);
        $settings['default_book_visibility'] = (string) ($body['default_book_visibility'] ?? 'draft');
        if (!in_array($settings['default_book_visibility'], ['draft', 'published'], true)) {
            $settings['default_book_visibility'] = 'draft';
        }
        $settings['allow_print_export'] = isset($body['allow_print_export']);
        $settings['show_person_tab'] = isset($body['show_person_tab']);
        $settings['public_search'] = isset($body['public_search']);
        $settings['people_on_cover_limit'] = max(0, min(500, (int) ($body['people_on_cover_limit'] ?? 80)));

        $layout = (string) ($body['default_image_layout'] ?? 'thumb-right');
        if (!in_array($layout, ['thumb-right', 'thumb-left', 'thumb', 'medium', 'full'], true)) {
            $layout = 'thumb-right';
        }
        $settings['default_image_layout'] = $layout;

        $json = json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return [[], ['Settings could not be encoded.']];
        }

        $file = $this->settingsFilePath();
        if (is_file($file)) {
            @copy($file, $file . '.bak');
        }

        if (file_put_contents($file, $json . PHP_EOL) === false) {
            return [[], ['Settings could not be saved. Check write permissions on data/family-books/settings.json.']];
        }

        return [['Family Books settings saved.'], []];
    }

    /**
     * @return array{0:array<int,string>,1:array<int,string>}
     */
    private function saveMaintenanceReport(): array
    {
        $report = $this->healthCheck($this->loadBooks());
        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return [[], ['The health report could not be encoded.']];
        }

        $file = $this->maintenanceReportFilePath();
        if (is_file($file)) {
            @copy($file, $file . '.bak');
        }

        if (file_put_contents($file, $json . PHP_EOL) === false) {
            return [[], ['The health report could not be written. Check permissions in data/family-books/.']];
        }

        return [['Book health report rebuilt.'], []];
    }

    /**
     * @param array<int,array<string,mixed>> $books
     * @param array<string,mixed> $health_report
     * @return array<string,mixed>
     */
    private function stableReleaseSummary(array $books, array $health_report, bool $books_writable): array
    {
        $book_count = count($books);
        $chapter_count = 0;
        $published_books = 0;
        $person_shortcode_count = 0;
        $family_shortcode_count = 0;
        $source_shortcode_count = 0;
        $media_shortcode_count = 0;
        $book_image_shortcode_count = 0;

        foreach ($books as $book) {
            if ($this->isBookPublished($book)) {
                $published_books++;
            }

            $book_slug = (string) ($book['slug'] ?? '');
            $chapters = is_array($book['chapters'] ?? null) ? $book['chapters'] : [];
            foreach ($chapters as $chapter) {
                $chapter_slug = (string) ($chapter['slug'] ?? '');
                if ($book_slug === '' || $chapter_slug === '') {
                    continue;
                }

                $chapter_count++;
                $html = $this->loadRawChapterHtml($book_slug, $chapter_slug);

                $person_shortcode_count += preg_match_all('/\[\[I[A-Za-z0-9_.:-]+\|/i', $html);
                $family_shortcode_count += preg_match_all('/\[\[F[A-Za-z0-9_.:-]+\|/i', $html);
                $source_shortcode_count += preg_match_all('/\[\[S[A-Za-z0-9_.:-]+\|/i', $html);
                $media_shortcode_count += preg_match_all('/\[\[(?:media|media-url)\|/i', $html);
                $book_image_shortcode_count += preg_match_all('/\[\[book-image\|/i', $html);
            }
        }

        $summary = isset($health_report['summary']) && is_array($health_report['summary']) ? $health_report['summary'] : [];
        $issue_keys = ['missing_images', 'broken_person_links', 'broken_family_links', 'broken_source_links', 'duplicate_chapter_slugs', 'oversized_images'];
        $issue_count = 0;
        foreach ($issue_keys as $key) {
            $issue_count += (int) ($summary[$key] ?? 0);
        }

        return [
            'version' => self::VERSION,
            'book_count' => $book_count,
            'published_books' => $published_books,
            'chapter_count' => $chapter_count,
            'person_index_count' => count($this->personIndex()),
            'family_index_count' => count($this->familyIndex()),
            'source_index_count' => count($this->sourceIndex()),
            'person_shortcodes' => $person_shortcode_count,
            'family_shortcodes' => $family_shortcode_count,
            'source_shortcodes' => $source_shortcode_count,
            'media_shortcodes' => $media_shortcode_count,
            'book_image_shortcodes' => $book_image_shortcode_count,
            'health_issue_count' => $issue_count,
            'books_writable' => $books_writable,
            'ckeditor_path' => '/public/ckeditor-4.15.1-custom/ckeditor.js',
        ];
    }

    /**
     * @param array<int,array<string,mixed>> $books
     * @return array<string,mixed>
     */
    private function healthCheck(array $books): array
    {
        $person_ids = [];
        foreach ($this->personIndex() as $person) {
            $person_ids[strtoupper((string) ($person['xref'] ?? ''))] = true;
        }

        $family_ids = [];
        foreach ($this->familyIndex() as $family) {
            $family_ids[strtoupper((string) ($family['xref'] ?? ''))] = true;
        }

        $source_ids = [];
        foreach ($this->sourceIndex() as $source) {
            $source_ids[strtoupper((string) ($source['xref'] ?? ''))] = true;
        }

        $report = [
            'generated' => date('c'),
            'summary' => [
                'books' => count($books),
                'chapters' => 0,
                'missing_images' => 0,
                'broken_person_links' => 0,
                'broken_family_links' => 0,
                'broken_source_links' => 0,
                'duplicate_chapter_slugs' => 0,
                'oversized_images' => 0,
            ],
            'missing_images' => [],
            'broken_person_links' => [],
            'broken_family_links' => [],
            'broken_source_links' => [],
            'duplicate_chapter_slugs' => [],
            'oversized_images' => [],
        ];

        foreach ($books as $book) {
            $book_slug = $this->cleanSlug((string) ($book['slug'] ?? ''));
            if ($book_slug === '') {
                continue;
            }

            $seen_chapters = [];
            $chapters = is_array($book['chapters'] ?? null) ? $book['chapters'] : [];

            foreach ($chapters as $chapter) {
                $chapter_slug = $this->cleanSlug((string) ($chapter['slug'] ?? ''));
                if ($chapter_slug === '') {
                    continue;
                }

                $report['summary']['chapters']++;
                if (isset($seen_chapters[$chapter_slug])) {
                    $report['summary']['duplicate_chapter_slugs']++;
                    $report['duplicate_chapter_slugs'][] = [
                        'book' => $book_slug,
                        'chapter' => $chapter_slug,
                    ];
                }
                $seen_chapters[$chapter_slug] = true;

                $html = $this->loadRawChapterHtml($book_slug, $chapter_slug);

                if (preg_match_all('/\[\[(I[0-9A-Za-z:_-]+)(?:\|[^\]]+)?\]\]/', $html, $matches)) {
                    foreach ($matches[1] as $xref) {
                        $xref = strtoupper((string) $xref);
                        if (!isset($person_ids[$xref])) {
                            $report['summary']['broken_person_links']++;
                            $report['broken_person_links'][] = ['book' => $book_slug, 'chapter' => $chapter_slug, 'xref' => $xref];
                        }
                    }
                }

                if (preg_match_all('/\[\[(F[0-9A-Za-z:_-]+)(?:\|[^\]]+)?\]\]/', $html, $matches)) {
                    foreach ($matches[1] as $xref) {
                        $xref = strtoupper((string) $xref);
                        if (!isset($family_ids[$xref])) {
                            $report['summary']['broken_family_links']++;
                            $report['broken_family_links'][] = ['book' => $book_slug, 'chapter' => $chapter_slug, 'xref' => $xref];
                        }
                    }
                }

                if (preg_match_all('/\[\[(S[0-9A-Za-z:_-]+)(?:\|[^\]]+)?\]\]/', $html, $matches)) {
                    foreach ($matches[1] as $xref) {
                        $xref = strtoupper((string) $xref);
                        if (!isset($source_ids[$xref])) {
                            $report['summary']['broken_source_links']++;
                            $report['broken_source_links'][] = ['book' => $book_slug, 'chapter' => $chapter_slug, 'xref' => $xref];
                        }
                    }
                }

                $image_refs = [];
                if (preg_match_all('/\b(?:src|href)=([' . "'\"" . '])([^' . "'\"" . ']+)\1/i', $html, $img_matches, PREG_SET_ORDER)) {
                    foreach ($img_matches as $match) {
                        $image_refs[] = html_entity_decode((string) $match[2], ENT_QUOTES, 'UTF-8');
                    }
                }
                if (preg_match_all('/\[\[book-image\|([^\]|]+)\|/i', $html, $img_matches)) {
                    foreach ($img_matches[1] as $ref) {
                        $image_refs[] = html_entity_decode((string) $ref, ENT_QUOTES, 'UTF-8');
                    }
                }

                foreach ($image_refs as $ref) {
                    $ref = trim($ref);
                    if ($ref === '' || preg_match('/^(https?:|data:|\/)/i', $ref) === 1) {
                        continue;
                    }
                    $local = rawurldecode($ref);
                    if (str_starts_with($local, 'images/')) {
                        $file = $this->booksPath($book_slug . '/' . $local);
                    } elseif (str_starts_with($local, $book_slug . '/images/')) {
                        $file = $this->booksPath($local);
                    } else {
                        continue;
                    }

                    if (!is_file($file)) {
                        $report['summary']['missing_images']++;
                        $report['missing_images'][] = ['book' => $book_slug, 'chapter' => $chapter_slug, 'image' => $ref];
                    } elseif (filesize($file) > self::MAX_IMAGE_UPLOAD_BYTES) {
                        $report['summary']['oversized_images']++;
                        $report['oversized_images'][] = ['book' => $book_slug, 'chapter' => $chapter_slug, 'image' => $ref, 'bytes' => filesize($file)];
                    }
                }
            }
        }

        return $report;
    }

    private function cleanSearchTerm(string $term): string
    {
        $term = trim(strip_tags($term));
        $term = preg_replace('/\s+/', ' ', $term) ?? $term;

        return $this->truncateText($term, 120);
    }

    /**
     * @param array<int,array<string,mixed>> $books
     * @return array<int,array<string,string|int>>
     */
    private function searchBooks(array $books, string $base_url, string $query, ?string $book_filter): array
    {
        $query = $this->cleanSearchTerm($query);
        if ($query === '' || strlen($query) < 2) {
            return [];
        }

        $terms = array_values(array_filter(preg_split('/\s+/', $this->normaliseSearchText($query)) ?: []));
        if ($terms === []) {
            return [];
        }

        $results = [];

        foreach ($books as $book) {
            $book_slug = (string) ($book['slug'] ?? '');
            if ($book_slug === '' || ($book_filter !== null && $book_slug !== $book_filter)) {
                continue;
            }

            $chapters = is_array($book['chapters'] ?? null) ? $book['chapters'] : [];

            foreach ($chapters as $index => $chapter) {
                $chapter_slug = $this->cleanSlug((string) ($chapter['slug'] ?? ''));
                if ($chapter_slug === '') {
                    continue;
                }

                $raw_html = $this->loadRawChapterHtml($book_slug, $chapter_slug);
                $plain_text = $this->plainTextForSearch($raw_html);
                $haystack = $this->normaliseSearchText((string) ($book['title'] ?? '') . ' ' . (string) ($chapter['title'] ?? '') . ' ' . $plain_text . ' ' . $raw_html);

                $matched = true;
                foreach ($terms as $term) {
                    if ($term !== '' && strpos($haystack, $term) === false) {
                        $matched = false;
                        break;
                    }
                }

                if (!$matched) {
                    continue;
                }

                $snippet = $this->searchSnippet($plain_text, $terms[0] ?? $query);
                $stats = $this->chapterReadingStatsFromText($plain_text);

                $results[] = [
                    'book_title' => (string) ($book['title'] ?? 'Family book'),
                    'chapter_title' => (string) ($chapter['title'] ?? $chapter_slug),
                    'chapter_number' => $index + 1,
                    'url' => $this->bookUrl($base_url, $book_slug, $chapter_slug),
                    'snippet' => $snippet,
                    'snippet_html' => $this->highlightSearchSnippet($snippet, $query),
                    'reading_minutes' => (int) ($stats['reading_minutes'] ?? 0),
                    'word_count' => (int) ($stats['word_count'] ?? 0),
                ];

                if (count($results) >= 80) {
                    return $results;
                }
            }
        }

        return $results;
    }

    private function normaliseSearchText(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
        $text = str_replace(["\xc2\xa0", '‑', '–', '—', '-'], ' ', $text);
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;

        if (function_exists('mb_strtolower')) {
            return trim(mb_strtolower($text, 'UTF-8'));
        }

        return trim(strtolower($text));
    }

    private function plainTextForSearch(string $html): string
    {
        $html = preg_replace_callback('/\[\[(book-image|media|media-url)\|([^\]]+)\]\]/i', function (array $matches): string {
            $parts = explode('|', (string) $matches[2], 3);
            return $this->shortcodeValue((string) ($parts[1] ?? $parts[0] ?? ''));
        }, $html) ?? $html;

        $html = preg_replace_callback('/\[\[([^\]|]+)(?:\|([^\]]+))?\]\]/', function (array $matches): string {
            [$display_label] = $this->recordShortcodeTextParts((string) ($matches[2] ?? $matches[1]));
            return $display_label !== '' ? $display_label : (string) $matches[1];
        }, $html) ?? $html;

        $html = preg_replace('/<script\b[^>]*>.*?<\/script>/is', ' ', $html) ?? $html;
        $html = preg_replace('/<style\b[^>]*>.*?<\/style>/is', ' ', $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;

        return trim($text);
    }

    private function searchSnippet(string $text, string $term): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
        if ($text === '') {
            return '';
        }

        $lower_text = strtolower($text);
        $lower_term = strtolower($term);
        $position = $lower_term !== '' ? strpos($lower_text, $lower_term) : false;
        if ($position === false) {
            $position = 0;
        }

        $start = max(0, (int) $position - 90);
        $snippet = substr($text, $start, 240);
        if ($start > 0) {
            $snippet = '…' . ltrim($snippet);
        }
        if ($start + 240 < strlen($text)) {
            $snippet = rtrim($snippet) . '…';
        }

        return $snippet;
    }

    private function highlightSearchSnippet(string $snippet, string $query): string
    {
        $snippet = trim($snippet);
        if ($snippet === '') {
            return '';
        }

        $terms = array_values(array_unique(array_filter(preg_split('/\s+/', trim($query)) ?: [], static fn($term): bool => strlen((string) $term) >= 2)));
        if ($terms === []) {
            return htmlspecialchars($snippet, ENT_QUOTES, 'UTF-8');
        }

        usort($terms, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        $pattern = '/(' . implode('|', array_map(static fn(string $term): string => preg_quote($term, '/'), $terms)) . ')/iu';
        $parts = preg_split($pattern, $snippet, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts)) {
            return htmlspecialchars($snippet, ENT_QUOTES, 'UTF-8');
        }

        $html = '';
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            $is_match = false;
            foreach ($terms as $term) {
                if (function_exists('mb_strtolower')) {
                    $is_match = mb_strtolower($part, 'UTF-8') === mb_strtolower($term, 'UTF-8');
                } else {
                    $is_match = strtolower($part) === strtolower($term);
                }
                if ($is_match) {
                    break;
                }
            }
            $escaped = htmlspecialchars($part, ENT_QUOTES, 'UTF-8');
            $html .= $is_match ? '<mark>' . $escaped . '</mark>' : $escaped;
        }

        return $html;
    }

    /**
     * @return array{word_count:int,reading_minutes:int,reading_label:string}
     */
    private function chapterReadingStats(string $book_slug, string $chapter_slug): array
    {
        return $this->chapterReadingStatsFromText($this->plainTextForSearch($this->loadRawChapterHtml($book_slug, $chapter_slug)));
    }

    /**
     * @return array{word_count:int,reading_minutes:int,reading_label:string}
     */
    private function chapterReadingStatsFromText(string $plain_text): array
    {
        $plain_text = trim(preg_replace('/\s+/', ' ', $plain_text) ?? $plain_text);
        if ($plain_text === '') {
            return ['word_count' => 0, 'reading_minutes' => 0, 'reading_label' => ''];
        }

        preg_match_all('/[\p{L}\p{N}]+(?:[’\'\-][\p{L}\p{N}]+)*/u', $plain_text, $matches);
        $word_count = isset($matches[0]) ? count($matches[0]) : str_word_count($plain_text);
        $reading_minutes = $word_count > 0 ? max(1, (int) ceil($word_count / 220)) : 0;
        $reading_label = $reading_minutes > 0 ? $reading_minutes . ' min read' : '';

        return [
            'word_count' => $word_count,
            'reading_minutes' => $reading_minutes,
            'reading_label' => $reading_label,
        ];
    }


    /**
     * Find all book chapters that mention an individual via [[I123|Name]] shortcodes.
     *
     * @return array<int,array<string,string|int>>
     */
    private function individualBookMentions(Tree $tree, string $xref): array
    {
        $xref = strtoupper(trim($xref));
        if (!$this->isRecordXref($xref)) {
            return [];
        }

        if (!$this->canShowMentionedIndividual($tree, $xref)) {
            return [];
        }

        $base_url = route($this->bookRouteName(), ['tree' => $tree->name()]);
        $books = $this->visibleBooks($this->loadBooks(), Auth::isManager($tree), $this->loadSettings());
        $person_name = $xref;
        foreach ($this->personIndex($tree) as $person) {
            if (strtoupper((string) ($person['xref'] ?? '')) === $xref) {
                $person_name = (string) ($person['name'] ?? $xref);
                break;
            }
        }

        $mentions = [];
        foreach ($books as $book) {
            $book_slug = (string) ($book['slug'] ?? '');
            if ($book_slug === '') {
                continue;
            }

            $chapters = $this->visibleChapters($book_slug, is_array($book['chapters'] ?? null) ? $book['chapters'] : [], Auth::isManager($tree));
            foreach ($chapters as $index => $chapter) {
                $chapter_slug = $this->cleanSlug((string) ($chapter['slug'] ?? ''));
                if ($chapter_slug === '') {
                    continue;
                }

                $html = $this->loadRawChapterHtml($book_slug, $chapter_slug);
                $count = 0;
                $first_label = $person_name;

                if (preg_match_all('/\[\[([A-Za-z0-9_.:-]+)(?:\|([^\]]+))?\]\]/i', $html, $matches, PREG_SET_ORDER) !== false) {
                    foreach ($matches as $match) {
                        if (strtoupper((string) $match[1]) !== $xref) {
                            continue;
                        }

                        $count++;
                        if ($count === 1 && isset($match[2])) {
                            [$display_label] = $this->recordShortcodeTextParts((string) $match[2]);
                            if ($display_label !== '') {
                                $first_label = $display_label;
                            }
                        }
                    }
                }

                if ($count < 1) {
                    continue;
                }

                $plain_text = $this->plainTextForSearch($html);
                $mentions[] = [
                    'book_title'    => (string) ($book['title'] ?? I18N::translate('Family book')),
                    'book_slug'     => $book_slug,
                    'chapter_title' => (string) ($chapter['title'] ?? $chapter_slug),
                    'chapter_slug'  => $chapter_slug,
                    'chapter_number'=> $index + 1,
                    'count'         => $count,
                    'label'         => $first_label,
                    'url'           => $this->bookUrl($base_url, $book_slug, $chapter_slug),
                    'snippet'       => $this->searchSnippet($plain_text, $first_label !== '' ? $first_label : $person_name),
                ];
            }
        }

        usort($mentions, static function (array $a, array $b): int {
            $book_cmp = strcasecmp((string) ($a['book_title'] ?? ''), (string) ($b['book_title'] ?? ''));
            if ($book_cmp !== 0) {
                return $book_cmp;
            }

            return ((int) ($a['chapter_number'] ?? 0)) <=> ((int) ($b['chapter_number'] ?? 0));
        });

        return $mentions;
    }

    /**
     * @param array<string,mixed> $book
     * @return array<int,array<string,string|int>>
     */
    private function bookPeopleMentioned(array $book, Tree $tree): array
    {
        $book_slug = (string) ($book['slug'] ?? '');
        if ($book_slug === '') {
            return [];
        }

        $person_names = [];
        foreach ($this->personIndex($tree) as $person) {
            $person_names[strtoupper((string) ($person['xref'] ?? ''))] = (string) ($person['name'] ?? '');
        }

        $mentions = [];
        $chapters = is_array($book['chapters'] ?? null) ? $book['chapters'] : [];

        foreach ($chapters as $chapter) {
            $chapter_slug = $this->cleanSlug((string) ($chapter['slug'] ?? ''));
            if ($chapter_slug === '') {
                continue;
            }

            $html = $this->loadRawChapterHtml($book_slug, $chapter_slug);
            if (preg_match_all('/\[\[([A-Za-z0-9_.:-]+)(?:\|([^\]]+))?\]\]/i', $html, $matches, PREG_SET_ORDER) !== false) {
                foreach ($matches as $match) {
                    $xref = strtoupper((string) $match[1]);
                    [$display_label, $index_label] = $this->recordShortcodeTextParts((string) ($match[2] ?? ''));
                    // Generated indexes should use the person's normal webtrees name by default.
                    // This avoids displaying inflected names from chapter prose in languages
                    // where the name changes form inside a sentence.  A third shortcode part
                    // can still override the index label when needed, e.g.
                    // [[I1|Alexandra Veľkého|Alexander Veľký]].
                    $label = $index_label !== '' ? $index_label : ($person_names[$xref] ?? '');
                    if ($label === '') {
                        $label = $display_label !== '' ? $display_label : $xref;
                    }

                    if (!$this->canShowMentionedIndividual($tree, $xref)) {
                        continue;
                    }

                    if (!isset($mentions[$xref])) {
                        $mentions[$xref] = [
                            'xref' => $xref,
                            'label' => $label,
                            'url' => $this->recordUrl($tree, $xref),
                            'count' => 0,
                        ];
                    }

                    $mentions[$xref]['count'] = (int) $mentions[$xref]['count'] + 1;
                }
            }
        }

        uasort($mentions, static function (array $a, array $b): int {
            return strcasecmp((string) ($a['label'] ?? ''), (string) ($b['label'] ?? ''));
        });

        $limit = (int) ($this->loadSettings()['people_on_cover_limit'] ?? 80);
        $values = array_values($mentions);

        return $limit > 0 ? array_slice($values, 0, $limit) : $values;
    }

    private function canShowMentionedIndividual(Tree $tree, string $xref): bool
    {
        $xref = strtoupper(trim($xref));
        if (!$this->isRecordXref($xref)) {
            return false;
        }

        try {
            $individual = Registry::individualFactory()->make($xref, $tree);

            if ($individual === null) {
                return false;
            }

            // Living people should only appear in generated mention lists, and
            // as clickable shortcode links, for signed-in users. This keeps the
            // book index consistent with the privacy expectations of the tree.
            if (method_exists($individual, 'isDead') && !$individual->isDead() && !$this->isRegisteredUser()) {
                return false;
            }

            if (method_exists($individual, 'canShow') && !$individual->canShow()) {
                return false;
            }

            if (method_exists($individual, 'canShowName') && !$individual->canShowName()) {
                return false;
            }

            return true;
        } catch (\Throwable $ex) {
            return false;
        }
    }

    private function isRegisteredUser(): bool
    {
        try {
            if (method_exists(Auth::class, 'check')) {
                return Auth::check();
            }

            if (method_exists(Auth::class, 'id')) {
                $id = Auth::id();

                return is_numeric($id) ? (int) $id > 0 : $id !== null && $id !== '';
            }

            if (method_exists(Auth::class, 'user')) {
                return Auth::user() !== null;
            }
        } catch (\Throwable $ex) {
            return false;
        }

        return false;
    }

    /**
     * @return array<int,array<string,string|int>>
     */
    private function familyIndex(?Tree $tree = null): array
    {
        $file = $this->booksPath('family-index.php');

        if (is_file($file)) {
            $data = include $file;

            if (is_array($data)) {
                return array_values(array_filter($data, static function ($family): bool {
                    return is_array($family)
                        && isset($family['xref'], $family['label'])
                        && is_string($family['xref'])
                        && is_string($family['label'])
                        && preg_match('/^[A-Za-z0-9_.:-]+$/', $family['xref']) === 1;
                }));
            }
        }

        return $tree instanceof Tree ? $this->liveFamilyIndex($tree) : [];
    }

    /**
     * @return array<int,array<string,string|int>>
     */
    private function sourceIndex(?Tree $tree = null): array
    {
        $file = $this->booksPath('source-index.php');

        if (is_file($file)) {
            $data = include $file;

            if (is_array($data)) {
                return array_values(array_filter($data, static function ($source): bool {
                    return is_array($source)
                        && isset($source['xref'], $source['title'])
                        && is_string($source['xref'])
                        && is_string($source['title'])
                        && preg_match('/^[A-Za-z0-9_.:-]+$/', $source['xref']) === 1;
                }));
            }
        }

        return $tree instanceof Tree ? $this->liveSourceIndex($tree) : [];
    }

    /**
     * @return array<int,array{xref:string,name:string,lifespan:string}>
     */
    private function personIndex(?Tree $tree = null): array
    {
        $file = $this->booksPath('person-index.php');

        if (is_file($file)) {
            $data = include $file;

            if (is_array($data)) {
                return array_values(array_filter($data, static function ($person): bool {
                    return is_array($person)
                        && isset($person['xref'], $person['name'])
                        && is_string($person['xref'])
                        && is_string($person['name'])
                        && preg_match('/^[A-Za-z0-9_.:-]+$/', $person['xref']) === 1;
                }));
            }
        }

        return $tree instanceof Tree ? $this->livePersonIndex($tree) : [];
    }

    /**
     * @return array<int,array{xref:string,name:string,lifespan:string}>
     */
    private function livePersonIndex(Tree $tree): array
    {
        try {
            $rows = DB::table('individuals')
                ->where('i_file', '=', $tree->id())
                ->select(['i_id'])
                ->orderBy('i_id')
                ->limit(5000)
                ->get();
        } catch (\Throwable $ex) {
            return [];
        }

        $index = [];
        foreach ($rows as $row) {
            $xref = strtoupper((string) ($row->i_id ?? ''));
            if (!$this->isRecordXref($xref)) {
                continue;
            }

            try {
                $individual = Registry::individualFactory()->make($xref, $tree);
                if (!$individual instanceof Individual) {
                    continue;
                }
                if (method_exists($individual, 'canShow') && !$individual->canShow()) {
                    continue;
                }
                if (method_exists($individual, 'canShowName') && !$individual->canShowName()) {
                    continue;
                }

                $name = $this->cleanText(html_entity_decode(strip_tags($individual->fullName()), ENT_QUOTES, 'UTF-8'));
                if ($name === '') {
                    $name = $xref;
                }

                $lifespan = method_exists($individual, 'lifespan') ? $this->cleanText(html_entity_decode(strip_tags($individual->lifespan()), ENT_QUOTES, 'UTF-8')) : '';

                $index[] = [
                    'xref' => $xref,
                    'name' => $name,
                    'lifespan' => $lifespan,
                ];
            } catch (\Throwable $ex) {
                continue;
            }
        }

        usort($index, static function (array $a, array $b): int {
            $name_cmp = strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
            if ($name_cmp !== 0) {
                return $name_cmp;
            }

            return strcasecmp((string) ($a['xref'] ?? ''), (string) ($b['xref'] ?? ''));
        });

        return $index;
    }

    /**
     * @return array<int,array<string,string|int>>
     */
    private function liveFamilyIndex(Tree $tree): array
    {
        try {
            $rows = DB::table('families')
                ->where('f_file', '=', $tree->id())
                ->select(['f_id'])
                ->orderBy('f_id')
                ->limit(5000)
                ->get();
        } catch (\Throwable $ex) {
            return [];
        }

        $index = [];
        foreach ($rows as $row) {
            $xref = strtoupper((string) ($row->f_id ?? ''));
            if (!$this->isRecordXref($xref)) {
                continue;
            }

            try {
                $family = Registry::familyFactory()->make($xref, $tree);
                if ($family === null || (method_exists($family, 'canShow') && !$family->canShow())) {
                    continue;
                }

                $label = method_exists($family, 'fullName') ? (string) $family->fullName() : (method_exists($family, 'formatList') ? (string) $family->formatList() : $xref);
                $label = $this->cleanText(html_entity_decode(strip_tags($label), ENT_QUOTES, 'UTF-8'));
                if ($label === '') {
                    $label = $xref;
                }

                $index[] = [
                    'xref' => $xref,
                    'label' => $label,
                    'search' => $label . ' ' . $xref,
                ];
            } catch (\Throwable $ex) {
                continue;
            }
        }

        usort($index, static function (array $a, array $b): int {
            return strcasecmp((string) ($a['label'] ?? ''), (string) ($b['label'] ?? ''));
        });

        return $index;
    }

    /**
     * @return array<int,array<string,string|int>>
     */
    private function liveSourceIndex(Tree $tree): array
    {
        try {
            $rows = DB::table('sources')
                ->where('s_file', '=', $tree->id())
                ->select(['s_id', 's_name'])
                ->orderBy('s_name')
                ->limit(5000)
                ->get();
        } catch (\Throwable $ex) {
            return [];
        }

        $index = [];
        foreach ($rows as $row) {
            $xref = strtoupper((string) ($row->s_id ?? ''));
            if (!$this->isRecordXref($xref)) {
                continue;
            }

            try {
                $source = Registry::sourceFactory()->make($xref, $tree);
                if ($source === null || (method_exists($source, 'canShow') && !$source->canShow())) {
                    continue;
                }

                $title = method_exists($source, 'fullName') ? (string) $source->fullName() : (string) ($row->s_name ?? $xref);
                $title = $this->cleanText(html_entity_decode(strip_tags($title), ENT_QUOTES, 'UTF-8'));
                if ($title === '') {
                    $title = $this->cleanText((string) ($row->s_name ?? $xref));
                }
                if ($title === '') {
                    $title = $xref;
                }

                $index[] = [
                    'xref' => $xref,
                    'title' => $title,
                    'search' => $title . ' ' . $xref,
                ];
            } catch (\Throwable $ex) {
                continue;
            }
        }

        usort($index, static function (array $a, array $b): int {
            return strcasecmp((string) ($a['title'] ?? ''), (string) ($b['title'] ?? ''));
        });

        return $index;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function personMediaIndex(): array
    {
        $file = $this->booksPath('person-media-index.php');

        if (!is_file($file)) {
            return [];
        }

        $data = include $file;

        if (!is_array($data)) {
            return [];
        }

        return array_values(array_filter($data, static function ($person): bool {
            return is_array($person)
                && isset($person['xref'], $person['name'], $person['media'])
                && is_string($person['xref'])
                && is_string($person['name'])
                && is_array($person['media'])
                && preg_match('/^[A-Za-z0-9_.:-]+$/', $person['xref']) === 1;
        }));
    }

    /**
     * @return array<string,string>
     */
    private function mediaFactIndex(): array
    {
        $file = $this->booksPath('media-fact-index.php');

        if (!is_file($file)) {
            return [];
        }

        $data = include $file;

        if (!is_array($data)) {
            return [];
        }

        $facts = [];
        foreach ($data as $xref => $fact_id) {
            if (is_string($xref) && is_string($fact_id) && $this->isRecordXref($xref) && preg_match('/^[a-f0-9]{32}$/i', $fact_id) === 1) {
                $facts[strtoupper($xref)] = strtolower($fact_id);
            }
        }

        return $facts;
    }

    private function mediaFactId(string $xref): ?string
    {
        $facts = $this->mediaFactIndex();
        $xref = strtoupper($xref);

        return $facts[$xref] ?? null;
    }

    private function mediaDownloadUrl(Tree $tree, string $xref, ?string $fact_id = null): string
    {
        $base_url = route($this->bookRouteName(), ['tree' => $tree->name()]);
        $parts = parse_url($base_url);
        $path = $parts['path'] ?? '';

        if ($path === '') {
            $path = 'index.php';
        }

        $route = '/tree/' . $tree->name() . '/media-download';

        $url = $path . '?route=' . rawurlencode($route) . '&xref=' . rawurlencode($xref);

        if ($fact_id !== null && $fact_id !== '') {
            $url .= '&fact_id=' . rawurlencode($fact_id);
        }

        return $url . '&disposition=inline&mark=0';
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function loadBooks(): array
    {
        $file = $this->booksFilePath();

        if (!is_file($file)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($file), true);

        if (!is_array($data) || !isset($data['books']) || !is_array($data['books'])) {
            return [];
        }

        return $this->normaliseBooksSchema($data['books']);
    }

    /**
     * Upgrade legacy chapter records to the structured chapter schema used by
     * the publishing platform. The migration is deliberately non-destructive:
     * existing HTML files remain the authoritative content source.
     *
     * @param array<int,array<string,mixed>> $books
     * @return array<int,array<string,mixed>>
     */
    private function normaliseBooksSchema(array $books): array
    {
        foreach ($books as $book_index => $book) {
            if (!is_array($book)) {
                continue;
            }

            $chapters = is_array($book['chapters'] ?? null) ? array_values($book['chapters']) : [];
            foreach ($chapters as $chapter_index => $chapter) {
                if (!is_array($chapter)) {
                    continue;
                }

                $slug = $this->cleanSlug((string) ($chapter['slug'] ?? ''));
                $type = $this->normaliseChapterType((string) ($chapter['type'] ?? 'narrative'));
                $source = $chapter['source'] ?? null;
                $provider = is_array($source)
                    ? $this->normaliseChapterSource((string) ($source['provider'] ?? 'manual-html'))
                    : $this->normaliseChapterSource(is_string($source) ? $source : 'manual-html');

                $chapters[$chapter_index]['type'] = $type;
                $chapters[$chapter_index]['source'] = [
                    'provider' => $provider,
                    'reference' => is_array($source) && trim((string) ($source['reference'] ?? '')) !== ''
                        ? trim((string) $source['reference'])
                        : $slug . '.html',
                ];
                $chapters[$chapter_index]['settings'] = is_array($chapter['settings'] ?? null) ? $chapter['settings'] : [];
                $chapters[$chapter_index]['output'] = is_array($chapter['output'] ?? null)
                    ? array_merge([
                        'format' => 'html',
                        'path' => $slug . '.html',
                        'generated_at' => null,
                    ], $chapter['output'])
                    : [
                        'format' => 'html',
                        'path' => $slug . '.html',
                        'generated_at' => null,
                    ];
            }

            $books[$book_index]['chapters'] = $chapters;
        }

        return array_values($books);
    }

    /** @return array<string,string> */
    private function chapterTypeOptions(): array
    {
        return [
            'narrative' => 'Narrative / rich text',
            'life-story' => 'Life Story Engine',
            'descendants' => 'Descendant report',
            'ancestors' => 'Ancestor report',
            'timeline' => 'Timeline',
            'gallery' => 'Gallery',
            'map' => 'Map',
            'sources' => 'Sources and citations',
        ];
    }

    /** @return array<string,string> */
    private function chapterSourceOptions(): array
    {
        return [
            'manual-html' => 'Manual HTML',
            'life-story-engine' => 'Potts Life Story Engine',
            'webtrees-report' => 'webtrees generated report',
            'media-gallery' => 'Media gallery',
            'external-markdown' => 'External Markdown',
        ];
    }

    private function normaliseChapterType(string $type): string
    {
        $type = strtolower(trim($type));
        return array_key_exists($type, $this->chapterTypeOptions()) ? $type : 'narrative';
    }

    private function normaliseChapterSource(string $source): string
    {
        $source = strtolower(trim($source));
        return array_key_exists($source, $this->chapterSourceOptions()) ? $source : 'manual-html';
    }

    /**
     * @param array<int,array<string,mixed>> $books
     * @return array<int,array<string,mixed>>
     */
    private function visibleBooks(array $books, bool $can_manage, ?array $settings = null): array
    {
        $settings ??= $this->loadSettings();
        $show_example_book = (bool) ($settings['show_example_book'] ?? true);

        $books = array_values(array_filter($books, function (array $book) use ($show_example_book): bool {
            $slug = (string) ($book['slug'] ?? '');
            if (!$show_example_book && $this->isExampleBookSlug($slug)) {
                return false;
            }

            return true;
        }));

        if ($can_manage) {
            return $books;
        }

        return array_values(array_filter($books, function (array $book): bool {
            return $this->isBookPublished($book);
        }));
    }

    private function isExampleBookSlug(string $slug): bool
    {
        return $slug === 'example-english-royal-family';
    }

    /**
     * @param array<string,mixed> $book
     */
    private function isBookPublished(array $book): bool
    {
        if (!array_key_exists('published', $book)) {
            return true;
        }

        return !($book['published'] === false || $book['published'] === '0' || $book['published'] === 0);
    }

    /**
     * Public visitors should only see chapters that are explicitly published.
     * Managers can still see draft/review chapters while working on them.
     *
     * @param array<int,array<string,mixed>> $chapters
     * @return array<int,array<string,mixed>>
     */
    private function visibleChapters(string $book_slug, array $chapters, bool $can_manage): array
    {
        if ($can_manage) {
            return $chapters;
        }

        return array_values(array_filter($chapters, function (array $chapter) use ($book_slug): bool {
            return $this->isChapterPublished($book_slug, $chapter);
        }));
    }

    /**
     * @param array<string,mixed> $chapter
     */
    private function isChapterPublished(string $book_slug, array $chapter): bool
    {
        if (array_key_exists('published', $chapter) && ($chapter['published'] === false || $chapter['published'] === '0' || $chapter['published'] === 0)) {
            return false;
        }

        $chapter_slug = $this->cleanSlug((string) ($chapter['slug'] ?? ''));
        if ($book_slug === '' || $chapter_slug === '') {
            return false;
        }

        $note = $this->chapterNoteFor($this->loadChapterNotes(), $book_slug, $chapter_slug);

        return (string) ($note['status'] ?? '') === 'published';
    }

    private function cleanText(string $text): string
    {
        $text = trim(strip_tags($text));
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;

        return $this->truncateText($text, 2000);
    }

    private function truncateText(string $text, int $length): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($text, 0, $length);
        }

        return substr($text, 0, $length);
    }

    /**
     * @return array<int,string>
     */
    private function cleanTags(string $tags): array
    {
        $parts = preg_split('/[,\n]/', $tags) ?: [];
        $clean = [];

        foreach ($parts as $part) {
            $tag = $this->cleanText($part);
            if ($tag !== '') {
                $clean[] = $this->truncateText($tag, 40);
            }
        }

        return array_values(array_unique($clean));
    }

    private function slugFromTitle(string $title): string
    {
        $slug = strtolower(trim($title));
        $slug = preg_replace('/[^a-z0-9]+/i', '-', $slug) ?? '';
        $slug = trim($slug, '-');

        return $this->cleanSlug($slug);
    }

    /**
     * @param array<string,string> $params
     */
    private function urlWithQuery(string $base_url, array $params): string
    {
        $separator = strpos($base_url, '?') === false ? '?' : '&';

        return $base_url . $separator . http_build_query($params);
    }

    /**
     * @param array<int,array<string,mixed>> $books
     * @return array<int,array<string,mixed>>
     */
    private function prepareBooksForDisplay(array $books, string $base_url, bool $can_manage = false): array
    {
        foreach ($books as $index => $book) {
            $book_slug = (string) ($book['slug'] ?? '');
            $chapters = $this->visibleChapters($book_slug, is_array($book['chapters'] ?? null) ? $book['chapters'] : [], $can_manage);

            $book_word_count = 0;
            $book_reading_minutes = 0;

            foreach ($chapters as $chapter_index => $chapter) {
                if (isset($chapter['slug'])) {
                    $chapter_slug = (string) $chapter['slug'];
                    $chapters[$chapter_index]['url'] = $this->bookUrl($base_url, $book_slug, $chapter_slug);
                    $stats = $this->chapterReadingStats($book_slug, $chapter_slug);
                    $chapters[$chapter_index]['word_count'] = (int) ($stats['word_count'] ?? 0);
                    $chapters[$chapter_index]['reading_minutes'] = (int) ($stats['reading_minutes'] ?? 0);
                    $chapters[$chapter_index]['reading_label'] = (string) ($stats['reading_label'] ?? '');
                    $book_word_count += (int) ($stats['word_count'] ?? 0);
                    $book_reading_minutes += (int) ($stats['reading_minutes'] ?? 0);
                }
            }

            $books[$index]['chapters'] = $chapters;
            $books[$index]['book_url'] = $this->bookUrl($base_url, $book_slug);
            $books[$index]['chapter_count'] = count($chapters);
            $books[$index]['word_count'] = $book_word_count;
            $books[$index]['reading_minutes'] = $book_reading_minutes;
            $books[$index]['reading_label'] = $book_reading_minutes > 0 ? $book_reading_minutes . ' min read' : '';
            $books[$index]['first_chapter_url'] = isset($chapters[0]['slug']) ? $this->bookUrl($base_url, $book_slug, (string) $chapters[0]['slug']) : null;
            $books[$index]['cover_image_url'] = $this->bookAssetUrl($base_url, (string) ($book['cover_image'] ?? ''));
            $books[$index]['hero_image_url'] = $this->bookAssetUrl($base_url, (string) ($book['hero_image'] ?? ($book['cover_image'] ?? '')));
            $books[$index]['published'] = $this->isBookPublished($book);
        }

        return $books;
    }

    private function bookAssetUrl(string $base_url, string $path): ?string
    {
        $path = trim($path);

        if ($path === '') {
            return null;
        }

        if (preg_match('/^https?:\/\//i', $path) === 1) {
            return $path;
        }

        $path = ltrim(str_replace('\\', '/', $path), '/');

        if (str_contains($path, '..') || !preg_match('/^[a-zA-Z0-9_\.\-\/ %()]+$/', $path)) {
            return null;
        }

        $file = $this->booksPath($path);

        if (!is_file($file)) {
            return null;
        }

        return $this->bookDataImageUrl($base_url, $path);
    }

    /**
     * @param array<int,array<string,mixed>> $books
     * @return array<string,mixed>|null
     */
    private function findBook(array $books, string $slug): ?array
    {
        foreach ($books as $book) {
            if (($book['slug'] ?? '') === $slug) {
                return $book;
            }
        }

        return null;
    }

    /**
     * @param array<int,array<string,mixed>> $chapters
     * @return array<string,mixed>|null
     */
    private function findChapter(array $chapters, string $slug): ?array
    {
        foreach ($chapters as $chapter) {
            if (($chapter['slug'] ?? '') === $slug) {
                return $chapter;
            }
        }

        return null;
    }

    /**
     * @param array<int,array<string,mixed>> $chapters
     */
    private function chapterIndex(array $chapters, string $slug): ?int
    {
        foreach ($chapters as $index => $chapter) {
            if (($chapter['slug'] ?? '') === $slug) {
                return $index + 1;
            }
        }

        return null;
    }

    /**
     * @param array<int,array<string,mixed>> $chapters
     * @return array{0:array<string,mixed>|null,1:array<string,mixed>|null}
     */
    private function previousAndNext(array $chapters, string $slug): array
    {
        $previous = null;
        $next = null;

        foreach ($chapters as $index => $chapter) {
            if (($chapter['slug'] ?? '') === $slug) {
                $previous = $chapters[$index - 1] ?? null;
                $next = $chapters[$index + 1] ?? null;
                break;
            }
        }

        return [$previous, $next];
    }

    /**
     * @param array<int,array<string,mixed>> $books
     */
    private function findBookIndex(array $books, string $slug): ?int
    {
        foreach ($books as $index => $book) {
            if (($book['slug'] ?? '') === $slug) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param array<int,array<string,mixed>> $chapters
     */
    private function findChapterIndex(array $chapters, string $slug): ?int
    {
        foreach ($chapters as $index => $chapter) {
            if (($chapter['slug'] ?? '') === $slug) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param array<int,array<string,mixed>> $chapters
     * @return array<int,array<string,mixed>>
     */
    private function printBookChapters(string $book_slug, array $chapters, Tree $tree): array
    {
        $rendered = [];

        foreach ($chapters as $index => $chapter) {
            $chapter_slug = $this->cleanSlug((string) ($chapter['slug'] ?? ''));
            if ($chapter_slug === '') {
                continue;
            }

            $stats = $this->chapterReadingStats($book_slug, $chapter_slug);
            $rendered[] = [
                'number'  => $index + 1,
                'slug'    => $chapter_slug,
                'title'   => (string) ($chapter['title'] ?? $chapter_slug),
                'content' => $this->loadChapterHtml($book_slug, $chapter_slug, $tree),
                'word_count' => (int) ($stats['word_count'] ?? 0),
                'reading_minutes' => (int) ($stats['reading_minutes'] ?? 0),
                'reading_label' => (string) ($stats['reading_label'] ?? ''),
            ];
        }

        return $rendered;
    }

    private function loadRawChapterHtml(string $book_slug, string $chapter_slug): string
    {
        $path = $this->chapterFilePath($book_slug, $chapter_slug);

        if ($path === null || !is_file($path)) {
            return '';
        }

        return (string) file_get_contents($path);
    }

    /**
     * CKEditor renders chapter content inside an iframe, so paths such as
     * images/photo.png need to be expanded to real module asset URLs while
     * editing.  The save step converts these URLs back to clean book-relative
     * paths so the chapter files stay portable and readable.
     */
    private function chapterHtmlForEditor(string $book_slug, string $html, Tree $tree): string
    {
        // Show image shortcodes as real figures while editing. When the chapter
        // is saved, normaliseChapterHtmlFromEditor() turns these figures back
        // into clean shortcodes so the chapter files remain portable.
        $html = $this->renderImageShortcodesForEditor($html, $book_slug, $tree);
        $html = $this->renderRecordShortcodesForEditor($html, $tree);

        return preg_replace_callback('/\b(src|href)=(["\'])(images\/([^"\']+))\2/i', function (array $matches) use ($book_slug, $tree): string {
            $attribute = $matches[1];
            $quote = $matches[2];
            $path = str_replace('\\', '/', rawurldecode($matches[3]));
            $file = substr($path, 7);

            if ($file === '' || str_contains($file, '..') || preg_match('/^[a-zA-Z0-9._\-\/ %()]+$/', $file) !== 1) {
                return $matches[0];
            }

            $full_path = $this->booksPath($book_slug . '/images/' . $file);
            if (!is_file($full_path)) {
                return $matches[0];
            }

            return $attribute . '=' . $quote . ($this->bookDataImageUrl(route($this->bookRouteName(), ['tree' => $tree->name()]), $book_slug . '/images/' . $file) ?? $matches[3]) . $quote;
        }, $html) ?? $html;
    }

    private function normaliseChapterHtmlFromEditor(string $book_slug, string $html): string
    {
        if ($book_slug === '') {
            return $html;
        }

        $html = $this->normaliseEditorImageFigures($html);
        $html = $this->normaliseEditorRecordLinks($html);

        return preg_replace_callback('/\b(src|href)=(["\'])([^"\']+)\2/i', function (array $matches) use ($book_slug): string {
            $attribute = $matches[1];
            $quote = $matches[2];
            $url = html_entity_decode($matches[3], ENT_QUOTES, 'UTF-8');
            $decoded = urldecode($url);
            $decoded = str_replace('\\', '/', $decoded);
            $markers = [
                'books/' . $book_slug . '/images/',
                'file=' . $book_slug . '/images/',
            ];
            $position = false;
            $marker = '';
            foreach ($markers as $candidate) {
                $position = strpos($decoded, $candidate);
                if ($position !== false) {
                    $marker = $candidate;
                    break;
                }
            }

            if ($position === false) {
                return $matches[0];
            }

            $file = substr($decoded, $position + strlen($marker));
            $file = preg_split('/[?&#]/', $file, 2)[0] ?? '';
            $file = ltrim($file, '/');

            if ($file === '' || str_contains($file, '..') || preg_match('/^[a-zA-Z0-9._\-\/ %()]+$/', $file) !== 1) {
                return $matches[0];
            }

            $full_path = $this->booksPath($book_slug . '/images/' . $file);
            if (!is_file($full_path)) {
                return $matches[0];
            }

            return $attribute . '=' . $quote . 'images/' . $file . $quote;
        }, $html) ?? $html;
    }

    private function isChapterFileWritable(string $book_slug, string $chapter_slug): bool
    {
        $path = $this->chapterFilePath($book_slug, $chapter_slug, true);

        if ($path === null) {
            return false;
        }

        if (is_file($path)) {
            return is_writable($path);
        }

        return is_writable(dirname($path));
    }

    private function chapterFilePath(string $book_slug, string $chapter_slug, bool $allow_missing = false): ?string
    {
        $book_slug = $this->cleanSlug($book_slug);
        $chapter_slug = $this->cleanSlug($chapter_slug);

        if ($book_slug === '' || $chapter_slug === '') {
            return null;
        }

        $books_root = realpath($this->booksPath());
        $book_folder = realpath($this->booksPath($book_slug));

        if ($books_root === false || $book_folder === false || strpos($book_folder, $books_root . DIRECTORY_SEPARATOR) !== 0) {
            return null;
        }

        $path = $book_folder . DIRECTORY_SEPARATOR . $chapter_slug . '.html';

        if (!$allow_missing && !is_file($path)) {
            return null;
        }

        return $path;
    }

    private function cleanChapterHtml(string $html): string
    {
        $html = str_replace("\0", '', $html);
        $html = str_replace(["\r\n", "\r"], "\n", $html);

        return rtrim($html) . PHP_EOL;
    }

    private function loadChapterHtml(string $book_slug, string $chapter_slug, Tree $tree): string
    {
        $base = realpath($this->booksPath());
        $file = realpath($this->booksPath($book_slug) . '/' . $chapter_slug . '.html');

        if ($base === false || $file === false || strpos($file, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) {
            return '<p>' . htmlspecialchars(I18N::translate('This chapter file could not be found.'), ENT_QUOTES, 'UTF-8') . '</p>';
        }

        $html = (string) file_get_contents($file);
        $html = $this->embedWebtreesVariables($html);

        $html = preg_replace_callback('/(src|href)=(["\'])images\/([^"\']+)\2/i', function (array $matches) use ($book_slug, $tree): string {
            $attribute = $matches[1];
            $quote = $matches[2];
            $file = str_replace('\\', '/', rawurldecode($matches[3]));

            if ($file === '' || str_contains($file, '..') || preg_match('/^[a-zA-Z0-9._\-\/ %()]+$/', $file) !== 1) {
                return $matches[0];
            }

            $path = $this->booksPath($book_slug . '/images/' . $file);
            if (!is_file($path)) {
                return $matches[0];
            }

            return $attribute . '=' . $quote . ($this->bookDataImageUrl(route($this->bookRouteName(), ['tree' => $tree->name()]), $book_slug . '/images/' . $file) ?? $matches[3]) . $quote;
        }, $html) ?? $html;


        $html = $this->rewriteLegacyImagePaths($html, route($this->bookRouteName(), ['tree' => $tree->name()]));
        $html = $this->renderImageShortcodes($html, $book_slug, $tree);

        return $this->linkIndividualShortcodes($html, $tree);
    }

    /**
     * Process webtrees embedded statistics variables such as #totalFamilies#.
     */
    private function embedWebtreesVariables(string $html): string
    {
        if (!str_contains($html, '#')) {
            return $html;
        }

        try {
            $statistics = Registry::container()->get(Statistics::class);
            if ($statistics instanceof Statistics) {
                return $statistics->embedTags($html);
            }
        } catch (\Throwable $ex) {
            // Leave the original chapter content unchanged if statistics are
            // unavailable in an older webtrees version or during a partial boot.
        }

        return $html;
    }

    /**
     * Convert old KiwiTrees image paths into module asset URLs.
     *
     * The imported book pages used paths such as /pics/example.jpg and
     * /page_images/example.jpg. These folders are now bundled inside the
     * protected data folder under data/family-books/shared-images/.
     */
    private function rewriteLegacyImagePaths(string $html, string $base_url): string
    {
        $html = preg_replace_callback('/\b(src|href)=(["\'])(\/?(pics|page_images)\/([^"\']+))\2/i', function (array $matches) use ($base_url): string {
            $attribute = $matches[1];
            $quote = $matches[2];
            $folder = $matches[4];
            $file = rawurldecode($matches[5]);
            $url = $this->legacyImageUrl($base_url, $folder, $file);

            if ($url === null) {
                return $matches[0];
            }

            return $attribute . '=' . $quote . $url . $quote;
        }, $html) ?? $html;

        $media_map = [
            // Add legacy mediafirewall.php mappings here if you import old KiwiTrees content.
            // Example: 'M123' => ['pics', 'example.jpg'],
        ];

        $html = preg_replace_callback('/\b(src|href)=(["\'])mediafirewall\.php\?mid=(M[0-9]+)\2/i', function (array $matches) use ($media_map, $base_url): string {
            $attribute = $matches[1];
            $quote = $matches[2];
            $xref = strtoupper($matches[3]);

            if (!isset($media_map[$xref])) {
                return $matches[0];
            }

            [$folder, $file] = $media_map[$xref];
            $url = $this->legacyImageUrl($base_url, $folder, $file);

            if ($url === null) {
                return $matches[0];
            }

            return $attribute . '=' . $quote . $url . $quote;
        }, $html) ?? $html;

        return $html;
    }

    private function legacyImageUrl(string $base_url, string $folder, string $file): ?string
    {
        $folder = trim($folder, '/');
        $file = str_replace('\\', '/', $file);

        if (!in_array($folder, ['pics', 'page_images'], true) || str_contains($file, '..') || str_contains($file, '/')) {
            return null;
        }

        $path = $this->booksPath('shared-images/' . $folder . '/' . $file);

        if (!is_file($path)) {
            return null;
        }

        return $this->bookDataImageUrl($base_url, 'shared-images/' . $folder . '/' . $file);
    }

    /**
     * Render person/family/source shortcodes as fixed rich-editor chips.  The editor shows
     * a readable badge, and the save step converts it back to [[I123|Name]],
     * [[F123|Family]] or [[S123|Source]] so the chapter files remain clean and portable.
     */
    private function renderRecordShortcodesForEditor(string $html, Tree $tree): string
    {
        return preg_replace_callback('/\[\[([A-Za-z0-9_.:-]+)(?:\|([^\]]+))?\]\]/i', function (array $matches) use ($tree): string {
            $xref = strtoupper($matches[1]);
            [$label, $index_label] = $this->recordShortcodeTextParts((string) ($matches[2] ?? $xref));

            if (!$this->isRecordXref($xref)) {
                return $matches[0];
            }

            $kind = $this->recordKind($tree, $xref);
            if ($kind === null) {
                return $matches[0];
            }

            return $this->editableRecordLinkHtml($xref, $label, $index_label, $kind);
        }, $html) ?? $html;
    }

    private function editableRecordLinkHtml(string $xref, string $label, string $index_label = '', string $kind = ''): string
    {
        $xref = strtoupper(trim($xref));
        $label = $this->shortcodeValue($label);
        $index_label = $this->shortcodeValue($index_label);
        if ($label === '') {
            $label = $xref;
        }

        $kind = $this->editorLinkKind($kind !== '' ? $kind : $this->recordKindFromPrefix($xref));
        $icon = '👤';
        $style = 'display:inline-block;margin:0 0.15rem;padding:0.1rem 0.45rem;border-radius:999px;border:1px solid #9fb7d7;background:#eef5ff;color:#234;text-decoration:none;font-size:0.95em;white-space:nowrap;';
        if ($kind === 'family') {
            $icon = '👪';
            $style = 'display:inline-block;margin:0 0.15rem;padding:0.1rem 0.45rem;border-radius:999px;border:1px solid #c6ad76;background:#fff7df;color:#3d300e;text-decoration:none;font-size:0.95em;white-space:nowrap;';
        } elseif ($kind !== 'person') {
            $icon = '📄';
            $style = 'display:inline-block;margin:0 0.15rem;padding:0.1rem 0.45rem;border-radius:999px;border:1px solid #adb5bd;background:#f8f9fa;color:#343a40;text-decoration:none;font-size:0.95em;white-space:nowrap;';
        }
        $class = 'family-books-editor-link-chip family-books-editor-link-' . $kind;

        $index_attribute = $index_label !== '' ? ' data-family-books-link-index-label="' . htmlspecialchars($index_label, ENT_QUOTES, 'UTF-8') . '"' : '';

        return '<span class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '" contenteditable="false" data-family-books-link-kind="' . htmlspecialchars($kind, ENT_QUOTES, 'UTF-8') . '" data-family-books-link-xref="' . htmlspecialchars($xref, ENT_QUOTES, 'UTF-8') . '" data-family-books-link-label="' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '"' . $index_attribute . ' title="Family Books link: ' . htmlspecialchars($xref, ENT_QUOTES, 'UTF-8') . '" style="' . htmlspecialchars($style, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($icon . ' ' . $label, ENT_QUOTES, 'UTF-8') . '</span>';
    }

    /**
     * Render image shortcodes as editable rich-editor figures. These figures show
     * the real image inside the editor but keep enough data attributes to be
     * converted back to shortcodes before saving.
     */
    private function renderImageShortcodesForEditor(string $html, string $book_slug, Tree $tree): string
    {
        $pattern = '/(?:<p>\s*)?\[\[(book-image|media|media-url)\|([^\]]+)\]\](?:\s*<\/p>)?/i';

        return preg_replace_callback($pattern, function (array $matches) use ($book_slug, $tree): string {
            $kind = strtolower($matches[1]);
            $parts = array_map(static function (string $value): string {
                return trim(html_entity_decode($value, ENT_QUOTES, 'UTF-8'));
            }, explode('|', $matches[2], 3));

            $target = $parts[0] ?? '';
            $caption = $parts[1] ?? '';
            $layout = $parts[2] ?? 'thumb-right';
            $src = null;

            if ($kind === 'book-image') {
                $src = $this->bookImageShortcodeUrl($tree, $book_slug, $target);
            } elseif ($kind === 'media') {
                $xref = strtoupper($target);
                if ($this->isRecordXref($xref)) {
                    $target = $xref;
                    $src = $this->mediaDownloadUrl($tree, $xref, $this->mediaFactId($xref));
                }
            } elseif ($kind === 'media-url') {
                if (preg_match('/^https?:\/\//i', $target) === 1 && stripos($target, 'media-download') !== false) {
                    $src = $target;
                }
            }

            if ($src === null || $src === '') {
                return htmlspecialchars($caption !== '' ? $caption : $target, ENT_QUOTES, 'UTF-8');
            }

            return $this->editableImageFigureHtml($src, $caption, $layout, $kind, $target);
        }, $html) ?? $html;
    }

    private function editableImageFigureHtml(string $src, string $caption, string $layout, string $kind, string $target): string
    {
        $classes = [
            'thumb-left'  => 'family-books-photo family-books-photo-thumb family-books-photo-left family-books-editor-image',
            'thumb-right' => 'family-books-photo family-books-photo-thumb family-books-photo-right family-books-editor-image',
            'thumb'       => 'family-books-photo family-books-photo-thumb family-books-editor-image',
            'medium'      => 'family-books-photo family-books-photo-medium family-books-editor-image',
            'full'        => 'family-books-photo family-books-photo-full family-books-editor-image',
        ];

        $layout = in_array($layout, ['thumb-left', 'thumb-right', 'thumb', 'medium', 'full'], true) ? $layout : 'thumb-right';
        $class = $classes[$layout] ?? $classes['thumb-right'];
        $figure_style = 'margin: 1rem auto; text-align: center; border: 1px dashed #c8c8c8; padding: 0.4rem; background: #fafafa;';
        $image_style = 'max-width: 100%; height: auto; border: 1px solid #ddd; border-radius: 0.25rem; padding: 0.25rem; background: #fff;';

        if ($layout === 'thumb-left') {
            $figure_style .= ' float: left; max-width: 190px; margin: 0.25rem 1rem 1rem 0;';
            $image_style .= ' max-width: 170px; max-height: 220px; object-fit: cover;';
        } elseif ($layout === 'thumb-right') {
            $figure_style .= ' float: right; max-width: 190px; margin: 0.25rem 0 1rem 1rem;';
            $image_style .= ' max-width: 170px; max-height: 220px; object-fit: cover;';
        } elseif ($layout === 'thumb') {
            $image_style .= ' max-width: 170px; max-height: 220px; object-fit: cover;';
        } elseif ($layout === 'medium') {
            $image_style .= ' max-width: 420px;';
        } elseif ($layout === 'full') {
            $image_style .= ' width: 100%;';
        }

        $caption_style = 'margin-top: 0.5rem; font-size: 0.95rem; color: #555; font-style: italic;';
        $caption_html = $caption !== '' ? '<figcaption style="' . htmlspecialchars($caption_style, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($caption, ENT_QUOTES, 'UTF-8') . '</figcaption>' : '<figcaption style="' . htmlspecialchars($caption_style, ENT_QUOTES, 'UTF-8') . '"></figcaption>';

        return '<figure class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '" style="' . htmlspecialchars($figure_style, ENT_QUOTES, 'UTF-8') . '" data-family-books-image-kind="' . htmlspecialchars($kind, ENT_QUOTES, 'UTF-8') . '" data-family-books-image-target="' . htmlspecialchars($target, ENT_QUOTES, 'UTF-8') . '" data-family-books-image-layout="' . htmlspecialchars($layout, ENT_QUOTES, 'UTF-8') . '"><img src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" alt="' . htmlspecialchars($caption, ENT_QUOTES, 'UTF-8') . '" style="' . htmlspecialchars($image_style, ENT_QUOTES, 'UTF-8') . '">' . $caption_html . '</figure>';
    }

    /**
     * Split the display and index labels in record shortcodes.
     *
     * Supported examples:
     *   [[I1|Alexandra Veľkého]]
     *   [[I1|Alexandra Veľkého|Alexander Veľký]]
     *
     * The first label is shown in the chapter text. The optional second label is
     * used for generated indexes such as "People mentioned in this book".
     *
     * @return array{0:string,1:string}
     */
    private function recordShortcodeTextParts(string $value): array
    {
        $value = trim(html_entity_decode(strip_tags($value), ENT_QUOTES, 'UTF-8'));
        $parts = explode('|', $value, 3);

        return [
            $this->shortcodeValue((string) ($parts[0] ?? '')),
            $this->shortcodeValue((string) ($parts[1] ?? '')),
        ];
    }

    private function recordShortcodeBody(string $label, string $index_label = ''): string
    {
        $label = $this->shortcodeValue($label);
        $index_label = $this->shortcodeValue($index_label);

        if ($index_label !== '' && $index_label !== $label) {
            return $label . '|' . $index_label;
        }

        return $label;
    }

    private function shortcodeValue(string $value): string
    {
        $value = trim(html_entity_decode(strip_tags($value), ENT_QUOTES, 'UTF-8'));
        $value = str_replace([']', '|'], ['', ' - '], $value);

        return $value;
    }

    private function normaliseEditorImageFigures(string $html): string
    {
        return preg_replace_callback('/<figure\b(?=[^>]*data-family-books-image-kind=)[^>]*>.*?<\/figure>/is', function (array $matches): string {
            $figure = $matches[0];
            $kind = $this->attributeValue($figure, 'data-family-books-image-kind');
            $target = $this->attributeValue($figure, 'data-family-books-image-target');
            $layout = $this->attributeValue($figure, 'data-family-books-image-layout');
            $caption = '';

            if (preg_match('/<figcaption\b[^>]*>(.*?)<\/figcaption>/is', $figure, $caption_match) === 1) {
                $caption = $this->shortcodeValue($caption_match[1]);
            } else {
                $caption = $this->shortcodeValue($this->attributeValue($figure, 'alt'));
            }

            $kind = in_array($kind, ['book-image', 'media', 'media-url'], true) ? $kind : '';
            $layout = in_array($layout, ['thumb-left', 'thumb-right', 'thumb', 'medium', 'full'], true) ? $layout : 'thumb-right';
            $target = $this->shortcodeValue($target);

            if ($kind === '' || $target === '') {
                return $figure;
            }

            return '[[' . $kind . '|' . $target . '|' . $caption . '|' . $layout . ']]';
        }, $html) ?? $html;
    }

    private function normaliseEditorRecordLinks(string $html): string
    {
        return preg_replace_callback('/<span\b(?=[^>]*data-family-books-link-xref=)[^>]*>.*?<\/span>/is', function (array $matches): string {
            $span = $matches[0];
            $xref = strtoupper($this->shortcodeValue($this->attributeValue($span, 'data-family-books-link-xref')));
            $label = $this->shortcodeValue($this->attributeValue($span, 'data-family-books-link-label'));
            $index_label = $this->shortcodeValue($this->attributeValue($span, 'data-family-books-link-index-label'));

            if ($label === '') {
                $label = $this->shortcodeValue($span);
                $label = preg_replace('/^[\x{1F464}\x{1F46A}\x{1F4C4}\s]+/u', '', $label) ?? $label;
            }

            if (!$this->isRecordXref($xref)) {
                return $span;
            }

            if ($label === '') {
                $label = $xref;
            }

            return '[[' . $xref . '|' . $this->recordShortcodeBody($label, $index_label) . ']]';
        }, $html) ?? $html;
    }

    private function attributeValue(string $html, string $attribute): string
    {
        if (preg_match('/\b' . preg_quote($attribute, '/') . '\s*=\s*(["\'])(.*?)\1/is', $html, $match) === 1) {
            return html_entity_decode($match[2], ENT_QUOTES, 'UTF-8');
        }

        return '';
    }

    /**
     * Convert image shortcodes inserted by the chapter editor into clean figures.
     *
     * Supported formats:
     *
     *   [[book-image|images/photo.jpg|Caption|thumb-right]]
     *   [[media|M967|Caption|thumb-right]]
     *   [[media-url|https://tree...media-download...|Caption|thumb-right]]
     *
     * Keeping images as shortcodes in the editor is much cleaner than dropping
     * long <figure><img ...> HTML into the chapter text. The public page still
     * renders proper HTML figures.
     */
    private function renderImageShortcodes(string $html, string $book_slug, Tree $tree): string
    {
        $pattern = '/(?:<p>\s*)?\[\[(book-image|media|media-url)\|([^\]]+)\]\](?:\s*<\/p>)?/i';

        return preg_replace_callback($pattern, function (array $matches) use ($book_slug, $tree): string {
            $kind = strtolower($matches[1]);
            $parts = array_map(static function (string $value): string {
                return trim(html_entity_decode($value, ENT_QUOTES, 'UTF-8'));
            }, explode('|', $matches[2], 3));

            $target = $parts[0] ?? '';
            $caption = $parts[1] ?? '';
            $layout = $parts[2] ?? 'thumb-right';
            $src = null;

            if ($kind === 'book-image') {
                $src = $this->bookImageShortcodeUrl($tree, $book_slug, $target);
            } elseif ($kind === 'media') {
                $xref = strtoupper($target);
                if ($this->isRecordXref($xref)) {
                    $src = $this->mediaDownloadUrl($tree, $xref, $this->mediaFactId($xref));
                }
            } elseif ($kind === 'media-url') {
                if (preg_match('/^https?:\/\//i', $target) === 1 && stripos($target, 'media-download') !== false) {
                    $src = $target;
                }
            }

            if ($src === null || $src === '') {
                return htmlspecialchars($caption !== '' ? $caption : $target, ENT_QUOTES, 'UTF-8');
            }

            return $this->imageFigureHtml($src, $caption, $layout);
        }, $html) ?? $html;
    }

    private function bookImageShortcodeUrl(Tree $tree, string $book_slug, string $path): ?string
    {
        $path = trim(str_replace('\\', '/', rawurldecode($path)));
        $path = ltrim($path, '/');

        if (str_starts_with($path, 'images/')) {
            $path = substr($path, 7);
        }

        if ($path === '' || str_contains($path, '..') || preg_match('/^[a-zA-Z0-9._\-\/ %()]+$/', $path) !== 1) {
            return null;
        }

        $full_path = $this->booksPath($book_slug . '/images/' . $path);
        if (!is_file($full_path)) {
            return null;
        }

        return $this->bookDataImageUrl(route($this->bookRouteName(), ['tree' => $tree->name()]), $book_slug . '/images/' . $path);
    }

    private function imageFigureHtml(string $src, string $caption, string $layout): string
    {
        $classes = [
            'thumb-left'  => 'family-books-photo family-books-photo-thumb family-books-photo-left',
            'thumb-right' => 'family-books-photo family-books-photo-thumb family-books-photo-right',
            'thumb'       => 'family-books-photo family-books-photo-thumb',
            'medium'      => 'family-books-photo family-books-photo-medium',
            'full'        => 'family-books-photo family-books-photo-full',
        ];

        $class = $classes[$layout] ?? $classes['thumb-right'];
        $caption_html = $caption !== '' ? '<figcaption>' . htmlspecialchars($caption, ENT_QUOTES, 'UTF-8') . '</figcaption>' : '';

        return '<figure class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '"><img src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" alt="' . htmlspecialchars($caption, ENT_QUOTES, 'UTF-8') . '">' . $caption_html . '</figure>';
    }

    private function isRecordXref(string $xref): bool
    {
        $xref = trim($xref);

        return $xref !== '' && preg_match('/^[A-Za-z0-9_.:-]+$/', $xref) === 1;
    }

    private function recordKindFromPrefix(string $xref): ?string
    {
        return match (strtoupper(substr(trim($xref), 0, 1))) {
            'I' => 'individual',
            'F' => 'family',
            'S' => 'source',
            'M' => 'media',
            'R' => 'repository',
            'N' => 'note',
            default => null,
        };
    }

    private function editorLinkKind(?string $kind): string
    {
        return match ($kind) {
            'family' => 'family',
            'source', 'media', 'repository', 'note' => 'source',
            default => 'person',
        };
    }

    private function recordKind(Tree $tree, string $xref): ?string
    {
        $xref = strtoupper(trim($xref));
        if (!$this->isRecordXref($xref)) {
            return null;
        }

        $preferred = $this->recordKindFromPrefix($xref);
        $kinds = array_values(array_unique(array_filter([
            $preferred,
            'individual',
            'family',
            'source',
            'media',
            'repository',
            'note',
        ])));

        foreach ($kinds as $kind) {
            if ($this->recordExistsAsKind($tree, $xref, $kind)) {
                return $kind;
            }
        }

        return null;
    }

    private function recordExistsAsKind(Tree $tree, string $xref, string $kind): bool
    {
        try {
            $record = match ($kind) {
                'individual' => Registry::individualFactory()->make($xref, $tree),
                'family' => Registry::familyFactory()->make($xref, $tree),
                'source' => Registry::sourceFactory()->make($xref, $tree),
                'media' => Registry::mediaFactory()->make($xref, $tree),
                'repository' => Registry::repositoryFactory()->make($xref, $tree),
                'note' => Registry::noteFactory()->make($xref, $tree),
                default => null,
            };
        } catch (\Throwable $ex) {
            return false;
        }

        return $record !== null && (!method_exists($record, 'canShow') || $record->canShow());
    }

    /**
     * Convert record-link shortcodes inside chapter HTML into webtrees links.
     *
     * Use this in chapter files:
     *
     *   [[I1|Example person]]
     *   [[F1|Example family]]
     *   [[S123|Birth certificate]]
     *
     * The first value is the webtrees record ID. The text after the pipe is the
     * wording displayed to readers. This keeps book editing simpler and avoids
     * pasting long URLs throughout the chapter files.
     */
    private function linkIndividualShortcodes(string $html, Tree $tree): string
    {
        return preg_replace_callback('/\[\[([A-Za-z0-9_.:-]+)(?:\|([^\]]+))?\]\]/', function (array $matches) use ($tree): string {
            $xref = strtoupper((string) $matches[1]);
            [$display_label] = $this->recordShortcodeTextParts((string) ($matches[2] ?? $xref));
            $label = $display_label !== '' ? $display_label : $xref;

            // Only turn genuine webtrees xrefs into links. If someone enters
            // something such as [[individual|Richard]], display the text without
            // creating a broken link. Modern webtrees sites can use neutral
            // XREFs such as X123, so the record type is resolved from the tree
            // instead of being inferred only from the first letter.
            if (!$this->isRecordXref($xref)) {
                return htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
            }

            $kind = $this->recordKind($tree, $xref);
            if ($kind === null) {
                return htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
            }

            if ($kind === 'individual' && !$this->canShowMentionedIndividual($tree, $xref)) {
                return htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
            }

            $url = $this->recordUrl($tree, $xref, $kind);

            return '<a class="family-books-person-link" href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>';
        }, $html) ?? $html;
    }

    private function recordUrl(Tree $tree, string $xref, ?string $kind = null): string
    {
        $xref = strtoupper(trim($xref));
        $kind = $kind ?? $this->recordKind($tree, $xref) ?? $this->recordKindFromPrefix($xref) ?? 'individual';
        $map = [
            'individual' => ['individual', 'Fisharebest\\Webtrees\\Http\\RequestHandlers\\IndividualPage'],
            'family' => ['family', 'Fisharebest\\Webtrees\\Http\\RequestHandlers\\FamilyPage'],
            'source' => ['source', 'Fisharebest\\Webtrees\\Http\\RequestHandlers\\SourcePage'],
            'media' => ['media', 'Fisharebest\\Webtrees\\Http\\RequestHandlers\\MediaPage'],
            'repository' => ['repository', 'Fisharebest\\Webtrees\\Http\\RequestHandlers\\RepositoryPage'],
            'note' => ['note', 'Fisharebest\\Webtrees\\Http\\RequestHandlers\\NotePage'],
        ];

        [$route_segment, $handler] = $map[$kind] ?? $map['individual'];

        if (class_exists($handler)) {
            try {
                return route($handler, [
                    'tree' => $tree->name(),
                    'xref' => $xref,
                ]);
            } catch (\Throwable $ex) {
                // Fall through to the compatible URL builder below.
            }
        }

        $base_url = route($this->bookRouteName(), ['tree' => $tree->name()]);
        $parts = parse_url($base_url);
        $path = $parts['path'] ?? '';

        if ($path === '') {
            $path = 'index.php';
        }

        $route = '/tree/' . rawurlencode($tree->name()) . '/' . $route_segment . '/' . rawurlencode($xref);

        return $path . '?route=' . rawurlencode($route);
    }

    private function cleanSlug(string $slug): string
    {
        $slug = strtolower(trim($slug));

        return preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug) === 1 ? $slug : '';
    }

    private function bookUrl(string $base_url, string $book_slug, ?string $chapter_slug = null): string
    {
        $params = ['book' => $book_slug];

        if ($chapter_slug !== null && $chapter_slug !== '') {
            $params['chapter'] = $chapter_slug;
        }

        $separator = strpos($base_url, '?') === false ? '?' : '&';

        return $base_url . $separator . http_build_query($params);
    }
};
