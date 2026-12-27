import assert from 'node:assert/strict';
import { readFileSync, writeFileSync, existsSync } from 'node:fs';
import { createServer } from 'node:http';
import { resolve, extname, join } from 'node:path';
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright';

const root = process.env.RUNNER_TEMP;
const publicDir = join(root, 'webtrees-release/webtrees/public');
const script = readFileSync('resources/views/manage.phtml', 'utf8').match(/<script>\s*(\(function \(\) \{[\s\S]*?)<\/script>\s*$/)[1]
    .replace(/<\?= json_encode\(\$media_download_url_template,[\s\S]*?\?>/g, JSON.stringify('/media-download/fixture/__XREF__'));
assert(!script.includes('<?'), 'Unexpected unresolved PHP expression in editor script');
const escapeHtml = value => value.replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;');
const initial = '<p id="selected">Before selected name after.</p>'
    + '<p><span class="family-books-editor-link-chip" contenteditable="false" data-family-books-link-kind="person" data-family-books-link-xref="I123" data-family-books-link-label="Ancestor" data-family-books-link-index-label="Ancestor Full">Ancestor</span></p>'
    + '<figure class="family-books-editor-image" data-family-books-image-kind="book-image" data-family-books-image-target="images/original.png" data-family-books-image-layout="thumb-right"><img src="/fixture.png" alt="Original caption"><figcaption>Original caption</figcaption></figure>'
    + '<p><span class="family-books-editor-link-chip" contenteditable="false" data-family-books-link-kind="family" data-family-books-link-xref="F123" data-family-books-link-label="Original family">Original family</span> <span class="family-books-editor-link-chip" contenteditable="false" data-family-books-link-kind="source" data-family-books-link-xref="S123" data-family-books-link-label="Original source">Original source</span></p>'
    + '<figure data-family-books-image-kind="media" data-family-books-image-target="M123" data-family-books-image-layout="medium"><img src="/fixture.png" alt="Media caption"><figcaption>Media caption</figcaption></figure>'
    + '<p><strong>Existing formatting</strong> and <a href="/original/relative">relative link</a></p><p id="insert-end">End marker</p>';
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aXc0AAAAASUVORK5CYII=', 'base64');

function fixture(mode) {
    const isTiny = mode !== 'ck';
    const source = isTiny
        ? 'data-family-books-engine="tinymce"'
        : 'class="html-edit" data-family-books-engine="ckeditor" data-family-books-ckeditor-script="/public/ckeditor-4.15.1-custom/ckeditor.js" data-family-books-ckeditor-base="/public/ckeditor-4.15.1-custom/"';
    const loader = mode === 'tiny'
        ? '<div hidden data-wt-tinymce-loader data-wt-tinymce-language="en" data-wt-tinymce-script="/tinymce.min.js"></div>'
        : mode === 'broken'
            ? '<div hidden data-wt-tinymce-loader data-wt-tinymce-language="en" data-wt-tinymce-script="/missing.js"></div>' : '';
    const people = [{xref:'I456',name:'Example Person',lifespan:'1900–1990'}];
    const families = [{xref:'F456',label:'Example Family'}];
    const sources = [{xref:'S456',title:'Example Certificate'}];
    const images = [{chapter_src:'images/new.png',relative:'new.png',url:'/fixture.png'}];
    return '<!doctype html><html><head><meta charset="utf-8"><style>.d-none{display:none!important} textarea{width:90%;height:300px} body{font-family:sans-serif} .tox-tinymce{min-height:620px}</style>' + (mode === 'tiny' ? '<link rel="stylesheet" href="/tiny-vendor.css">' : '') + '</head><body>'
        + '<form class="family-books-chapter-editor"><button type="button" class="family-books-insert-person" data-prefix="I">Insert person link</button>'
        + '<div id="family-books-person-picker" class="d-none"><input id="family-books-person-search"><div id="family-books-person-results"></div><input type="checkbox" id="family-books-person-use-index-label" checked></div>'
        + '<button type="button" class="family-books-insert-person" data-prefix="F">Insert family link</button><div id="family-books-family-picker" class="d-none"><input id="family-books-family-search"><div id="family-books-family-results"></div></div>'
        + '<button type="button" class="family-books-insert-source">Insert source link</button><div id="family-books-source-picker" class="d-none"><input id="family-books-source-search"><div id="family-books-source-results"></div></div>'
        + '<select id="family-books-image-select"><option value="images/new.png">New image</option></select><select id="family-books-image-layout"><option value="full">Full</option></select>'
        + '<button id="family-books-insert-selected-image" type="button">Insert image</button><div id="family-books-editor-status"></div>'
        + '<textarea ' + source + ' id="family-books-chapter-content" name="chapter_content">' + escapeHtml(initial) + '</textarea>'
        + '<button type="submit" class="family-books-save-chapter">Save chapter</button></form><div id="family-books-live-preview"></div>'
        + '<script type="application/json" id="family-books-person-index">' + JSON.stringify(people) + '</script>'
        + '<script type="application/json" id="family-books-family-index">' + JSON.stringify(families) + '</script>'
        + '<script type="application/json" id="family-books-source-index">' + JSON.stringify(sources) + '</script>'
        + '<script type="application/json" id="family-books-book-image-index">' + JSON.stringify(images) + '</script>'
        // Put the core marker after the page script, as on a real webtrees page.
        + '<script>' + script + '</script>' + loader + '</body></html>';
}

const mime = {'.js':'text/javascript','.css':'text/css','.png':'image/png','.svg':'image/svg+xml','.gif':'image/gif','.woff':'font/woff','.woff2':'font/woff2','.html':'text/html'};
const server = createServer((req,res) => {
    const path = new URL(req.url, 'http://localhost').pathname;
    if (['/tiny','/ck','/plain','/broken'].includes(path)) {
        res.writeHead(200, {'content-type':'text/html; charset=utf-8'}).end(fixture(path.slice(1)));
    } else if (path === '/fixture.png') {
        res.writeHead(200, {'content-type':'image/png'}).end(png);
    } else if (path === '/tinymce.min.js' || path === '/tiny-vendor.css') {
        res.writeHead(200, {'content-type':mime[extname(path)]}).end(readFileSync(join(root,path.slice(1))));
    } else if (path.startsWith('/public/')) {
        const file = resolve(publicDir, path.slice('/public/'.length));
        if (file.startsWith(publicDir + '/') && existsSync(file)) {
            res.writeHead(200, {'content-type':mime[extname(file)] || 'application/octet-stream'}).end(readFileSync(file));
        } else res.writeHead(404).end();
    } else res.writeHead(404).end();
});
await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const url = 'http://127.0.0.1:' + server.address().port;
const browser = await chromium.launch({headless:true});
const id = 'family-books-chapter-content';
function assertPortable(saved, mode) {
    // Run the real PHP module's shortcode normalizer, not a JavaScript imitation.
    const result = execFileSync('php', ['tests/normalise-editor.php'], {input:saved, encoding:'utf8'});
    assert(result.includes('[[I123|Ancestor|Ancestor Full]]'), mode + ' existing record shortcode lost: ' + result);
    assert(result.includes('[[book-image|images/original.png|Original caption|thumb-right]]'), mode + ' original image metadata lost: ' + result);
    assert(result.includes('[[F123|Original family]]') && result.includes('[[S123|Original source]]'), mode + ' existing family/source metadata lost: ' + result);
    assert(result.includes('[[media|M123|Media caption|medium]]'), mode + ' existing media shortcode lost: ' + result);
    assert(result.includes('<strong>Existing formatting</strong>'), mode + ' formatting lost');
    assert(result.includes('href="/original/relative"'), mode + ' original relative link changed');
    return result;
}
async function submit(page) {
    await page.evaluate(() => {
        const form = document.querySelector('form.family-books-chapter-editor');
        form.addEventListener('submit', event => {
            event.preventDefault();
            window.fixtureSaved = new FormData(form).get('chapter_content');
        }, {once:true});
    });
    await page.locator('.family-books-save-chapter').click();
    await page.waitForFunction(() => typeof window.fixtureSaved === 'string');
    return page.evaluate(() => window.fixtureSaved);
}

try {
    const tiny = await browser.newPage();
    const errors = [];
    tiny.on('pageerror', error => errors.push(error.message));
    await tiny.goto(url + '/tiny');
    await tiny.waitForFunction(id => window.tinymce?.get(id)?.initialized, id, {timeout:30000});
    await tiny.waitForFunction(() => document.querySelector('#family-books-editor-status').textContent.includes('Using webtrees TinyMCE'));
    assert.equal(await tiny.evaluate(() => document.querySelectorAll('.tox-tinymce').length), 1, 'Only one TinyMCE instance');
    assert.equal(await tiny.evaluate(() => !!window.CKEDITOR), false, 'No CKEditor on TinyMCE page');
    // Select actual text in the iframe and move focus to the person picker.
    await tiny.evaluate(id => {
        const editor = window.tinymce.get(id);
        editor.focus();
        const p = editor.getBody().querySelector('#selected');
        const range = editor.getDoc().createRange();
        range.setStart(p.firstChild, 7);
        range.setEnd(p.firstChild, 20);
        editor.selection.setRng(range);
    }, id);
    await tiny.locator('.family-books-insert-person[data-prefix="I"]').click();
    await tiny.locator('#family-books-person-search').fill('Example');
    await tiny.locator('.family-books-person-result').click();
    const inserted = await tiny.evaluate(id => window.tinymce.get(id).getContent(), id);
    assert(inserted.includes('data-family-books-link-xref="I456"'), 'Person insert did not retain XREF');
    assert(inserted.includes('data-family-books-link-label="selected name"'), 'Selected iframe text not retained');
    assert(inserted.includes('data-family-books-link-index-label="Example Person"'), 'Index name not retained');
    assert(inserted.includes('Before ') && inserted.includes(' after.'), 'Insert destroyed neighbouring text');

    // Use a genuine collapsed caret at the end of an editable text node.
    // Then insert another link and image immediately afterwards without
    // repositioning the caret, as users often do with consecutive pickers.
    await tiny.evaluate(id => {
        const editor = window.tinymce.get(id);
        editor.focus();
        const p = editor.getBody().querySelector('#insert-end');
        const range = editor.getDoc().createRange();
        range.setStart(p.firstChild, p.firstChild.length);
        range.collapse(true);
        editor.selection.setRng(range);
    }, id);
    for (const [button, input, result, xref] of [
        ['.family-books-insert-person[data-prefix="F"]', '#family-books-family-search', '.family-books-family-result', 'F456'],
        ['.family-books-insert-source', '#family-books-source-search', '.family-books-source-result', 'S456']
    ]) {
        await tiny.locator(button).click();
        await tiny.locator(input).fill('Example');
        await tiny.locator(result).click();
        const afterInsert = await tiny.evaluate(id => window.tinymce.get(id).getContent(), id);
        assert(afterInsert.includes('data-family-books-link-xref="' + xref + '"'), 'Picker did not insert ' + xref);
        assert(afterInsert.includes('data-family-books-link-xref="F456"'), 'Second picker replaced the family link');
        assert(afterInsert.includes('End marker'), 'Picker removed neighbouring text');
    }

    // Add a figure through the real module picker at the resulting caret.
    tiny.once('dialog', dialog => dialog.accept('New caption'));
    await tiny.locator('#family-books-insert-selected-image').click();
    await tiny.waitForFunction(() => document.querySelector('#family-books-live-preview').innerHTML.includes('New caption'));
    const saved = await submit(tiny);
    const portable = assertPortable(saved, 'TinyMCE');
    assert(portable.includes('[[I456|selected name|Example Person]]'), 'Inserted record not normalised: ' + portable);
    assert(portable.includes('[[F456|Example Family]]'), 'Inserted family not normalised: ' + portable);
    assert(portable.includes('[[S456|Example Certificate]]'), 'Inserted source not normalised: ' + portable);
    assert(portable.includes('[[book-image|images/new.png|New caption|full]]'), 'Inserted image not normalised: ' + portable);
    assert(!errors.length, 'TinyMCE page errors: ' + errors.join('; '));
    await tiny.close();

    const ck = await browser.newPage();
    await ck.goto(url + '/ck');
    await ck.waitForFunction(id => window.CKEDITOR?.instances[id]?.status === 'ready', id, {timeout:30000});
    const ckSaved = await submit(ck);
    assertPortable(ckSaved, 'CKEditor');
    assert.equal(await ck.evaluate(() => !!window.tinymce), false, 'No TinyMCE on CKEditor page');
    await ck.close();

    for (const mode of ['plain','broken']) {
        const page = await browser.newPage();
        await page.goto(url + '/' + mode);
        if (mode === 'broken') await page.waitForFunction(() => document.querySelector('#family-books-editor-status').textContent.includes('could not start'));
        const source = page.locator('#' + id);
        assert(await source.isVisible(), mode + ' must keep plain textarea available');
        assert.equal(await source.inputValue(), initial, mode + ' fallback changed original HTML');
        await source.fill(initial + '<p>Plain source edit</p>');
        const plainSaved = await submit(page);
        assertPortable(plainSaved, mode);
        assert(plainSaved.includes('Plain source edit'), mode + ' plain edits not saved');
        assert.equal(await page.evaluate(() => !!window.CKEDITOR), false, mode + ' incorrectly attempted CKEditor');
        await page.close();
    }
    console.log('Official TinyMCE bundle, official webtrees 2.2.8 CKEditor, picker selection, figures, real PHP shortcode round-trip, preview, submit and plain fallback passed.');
} finally {
    await browser.close();
    server.close();
}
