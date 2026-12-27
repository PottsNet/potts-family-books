<?php
declare(strict_types=1);
require getenv('RUNNER_TEMP') . '/webtrees-release/webtrees/vendor/autoload.php';
$module = require dirname(__DIR__) . '/module.php';
if (!$module instanceof \Fisharebest\Webtrees\Module\ModuleCustomInterface) {
    throw new RuntimeException('Family Books did not load on official webtrees 2.2.8');
}
$normalise = new ReflectionMethod($module, 'normaliseChapterHtmlFromEditor');
echo $normalise->invoke($module, 'fixture-book', stream_get_contents(STDIN));
