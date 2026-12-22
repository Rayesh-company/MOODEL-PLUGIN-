"""Offline: python tests/moodle_plus_upload_recovery.py <prepared Open Notebook export>."""
import asyncio
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import AsyncMock, patch

sys.path.insert(0, str(Path(sys.argv.pop(1)).resolve()))
from open_notebook.utils import moodle_source_media as media
from api.routers import sources
from fastapi import UploadFile, HTTPException


class Recovery(unittest.IsolatedAsyncioTestCase):
    async def test_disk_backed_uploads_and_limit(self):
        with tempfile.TemporaryDirectory() as d, patch.object(sources, 'UPLOADS_FOLDER', d):
            with tempfile.TemporaryFile() as raw:
                raw.write(b'pdf-test')
                raw.truncate(110 * 1024**2)
                raw.seek(-1, 2)
                raw.write(b'X')
                upload = UploadFile(file=raw, filename='lesson.pdf', size=raw.tell())
                with patch.object(upload, 'read', side_effect=AssertionError('unbounded read')):
                    result = Path(await sources.save_uploaded_file(upload))
                self.assertEqual(result.stat().st_size, upload.size)
                with result.open('rb') as saved:
                    self.assertEqual(saved.read(8), b'pdf-test')
                    saved.seek(-1, 2)
                    self.assertEqual(saved.read(), b'X')
                upload.size = 512 * 1024**2 + 1
                with self.assertRaises(HTTPException) as error:
                    await sources.save_uploaded_file(upload)
                self.assertEqual(error.exception.status_code, 413)

    async def test_bad_timestamps_use_only_the_known_clip_bounds(self):
        with tempfile.TemporaryDirectory() as d:
            folder = Path(d)
            video = folder/'lesson.mp4'
            video.write_bytes(b'local sample')
            invalid = {'segments':[dict(startMs=0,endMs=61000,text='درس',language='fa')]}
            recognize = AsyncMock(side_effect=[invalid, 'درس'])
            with patch.object(media,'gemini_settings',AsyncMock(return_value=('url','test','model','id'))), \
                 patch.object(media,'normalize',AsyncMock(return_value=2000)), \
                 patch.object(media,'clip_wav',return_value=b'clip'), \
                 patch.object(media,'digital_silence',return_value=False),patch.object(media,'recognize',recognize):
                result = await media._transcript(video,folder)
                self.assertEqual(result, '[00:00:00.000–00:00:02.000] درس')
                self.assertEqual(recognize.call_args.kwargs, {'plain':True})

    async def test_real_video_large_container_without_paid_calls(self):
        with tempfile.TemporaryDirectory() as d:
            folder = Path(d)
            video = folder / 'lesson.mp4'
            subprocess.run(['ffmpeg','-loglevel','error','-f','lavfi','-i','color=size=128x72',
                            '-f','lavfi','-i','sine=frequency=440','-t','2','-c:v','mpeg4','-c:a','aac',str(video)],check=True)
            with video.open('r+b') as f:
                f.seek(0, 2)
                size = 110 * 1024**2
                f.write(size.to_bytes(4, 'big') + b'free')
                f.seek(size - 9, 1)
                f.write(b'\0')
            self.assertGreater(video.stat().st_size, 100 * 1024**2)
            with patch.object(media,'gemini_settings',AsyncMock(return_value=('url','test','model','id'))), \
                 patch.object(media,'recognize',AsyncMock(return_value={'segments':[dict(startMs=0,endMs=1800,text='درس',language='fa')]})):
                self.assertIn('درس',await media._transcript(video,folder))

    async def test_interrupted_retry_only_pays_for_remaining_clip(self):
        with tempfile.TemporaryDirectory() as d:
            folder = Path(d)
            video = folder/'lesson.mp4'
            video.write_bytes(b'local sample')
            ok = {'segments':[dict(startMs=0,endMs=900,text='درس',language='fa')]}
            recognize = AsyncMock(side_effect=[ok,media.PreparationError('provider-rejected'),ok])
            with patch.object(media,'gemini_settings',AsyncMock(return_value=('url','test','model','id'))), \
                 patch.object(media,'normalize',AsyncMock(return_value=62000)), \
                 patch.object(media,'clip_wav',side_effect=lambda p,o:str(o).encode()), \
                 patch.object(media,'digital_silence',return_value=False),patch.object(media,'recognize',recognize):
                with self.assertRaises(media.PreparationError):
                    await media._transcript(video,folder)
                self.assertEqual((await media._transcript(video,folder)).count('درس'),2)
                self.assertEqual(recognize.await_count,3)


if __name__ == '__main__':
    unittest.main()
