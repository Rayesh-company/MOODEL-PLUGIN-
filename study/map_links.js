// Older exports repeated the formula in aria-label. The math filter can turn
// the end of that attribute and the href into a text node inside the anchor.
for (const link of document.querySelectorAll('#region-main [id^="practice-"] a.small:not([href])')) {
    const item = link.closest('[id^="practice-"]').id.slice('practice-'.length);
    const broken = link.textContent.match(/"\s+href="([^"]+study_reference\.php\?[^"]+)">([^<>]+)$/);
    if (!broken) continue;
    const url = new URL(broken[1], location.href);
    const expected = new URL(M.cfg.wwwroot + '/local/aiquizgen/study_reference.php');
    const page = new URL(location.href).searchParams.get('id');
    if (url.origin !== expected.origin || url.pathname !== expected.pathname ||
            url.searchParams.get('item') !== item || url.searchParams.get('id') !== page) continue;
    const replacement = document.createElement('a');
    replacement.className = link.className;
    replacement.href = url.href;
    replacement.textContent = broken[2];
    replacement.setAttribute('aria-label', broken[2] + ' ' + item);
    link.replaceWith(replacement);
}
