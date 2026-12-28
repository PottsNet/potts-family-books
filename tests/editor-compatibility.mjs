import assert from 'node:assert/strict';
import { readFileSync, writeFileSync, existsSync } from 'node:fs';
import { createServer } from 'node:http';
import { resolve, extname, join } from 'node:path';
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright';

const root = process.env.RUNNER_TEMP;
const publicDir = join(root, 'webtrees-release/webtrees/public');
const public226 = join(root, 'webtrees-226/webtrees/public');
const template = readFileSync('resources/views/manage.phtml', 'utf8');
assert(template.includes('class="form-control family-books-source-editor"'), 'Chapter must not trigger the generic core HTML editor');
assert(template.includes("asset('ckeditor-4.15.1-custom/ckeditor.js')") && template.includes("asset('ckeditor-4.15.1-custom/')"), 'Editor URLs must use the webtrees installation base');
const coreLoader = readFileSync(join(root, 'webtrees-226/webtrees/resources/views/modules/ckeditor/ckeditor-js.phtml'), 'utf8')
    .split('<script>')[1].split('</script>')[0]
    .replace(/<\?= json_encode\(\$ckeditor_path \. 'ckeditor\.js',[\s\S]*?\?>/g, JSON.stringify('/family/site/public/ckeditor-4.15.1-custom/ckeditor.js'))
    .replace(/<\?= json_encode\(\$ckeditor_path,[\s\S]*?\?>/g, JSON.stringify('/family/site/public/ckeditor-4.15.1-custom/'))
    .replace(/<\?= json_encode\(strtolower\(\$language\),[\s\S]*?\?>/g, JSON.stringify('en'));
assert(!coreLoader.includes('<?'), 'Unexpected unresolved core loader PHP expression');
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
    const isTiny = !mode.startsWith('ck');
    const ckPath = mode === 'ck-subdir'
        ? '/family/site/public/ckeditor-4.15.1-custom/'
        : mode === 'ck-missing' ? '/missing-ck/'
        : mode === 'ck-stalled' ? '/stalled-ck/'
        : mode === 'ck-throws' ? '/throwing-ck/'
        : mode === 'ck-slow' ? '/slow-ck/'
        : '/public/ckeditor-4.15.1-custom/';
    const source = isTiny
        ? 'data-family-books-engine="tinymce"'
        : 'data-family-books-engine="ckeditor" data-family-books-ckeditor-language="en" data-family-books-ckeditor-script="' + ckPath + 'ckeditor.js?v=2.2.6" data-family-books-ckeditor-base="' + ckPath + '"';
    const loader = mode === 'tiny'
        ? '<div hidden data-wt-tinymce-loader data-wt-tinymce-language="en" data-wt-tinymce-script="/tinymce.min.js"></div>'
        : mode === 'broken'
            ? '<div hidden data-wt-tinymce-loader data-wt-tinymce-language="en" data-wt-tinymce-script="/missing.js"></div>'
            : mode === 'ck-subdir'
                ? '<textarea class="html-edit" id="other-html-block">Other content</textarea><script>' + coreLoader + '</script>' : '';
    const people = [{xref:'I456',name:'Example Person',lifespan:'1900–1990'}];
    const families = [{xref:'F456',label:'Example Family'}];
    const sources = [{xref:'S456',title:'Example Certificate'}];
    const images = [{chapter_src:'images/new.png',relative:'new.png',url:'/fixture.png'}];
    return '<!doctype html><html><head><meta charset="utf-8"><style>.d-none{display:none!important} textarea{width:90%;height:300px} body{font-family:sans-serif} .tox-tinymce{min-height:620px}</style>' + (mode === 'tiny' ? '<link rel="stylesheet" href="/tiny-vendor.css">' : '') + '</head><body>'
        + '<form id="fixture-book" data-family-books-unsaved><input name="title" value="Existing book"><input type="checkbox" name="published" checked><button type="submit">Save book details</button></form><a id="fixture-show" href="/plain">Show</a>'
        + '<form class="family-books-chapter-editor"><input name="chapter_title" value="Existing chapter"><input name="chapter_status" value="draft"><textarea name="chapter_private_note">Existing note</textarea><button type="submit" name="action" value="update-chapter-note" id="fixture-note-save">Save status and note only</button><button type="submit" name="action" value="restore-chapter" id="fixture-restore">Restore</button><button type="button" class="family-books-insert-person" data-prefix="I">Insert person link</button>'
        + '<div id="family-books-person-picker" class="d-none"><input id="family-books-person-search"><div id="family-books-person-results"></div><input type="checkbox" id="family-books-person-use-index-label" checked></div>'
        + '<button type="button" class="family-books-insert-person" data-prefix="F">Insert family link</button><div id="family-books-family-picker" class="d-none"><input id="family-books-family-search"><div id="family-books-family-results"></div></div>'
        + '<button type="button" class="family-books-insert-source">Insert source link</button><div id="family-books-source-picker" class="d-none"><input id="family-books-source-search"><div id="family-books-source-results"></div></div>'
        + '<select id="family-books-image-select"><option value="images/new.png">New image</option></select><select id="family-books-image-layout"><option value="full">Full</option></select>'
        + '<button id="family-books-insert-selected-image" type="button">Insert image</button><div id="family-books-editor-status"></div>'
        + (isTiny ? '' : '<button type="button" id="family-books-use-plain-editor">Use plain HTML editor</button>')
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
    if (['/tiny','/ck','/plain','/broken','/family/site/ck-subdir','/ck-missing','/ck-stalled','/ck-throws','/ck-slow'].includes(path)) {
        res.writeHead(200, {'content-type':'text/html; charset=utf-8'}).end(fixture(path.split('/').pop()));
    } else if (path === '/stalled-ck/ckeditor.js' || path === '/throwing-ck/ckeditor.js') {
        // Fault injection: simulate an engine that hides the source while
        // starting but never reaches instanceReady, or throws after hiding it.
        res.writeHead(200, {'content-type':'text/javascript'}).end(
            'window.CKEDITOR={instances:{},env:{},replace:function(id){const source=document.getElementById(id);source.style.visibility="hidden";source.style.display="none";const shell=document.createElement("div");shell.id="cke_"+id;source.after(shell);const instance={status:"loading",on:function(){},destroy:function(){delete CKEDITOR.instances[id];shell.remove();}};CKEDITOR.instances[id]=instance;' +
            (path.includes('throwing') ? 'throw new Error("Injected startup failure");' : 'return instance;') + '}};'
        );
    } else if (path === '/slow-ck/ckeditor.js') {
        setTimeout(() => res.writeHead(404).end(), 2500);
    } else if (path === '/fixture.png') {
        res.writeHead(200, {'content-type':'image/png'}).end(png);
    } else if (path === '/tinymce.min.js' || path === '/tiny-vendor.css') {
        res.writeHead(200, {'content-type':mime[extname(path)]}).end(readFileSync(join(root,path.slice(1))));
    } else if (path.startsWith('/public/') || path.startsWith('/family/site/public/')) {
        const base = path.startsWith('/family/site/') ? public226 : publicDir;
        const prefix = path.startsWith('/family/site/') ? '/family/site/public/' : '/public/';
        const file = resolve(base, path.slice(prefix.length));
        if (file.startsWith(base + '/') && existsSync(file)) {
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

// Probe the actual beforeunload handler with a cancellable browser event.
// Browser wording is native and is not under the module's control.
async function unloadGuard(page) {
    return page.evaluate(() => {
        const event = new Event('beforeunload', {cancelable: true});
        window.dispatchEvent(event);
        return event.defaultPrevented;
    });
}

async function submissionGuard(page, formSelector, submitterSelector, cancel) {
    return page.evaluate(({formSelector, submitterSelector, cancel}) => {
        const form = document.querySelector(formSelector);
        const submitter = document.querySelector(submitterSelector);
        const submit = new SubmitEvent('submit', {bubbles: true, cancelable: true, submitter});
        if (cancel) form.addEventListener('submit', event => event.preventDefault(), {once: true});
        form.dispatchEvent(submit);
        const unload = new Event('beforeunload', {cancelable: true});
        window.dispatchEvent(unload);
        // Synthetic submit does not navigate; clear the fixture's submission.
        submit.preventDefault();
        return unload.defaultPrevented;
    }, {formSelector, submitterSelector, cancel});
}

try {
    // Normal fields, checkboxes, reverted values, temporary controls, distinct
    // form submissions, note-only saves, failed saves and backup restoration.
    const guard = await browser.newPage();
    await guard.goto(url + '/plain');
    assert.equal(await unloadGuard(guard), false, 'Unchanged form must not warn');
    await guard.locator('#fixture-book input[name=title]').fill('Changed book');
    assert.equal(await unloadGuard(guard), true, 'Book detail edit must warn');
    assert.equal(await submissionGuard(guard, '#fixture-book', '#fixture-book button', false), false, 'Saving the changed book must not warn');
    assert.equal(await submissionGuard(guard, '#fixture-book', '#fixture-book button', true), true, 'Cancelled save must stay protected');
    await guard.locator('#fixture-book input[name=title]').fill('Existing book');
    await guard.locator('#fixture-book input[name=published]').uncheck();
    assert.equal(await unloadGuard(guard), true, 'Checkbox edit must warn');
    await guard.locator('#fixture-book input[name=published]').check();
    assert.equal(await unloadGuard(guard), false, 'Reverted fields must not warn');
    await guard.locator('.family-books-insert-person[data-prefix="I"]').click();
    await guard.locator('#family-books-person-search').fill('Example');
    assert.equal(await unloadGuard(guard), false, 'Temporary picker search must not warn');
    await guard.locator('textarea[name=chapter_private_note]').fill('Changed note');
    assert.equal(await unloadGuard(guard), true, 'Changed stage/note must warn');
    assert.equal(await submissionGuard(guard, '.family-books-chapter-editor', '#fixture-note-save', false), false, 'Note-only save without other edits must not warn');
    await guard.locator('#' + id).fill(initial + '<p>New chapter text</p>');
    assert.equal(await submissionGuard(guard, '.family-books-chapter-editor', '#fixture-note-save', false), true, 'Note-only save must not silently discard text edits');
    assert.equal(await submissionGuard(guard, '.family-books-chapter-editor', '#fixture-restore', false), true, 'Restore must not silently discard text edits');
    assert.equal(await submissionGuard(guard, '.family-books-chapter-editor', '.family-books-save-chapter', true), true, 'Cancelled chapter save must still warn');
    await guard.close();

    // Exercise the real browser prompt on the same-tab Show link as well as the
    // cancellation signals above. Dismissing it must keep the edited form.
    const nav = await browser.newPage();
    const editUrl = url + '/plain?editing=1';
    await nav.goto(editUrl);
    await nav.locator('#fixture-book input[name=title]').fill('Do not lose this');
    const dialogPromise = nav.waitForEvent('dialog', {timeout: 10000});
    const clickPromise = nav.locator('#fixture-show').click({noWaitAfter: true});
    const dialog = await dialogPromise;
    assert.equal(dialog.type(), 'beforeunload', 'Show must trigger the native unsaved-changes prompt');
    await dialog.dismiss();
    await clickPromise;
    assert.equal(nav.url(), editUrl, 'Cancelling Show must remain on the edited page');
    assert.equal(await nav.locator('#fixture-book input[name=title]').inputValue(), 'Do not lose this');
    await nav.locator('#fixture-book input[name=title]').fill('Existing book');
    await nav.locator('#fixture-show').click();
    await nav.waitForURL(url + '/plain');
    await nav.close();

    const fullSave = await browser.newPage();
    await fullSave.goto(url + '/plain');
    await fullSave.locator('#' + id).fill(initial + '<p>Saved chapter text</p>');
    assert.equal(await submissionGuard(fullSave, '.family-books-chapter-editor', '.family-books-save-chapter', false), false, 'A full chapter save must not warn');
    await fullSave.close();

    const tiny = await browser.newPage();
    const errors = [];
    tiny.on('pageerror', error => errors.push(error.message));
    await tiny.goto(url + '/tiny');
    await tiny.waitForFunction(id => window.tinymce?.get(id)?.initialized, id, {timeout:30000});
    await tiny.waitForFunction(() => document.querySelector('#family-books-editor-status').textContent.includes('Using webtrees TinyMCE'));
    assert.equal(await tiny.evaluate(() => document.querySelectorAll('.tox-tinymce').length), 1, 'Only one TinyMCE instance');
    assert.equal(await tiny.evaluate(() => !!window.CKEDITOR), false, 'No CKEditor on TinyMCE page');
    assert.equal(await unloadGuard(tiny), false, 'TinyMCE initial HTML normalisation must not warn');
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
    assert.equal(await unloadGuard(tiny), true, 'TinyMCE inserted record must trigger unsaved warning');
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

    for (const [mode, path] of [['webtrees 2.2.8', '/ck'], ['webtrees 2.2.6 in subdirectory', '/family/site/ck-subdir']]) {
        const ck = await browser.newPage();
        const errors = [], scriptRequests = [];
        ck.on('pageerror', error => errors.push(error.message));
        ck.on('request', req => { if (/\/ckeditor\.js(?:\?|$)/.test(req.url())) scriptRequests.push(req.url()); });
        await ck.goto(url + path);
        await ck.waitForFunction(id => window.CKEDITOR?.instances[id]?.status === 'ready', id, {timeout:30000});
        if (path.includes('subdir')) await ck.waitForFunction(() => window.CKEDITOR?.instances['other-html-block']?.status === 'ready');
        assert.equal(scriptRequests.length, 1, mode + ' loaded the CKEditor bundle more than once: ' + scriptRequests.join(', '));
        assert.equal(await ck.locator('#cke_' + id).count(), 1, 'One editor instance');
        assert.equal(await ck.locator('#cke_' + id).isVisible(), true, 'Visible editor');
        assert.equal(await ck.evaluate(() => !!window.tinymce), false, 'No TinyMCE on CKEditor page');
        assert.equal(await unloadGuard(ck), false, 'CKEditor initial HTML normalisation must not warn');
        await ck.evaluate(id => { const instance = window.CKEDITOR.instances[id]; instance.insertHtml('<p>CK editing verified</p>'); }, id);
        assert.equal(await unloadGuard(ck), true, 'CKEditor rich-text edit must warn');
        const ckSaved = await submit(ck);
        const portable = assertPortable(ckSaved, mode);
        assert(portable.includes('CK editing verified'), mode + ' typed content not submitted');
        assert(!errors.length, mode + ' page errors: ' + errors.join('; '));
        await ck.close();
    }

    // An explicit switch from a functioning rich editor preserves new edits.
    const switchPage = await browser.newPage();
    await switchPage.goto(url + '/ck');
    await switchPage.waitForFunction(id => window.CKEDITOR?.instances[id]?.status === 'ready', id);
    await switchPage.evaluate(id => window.CKEDITOR.instances[id].insertHtml('<p>Unsaved rich text</p>'), id);
    await switchPage.locator('#family-books-use-plain-editor').click();
    const switched = switchPage.locator('#' + id);
    assert(await switched.isVisible(), 'Plain editor not visible after switching');
    assert((await switched.inputValue()).includes('Unsaved rich text'), 'Rich edit lost when switching');
    assert.equal(await unloadGuard(switchPage), true, 'Switching from changed CKEditor to plain mode must keep warning');
    await switched.fill((await switched.inputValue()) + '<p>Further plain edit</p>');
    const switchedSaved = assertPortable(await submit(switchPage), 'Manual CKEditor fallback');
    assert(switchedSaved.includes('Unsaved rich text') && switchedSaved.includes('Further plain edit'));
    await switchPage.close();

    for (const mode of ['ck-missing','ck-stalled','ck-throws','ck-slow']) {
        const page = await browser.newPage();
        await page.goto(url + '/' + mode, {waitUntil:'domcontentloaded'});
        const source = page.locator('#' + id);
        let expected = initial;
        if (mode === 'ck-slow') {
            expected += '<p>Typed before startup completed</p>';
            await source.fill(expected);
        }
        await page.waitForFunction(() => document.querySelector('#family-books-editor-status').textContent.includes('plain HTML field below'), null, {timeout:15000});
        assert(await source.isVisible(), mode + ' must restore the hidden plain textarea');
        assert.equal(await source.inputValue(), expected, mode + ' fallback lost chapter content');
        assert.equal(await unloadGuard(page), mode === 'ck-slow', mode + ' fallback dirty state');
        assert.equal(await page.locator('#cke_' + id).count(), 0, mode + ' stale editor shell');
        await source.fill(expected + '<p>Plain source edit</p>');
        const plainSaved = await submit(page);
        assertPortable(plainSaved, mode);
        assert(plainSaved.includes('Plain source edit'), mode + ' fallback edits not saved');
        if (mode === 'ck-slow') assert(plainSaved.includes('Typed before startup completed'));
        await page.close();
    }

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
    console.log('Official TinyMCE bundle, webtrees 2.2.8 and subdirectory 2.2.6 CKEditor, single loader, visible and editable fallback after missing/stalled/throwing startup, manual switch, picker selection, figures, PHP shortcode round-trip, preview and submit passed.');
} finally {
    await browser.close();
    server.close();
}
