"""Tests of the demo content script. No network and no FFmpeg: python3 -m unittest."""

import io
import json
import tempfile
import unittest
import urllib.error
import urllib.request
from pathlib import Path
from unittest import mock

import fetch_films

CC = {
    'tmdb_id': 133701,
    'title': 'Tears of Steel',
    'year': 2012,
    'url': 'https://download.blender.org/demo/movies/ToS/tears_of_steel_720p.mov',
    'license': 'CC BY 3.0',
    'license_url': 'https://mango.blender.org/sharing/',
    'authors_died': None,
}

PD = {
    'tmdb_id': 775,
    'title': 'A Trip to the Moon',
    'year': 1902,
    'url': 'https://upload.wikimedia.org/wikipedia/commons/a/ab/Moon.webm',
    'license': 'Public domain',
    'license_url': 'https://commons.wikimedia.org/wiki/File:Moon.webm',
    'authors_died': [1938],
    'mute': True,
}


class ValidationTest(unittest.TestCase):
    def rejected(self, base, **changes):
        with self.assertRaises(ValueError, msg=str(changes)):
            fetch_films.validate({**base, **changes})

    def test_valid_entries_pass(self):
        fetch_films.validate(CC)
        fetch_films.validate(PD)
        fetch_films.validate({**CC, 'subtitles_url': 'https://archive.org/download/x/x.en.srt'})

    def test_license_url_is_required(self):
        self.rejected(CC, license_url='')
        self.rejected(CC, license_url=None)
        self.rejected({k: v for k, v in CC.items() if k != 'license_url'})

    def test_only_known_hosts_over_https(self):
        for url in (
            'https://example.com/film.mp4',
            'https://evil.upload.wikimedia.org.example.com/film.mp4',
            'https://upload.wikimedia.org@example.com/film.mp4',
            'http://archive.org/download/x/x.mp4',
            'file:///etc/passwd',
        ):
            self.rejected(CC, url=url)
            self.rejected(CC, subtitles_url=url)

    def test_title_cannot_leave_the_folder(self):
        for title in ('a/b', 'a\\b', '..', 'x..y', '', '.hidden', 'line\nbreak'):
            self.rejected(CC, title=title)

    def test_public_domain_needs_authors_dead_by_1955(self):
        self.rejected(PD, authors_died=None)
        self.rejected(PD, authors_died=[])
        self.rejected(PD, authors_died=[1938, 1956])

    def test_other_licenses_are_refused(self):
        for name in (
            'All rights reserved', 'CC BY-NC 3.0', 'CC BY-ND 4.0', 'CC BY-NC-SA 3.0',
            'CC BY-NC-ND 4.0', 'CC BY', 'CC BY 3.0 NC', 'CC0-NC',
        ):
            self.rejected(CC, license=name)

    def test_free_licenses_pass(self):
        for name in ('CC0', 'CC0 1.0', 'CC BY 2.5', 'CC BY 4.0', 'CC BY-SA 3.0'):
            fetch_films.validate({**CC, 'license': name})

    def test_numbers_are_numbers(self):
        self.rejected(CC, tmdb_id='133701')
        self.rejected(CC, year=None)


class OutputTest(unittest.TestCase):
    def test_folder_name(self):
        self.assertEqual('Tears of Steel (2012)', fetch_films.folder_name(CC))
        self.assertEqual(
            'Caminandes - Llama Drama (2013)',
            fetch_films.folder_name({**CC, 'title': 'Caminandes: Llama Drama', 'year': 2013}),
        )

    def test_ffmpeg_arguments(self):
        args = fetch_films.ffmpeg_args(Path('in.part'), Path('out.part'), silent=False)

        self.assertEqual('ffmpeg', args[0])
        self.assertEqual('out.part', args[-1])
        for flag, value in (
            ('-c:v', 'libx264'), ('-pix_fmt', 'yuv420p'), ('-c:a', 'aac'),
            ('-maxrate', '1500k'), ('-bufsize', '3000k'), ('-movflags', '+faststart'),
            ('-threads', '1'), ('-f', 'mp4'),
        ):
            self.assertIn((flag, value), list(zip(args, args[1:])))
        self.assertIn('720', args[args.index('-vf') + 1])
        self.assertNotIn('anullsrc', ' '.join(args))

    def test_silent_film_gets_a_silent_track(self):
        args = fetch_films.ffmpeg_args(Path('in.part'), Path('out.part'), silent=True)

        self.assertIn('anullsrc=r=48000:cl=stereo', args)
        self.assertIn('1:a:0', args)
        self.assertNotIn('0:a:0', args)
        self.assertIn('-shortest', args)

    def test_nfo_carries_the_tmdb_id(self):
        text = fetch_films.nfo_text({**CC, 'title': 'Tom & <Jerry>'})

        self.assertIn('<movie>', text)
        self.assertIn('<uniqueid type="tmdb" default="true">133701</uniqueid>', text)
        self.assertIn('<title>Tom &amp; &lt;Jerry&gt;</title>', text)
        self.assertIn('<year>2012</year>', text)

    def test_redirects_stay_on_the_allowed_sites(self):
        redirect = fetch_films.SafeRedirect()
        request = urllib.request.Request('https://archive.org/download/x/x.mp4')

        self.assertIsNotNone(redirect.redirect_request(
            request, None, 302, 'Found', {}, 'https://ia800.us.archive.org/1/items/x/x.mp4'))
        with self.assertRaises(ValueError):
            redirect.redirect_request(request, None, 302, 'Found', {}, 'https://example.com/x.mp4')

    def test_waits_as_long_as_the_site_asks(self):
        busy = urllib.error.HTTPError('https://archive.org/x', 429, 'Too Many Requests', {'Retry-After': '600'}, None)

        self.assertEqual(600, fetch_films.wait_before_retry(busy, 1))
        self.assertEqual(60, fetch_films.wait_before_retry(OSError(), 2))


class DownloadTest(unittest.TestCase):
    def rejected(self, headers):
        response = io.BytesIO(b'x' * 20)
        response.headers = headers
        opener = mock.Mock(open=mock.Mock(return_value=response))

        with (tempfile.TemporaryDirectory() as folder, mock.patch.object(fetch_films, 'MAX_BYTES', 10),
              mock.patch('urllib.request.build_opener', return_value=opener),
              self.assertRaisesRegex(ValueError, 'Larger than')):
            fetch_films.download(CC['url'], Path(folder) / 'source.part')

        self.assertEqual(1, opener.open.call_count)

    def test_a_declared_size_over_the_cap_is_refused(self):
        self.rejected({'Content-Length': '20'})

    def test_an_undeclared_size_over_the_cap_is_stopped(self):
        self.rejected({})


class ManifestTest(unittest.TestCase):
    def test_the_shipped_manifest_is_valid(self):
        films = json.loads(Path(__file__).with_name('films.json').read_text(encoding='utf-8'))

        for film in films:
            fetch_films.validate(film)
        self.assertEqual(len(films), len({film['tmdb_id'] for film in films}))
        self.assertEqual(len(films), len({fetch_films.folder_name(film).lower() for film in films}))
        self.assertTrue(all(film['mute'] for film in films if film['authors_died']))


if __name__ == '__main__':
    unittest.main()
