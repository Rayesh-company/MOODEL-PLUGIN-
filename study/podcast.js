// Use a credentialed, complete response for the short course podcast.
// Video.js requests byte ranges before playback, which can return an HTML login page.
const endpoint = document.querySelector('script[data-mp-audio]')?.dataset.mpAudio;
const region = document.querySelector('#region-main');
if (endpoint && region) {
    const fa = document.documentElement.lang.startsWith('fa');
    const box = document.createElement('section');
    box.className = 'card card-body my-3';
    const audio = document.createElement('audio');
    audio.controls = true;
    audio.style.width = '100%';
    const status = document.createElement('p');
    status.setAttribute('role', 'status');
    status.textContent = fa ? 'در حال دریافت پادکست…' : 'Loading podcast…';
    const download = document.createElement('a');
    download.href = endpoint + '&download=1';
    download.textContent = fa ? 'دریافت فایل MP3' : 'Download MP3';
    box.append(audio, status, download);
    const old = region.querySelector('.resourcecontent, .resourceaudio, .mediaplugin, .video-js, audio');
    if (old) {
        old.before(box);
        old.hidden = true;
        old.style.display = 'none';
    } else {
        region.prepend(box);
    }
    const fail = () => {
        status.textContent = fa ? 'پخش ممکن نشد. دوباره وارد درس شوید یا فایل را دریافت کنید.' :
            'Playback failed. Sign in again or download the file.';
    };
    audio.addEventListener('error', fail);
    audio.addEventListener('loadedmetadata', () => { status.textContent = ''; });
    fetch(endpoint, {credentials: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout(45000)})
        .then(async response => {
            if (!response.ok || !response.headers.get('content-type')?.startsWith('audio/')) throw new Error();
            const file = await response.blob();
            audio.src = URL.createObjectURL(file.slice(0, file.size, 'audio/mpeg'));
        }).catch(fail);
}
