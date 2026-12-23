#!/usr/bin/env python3
"""Downloads the public demo's films and converts them for Direct Play.

    python3 fetch_films.py films.json <destination>

For every entry of the manifest it writes <destination>/<Title> (<year>)/ with
the MP4 (H.264, at most 720p, AAC, about 1.5 Mbit/s), a movie.nfo carrying the
TMDB id and, where the manifest has them, English subtitles. What already exists
is skipped, so an interrupted run can be repeated. Nothing is written outside
<destination>. Needs python3, ffmpeg and ffprobe, all in the application image.
"""

import http.client
import json
import os
import re
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path
from xml.sax.saxutils import escape

HOSTS = ('download.blender.org', 'archive.org', 'upload.wikimedia.org')
LAST_FREE_DEATH_YEAR = 1955
AGENT = 'PersonalMediaServer-demo-fetch/1.0 (https://demo.personal-media.com)'
TRIES = 5
LONGEST_WAIT = 900
# Wikimedia limits how fast one address may take files.
PAUSE = 5
CHUNK = 1 << 20
# Far above any film in the manifest: only stops a wrong or hostile file from filling the disk.
MAX_BYTES = 1 << 30
# Matched in full: non-commercial and no-derivatives licenses must not slip through.
FREE_LICENSE = re.compile(r'CC0(?: 1\.0)?|CC BY(?:-SA)? [1-4]\.[05]')


def check_url(url, field):
    parts = urllib.parse.urlsplit(url) if isinstance(url, str) else None

    if parts is None or parts.scheme != 'https' or parts.netloc not in HOSTS:
        raise ValueError(f'{field} must be an https address on {", ".join(HOSTS)}: {url!r}')


def validate(film):
    """Raises ValueError for an entry that must not be fetched."""
    title = film.get('title')

    if (not isinstance(title, str) or not title.strip() or title.startswith('.') or '..' in title
            or any(c in '/\\' or ord(c) < 32 for c in title)):
        raise ValueError(f'Unusable title: {title!r}')

    for field in ('tmdb_id', 'year'):
        if not isinstance(film.get(field), int) or film[field] <= 0:
            raise ValueError(f'{title}: {field} must be a positive number')

    check_url(film.get('url'), f'{title}: url')

    if film.get('subtitles_url') is not None:
        check_url(film['subtitles_url'], f'{title}: subtitles_url')

    if not isinstance(film.get('license_url'), str) or not film['license_url'].startswith('https://'):
        raise ValueError(f'{title}: license_url is required')

    license_name = str(film.get('license', ''))

    if license_name == 'Public domain':
        died = film.get('authors_died')

        if not died or any(not isinstance(year, int) or year > LAST_FREE_DEATH_YEAR for year in died):
            raise ValueError(f'{title}: every author must have died in {LAST_FREE_DEATH_YEAR} or earlier')
    elif not FREE_LICENSE.fullmatch(license_name):
        raise ValueError(f'{title}: not a free license: {license_name!r}')


def folder_name(film):
    title = film['title'].replace(': ', ' - ').replace(':', '-')
    title = ''.join(c for c in title if c not in '?*"<>|').strip()

    return f'{title} ({film["year"]})'


def nfo_text(film):
    return (
        '<?xml version="1.0" encoding="UTF-8"?>\n'
        '<movie>\n'
        f'  <title>{escape(film["title"])}</title>\n'
        f'  <year>{film["year"]}</year>\n'
        f'  <uniqueid type="tmdb" default="true">{film["tmdb_id"]}</uniqueid>\n'
        '</movie>\n'
    )


def ffmpeg_args(source, target, silent):
    """The conversion as an argument list. `silent` replaces the sound with silence."""
    # The source is a stranger's file: it may only be read as a file, never fetch anything.
    args = [
        'ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
        '-threads', '1', '-protocol_whitelist', 'file', '-i', str(source),
    ]

    if silent:
        args += ['-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=stereo']

    args += [
        '-map', '0:v:0', '-map', '1:a:0' if silent else '0:a:0',
        '-map_metadata', '-1', '-map_chapters', '-1',
        '-vf', r'scale=trunc(oh*dar/2)*2:trunc(min(720\,ih)/2)*2,setsar=1',
        '-filter_threads', '1',
        '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '23', '-pix_fmt', 'yuv420p',
        '-maxrate', '1500k', '-bufsize', '3000k',
        '-c:a', 'aac', '-b:a', '128k', '-ac', '2',
    ]

    if silent:
        args += ['-shortest']

    return args + ['-movflags', '+faststart', '-threads', '1', '-f', 'mp4', str(target)]


class SafeRedirect(urllib.request.HTTPRedirectHandler):
    """archive.org serves files from its own subdomains; anywhere else is refused."""

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        parts = urllib.parse.urlsplit(newurl)
        host = parts.hostname or ''

        if parts.scheme != 'https' or not (host in HOSTS or host.endswith('.archive.org')):
            raise ValueError(f'Redirected to an address that is not allowed: {newurl}')

        return super().redirect_request(req, fp, code, msg, headers, newurl)


def wait_before_retry(error, attempt):
    """Seconds to wait: what the site asks for, else longer after every attempt."""
    headers = getattr(error, 'headers', None)
    asked = str(headers.get('Retry-After', '')) if headers else ''

    return min(int(asked), LONGEST_WAIT) if asked.isdigit() else 30 * attempt


def download(url, target):
    opener = urllib.request.build_opener(SafeRedirect)
    request = urllib.request.Request(url, headers={'User-Agent': AGENT})

    for attempt in range(1, TRIES + 1):
        try:
            with opener.open(request, timeout=120) as response, open(target, 'wb') as out:
                expected = response.headers.get('Content-Length')
                too_large = ValueError(f'Larger than {MAX_BYTES} bytes: {url}')

                if expected is not None and int(expected) > MAX_BYTES:
                    raise too_large

                while chunk := response.read(CHUNK):
                    out.write(chunk)

                    if out.tell() > MAX_BYTES:
                        raise too_large

                if expected is not None and out.tell() != int(expected):
                    raise OSError(f'Incomplete download of {url}')

            time.sleep(PAUSE)

            return
        except (OSError, http.client.HTTPException) as error:
            busy = not isinstance(error, urllib.error.HTTPError) or error.code == 429 or error.code >= 500

            if attempt == TRIES or not busy:
                raise

            time.sleep(wait_before_retry(error, attempt))


def has_audio(source):
    probe = subprocess.run(
        ['ffprobe', '-v', 'error', '-protocol_whitelist', 'file', '-select_streams', 'a',
         '-show_entries', 'stream=index', '-of', 'csv=p=0', str(source)],
        check=True, capture_output=True, text=True,
    )

    return probe.stdout.strip() != ''


def fetch(film, destination):
    name = folder_name(film)
    folder = destination / name
    folder.mkdir(parents=True, exist_ok=True)
    video = folder / f'{name}.mp4'

    if not video.exists():
        source = folder / 'source.part'
        converted = folder / f'{name}.mp4.part'
        download(film['url'], source)
        silent = bool(film.get('mute')) or not has_audio(source)
        subprocess.run(ffmpeg_args(source, converted, silent), check=True)
        os.replace(converted, video)
        source.unlink()

    (folder / 'movie.nfo').write_text(nfo_text(film), encoding='utf-8')

    subtitles = folder / f'{name}.en.srt'

    if film.get('subtitles_url') and not subtitles.exists():
        part = folder / f'{name}.en.srt.part'
        download(film['subtitles_url'], part)
        os.replace(part, subtitles)


def main(argv):
    if len(argv) != 3:
        print('Usage: python3 fetch_films.py <films.json> <destination>', file=sys.stderr)

        return 2

    films = json.loads(Path(argv[1]).read_text(encoding='utf-8'))

    # The whole manifest is checked before anything is downloaded.
    for film in films:
        validate(film)

    destination = Path(argv[2])
    destination.mkdir(parents=True, exist_ok=True)

    # Low priority: the server this runs on has other work.
    if hasattr(os, 'nice'):
        os.nice(15)

    failed = []

    for number, film in enumerate(films, 1):
        print(f'[{number}/{len(films)}] {folder_name(film)}', flush=True)

        try:
            fetch(film, destination)
        except (OSError, ValueError, http.client.HTTPException, subprocess.CalledProcessError) as error:
            failed.append(folder_name(film))
            print(f'  failed: {error}', file=sys.stderr, flush=True)

    if failed:
        print(f'{len(failed)} failed, run again to retry: {"; ".join(failed)}', file=sys.stderr)

        return 1

    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
