#!/usr/bin/env python3
"""Generate the synthetic playback test media set (TASKS T1.3).

Runs inside the development image, which provides FFmpeg and Python. Only the
standard library is used. Usage and results: docs/TEST-MEDIA.md.

    make_test_media.py OUTPUT_DIR

OUTPUT_DIR must be missing or empty, so existing files are never overwritten.
"""

from __future__ import annotations

import hashlib
import json
import struct
import subprocess
import sys
import tempfile
from pathlib import Path

FPS = "24000/1001"
SDR_SECONDS = 30
HDR_SECONDS = 10
CUE_SECONDS = 2
CUE_INTERVAL = 4

# Encoders run single-threaded with bitexact flags so that rebuilding with the
# same image gives the same bytes.
BITEXACT = ["-map_metadata", "-1", "-fflags", "+bitexact", "-flags:v", "+bitexact", "-flags:a", "+bitexact"]

H264 = [
    "-c:v", "libx264", "-preset", "veryfast", "-crf", "23", "-profile:v", "high", "-level:v", "4.1",
    "-pix_fmt", "yuv420p", "-g", "48", "-keyint_min", "48", "-sc_threshold", "0", "-threads", "1",
]
X265_COMMON = "keyint=48:min-keyint=48:scenecut=0:pools=none:frame-threads=1:log-level=error"
HEVC = [
    "-c:v", "libx265", "-preset", "ultrafast", "-crf", "26", "-pix_fmt", "yuv420p",
    "-x265-params", X265_COMMON,
]
HDR10 = [
    "-c:v", "libx265", "-preset", "ultrafast", "-crf", "26", "-profile:v", "main10",
    "-pix_fmt", "yuv420p10le",
    "-color_primaries", "bt2020", "-color_trc", "smpte2084", "-colorspace", "bt2020nc", "-color_range", "tv",
    "-x265-params",
    X265_COMMON + ":hdr10=1:repeat-headers=1:colorprim=bt2020:transfer=smpte2084:colormatrix=bt2020nc:range=limited"
    ":master-display=G(13250,34500)B(7500,3000)R(34000,16000)WP(15635,16450)L(10000000,50)"
    ":max-cll=1000,400",
]
# Maps the SDR test pattern into BT.2020 PQ with white at 203 nits.
HDR_FILTER = (
    "format=gbrp,setparams=range=pc:color_primaries=bt709:color_trc=bt709:colorspace=gbr,"
    "zscale=t=linear:npl=203,format=gbrpf32le,"
    "zscale=p=2020:t=smpte2084:m=2020_ncl:r=limited:npl=203,"
    "format=yuv420p10le"
)

AUDIO = {
    "aac2": ["aac", "-b:a", "160k"],
    "aac6": ["aac", "-b:a", "384k"],
    "ac3": ["ac3", "-b:a", "448k"],
    "eac3": ["eac3", "-b:a", "384k"],
    # FFmpeg's DTS encoder (core DTS only) is marked experimental.
    "dts": ["dca", "-b:a", "768k", "-strict", "-2"],
}

SRT_TEXT = {
    "en": "English cue {n} at {t}",
    "en-sdh": "[beep] English SDH cue {n} at {t}",
    "en-forced": "Forced cue {n} at {t}",
    "fr": "Repère français {n} à {t} — éàçœ",
    "de": "Deutscher Hinweis {n} bei {t} — äöüß",
    "ar": "ترجمة عربية رقم {n} عند {t}",
    "mixed": "Cue {n} at {t} — Ελληνικά, Русский, 日本語",
}

# 5x7 glyphs for the generated image subtitles: no font is needed.
GLYPHS = {
    "0": "01110 10001 10011 10101 11001 10001 01110",
    "1": "00100 01100 00100 00100 00100 00100 01110",
    "2": "01110 10001 00001 00010 00100 01000 11111",
    "3": "11110 00001 00001 01110 00001 00001 11110",
    "4": "00010 00110 01010 10010 11111 00010 00010",
    "5": "11111 10000 11110 00001 00001 10001 01110",
    "6": "00110 01000 10000 11110 10001 10001 01110",
    "7": "11111 00001 00010 00100 01000 01000 01000",
    "8": "01110 10001 10001 01110 10001 10001 01110",
    "9": "01110 10001 10001 01111 00001 00010 01100",
    ":": "00000 00100 00100 00000 00100 00100 00000",
}


def run(args: list[str]) -> str:
    result = subprocess.run(args, capture_output=True, text=True, encoding="utf-8")
    if result.returncode != 0:
        sys.exit(f"command failed ({result.returncode}): {' '.join(args)}\n{result.stderr}")
    return result.stdout


def ffmpeg(*args: str) -> None:
    run(["ffmpeg", "-hide_banner", "-nostdin", "-loglevel", "error", "-n", *args])


def cues(duration: int) -> list[tuple[int, int, int]]:
    """(number, start, end) in seconds: one cue every CUE_INTERVAL, starting at 1 s."""
    starts = range(1, duration - CUE_SECONDS + 1, CUE_INTERVAL)
    return [(n, s, s + CUE_SECONDS) for n, s in enumerate(starts, 1)]


def clock(seconds: int) -> str:
    return f"{seconds // 3600:02}:{seconds // 60 % 60:02}:{seconds % 60:02}"


def write_srt(path: Path, key: str, encoding: str = "utf-8") -> None:
    blocks = [
        f"{n}\n{clock(s)},000 --> {clock(e)},000\n{SRT_TEXT[key].format(n=n, t=clock(s))}\n"
        for n, s, e in cues(SDR_SECONDS)
    ]
    path.write_bytes("\n".join(blocks).replace("\n", "\r\n").encode(encoding))


def write_ass(path: Path, key: str) -> None:
    header = (
        "[Script Info]\nScriptType: v4.00+\nPlayResX: 1920\nPlayResY: 1080\n\n"
        "[V4+ Styles]\n"
        "Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, "
        "Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, "
        "Alignment, MarginL, MarginR, MarginV, Encoding\n"
        "Style: Default,Arial,64,&H0000FFFF,&H000000FF,&H00000000,&H00000000,"
        "-1,0,0,0,100,100,0,0,1,3,0,2,40,40,60,1\n\n"
        "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n"
    )
    events = "".join(
        f"Dialogue: 0,{clock(s)[1:]}.00,{clock(e)[1:]}.00,Default,,0,0,0,,"
        f"{{\\i1}}{SRT_TEXT[key].format(n=n, t=clock(s))}{{\\i0}}\n"
        for n, s, e in cues(SDR_SECONDS)
    )
    path.write_text(header + events, encoding="utf-8", newline="\n")


def text_bitmap(text: str, scale: int = 12, pad: int = 16) -> tuple[int, int, list[bytes]]:
    """Palette-index rows: 1 is white text on an opaque black (2) box."""
    columns: list[list[int]] = []
    for char in text:
        glyph = GLYPHS[char].split()
        columns += [[int(row[x]) for row in glyph] for x in range(5)]
        columns.append([0] * 7)
    columns.pop()
    width = len(columns) * scale + 2 * pad
    blank = bytes([2]) * width
    rows = [blank] * pad
    for y in range(7):
        line = bytearray([2]) * pad
        for column in columns:
            line += bytes([1 if column[y] else 2]) * scale
        line += bytes([2]) * pad
        rows += [bytes(line)] * scale
    rows += [blank] * pad
    return width, len(rows), rows


def pgs_rle(rows: list[bytes]) -> bytes:
    out = bytearray()
    for row in rows:
        x = 0
        while x < len(row):
            colour = row[x]
            length = 1
            while x + length < len(row) and row[x + length] == colour and length < 16383:
                length += 1
            if length < 3 and colour != 0:
                out += bytes([colour]) * length
            elif length < 64:
                out += bytes([0, 0x80 | length, colour])
            else:
                out += bytes([0, 0xC0 | (length >> 8), length & 0xFF, colour])
            x += length
        out += b"\x00\x00"
    return bytes(out)


def write_pgs(path: Path, duration: int, width: int = 1920, height: int = 1080) -> None:
    """Write an HDMV PGS (.sup) stream. FFmpeg can read and copy PGS but cannot encode it."""

    def segment(kind: int, seconds: int, payload: bytes) -> bytes:
        return b"PG" + struct.pack(">IIBH", seconds * 90000, 0, kind, len(payload)) + payload

    data = bytearray()
    composition = 0

    def clear(seconds: int, window: bytes) -> bytes:
        nonlocal composition
        pcs = struct.pack(">HHBHBBBB", width, height, 0x10, composition, 0, 0, 0, 0)
        composition += 1
        return segment(0x16, seconds, pcs) + segment(0x17, seconds, window) + segment(0x80, seconds, b"")

    # An empty set at 0 s: FFmpeg shifts an input to start at its first packet.
    data += clear(0, struct.pack(">BBHHHH", 1, 0, 0, 0, 1, 1))
    for _, start, end in cues(duration):
        w, h, rows = text_bitmap(clock(start))
        x, y = (width - w) // 2, height - h - 80
        window = struct.pack(">BBHHHH", 1, 0, x, y, w, h)
        # Palette entries are index, Y, Cr, Cb, alpha.
        palette = bytes([0, 0, 1, 235, 128, 128, 255, 2, 16, 128, 128, 255])
        pixels = pgs_rle(rows)
        obj = struct.pack(">HBB", 0, 0, 0xC0) + (len(pixels) + 4).to_bytes(3, "big") + struct.pack(">HH", w, h)

        data += segment(0x16, start, struct.pack(">HHBHBBBB", width, height, 0x10, composition, 0x80, 0, 0, 1)
                        + struct.pack(">HBBHH", 0, 0, 0, x, y))
        data += segment(0x17, start, window)
        data += segment(0x14, start, palette)
        data += segment(0x15, start, obj + pixels)
        data += segment(0x80, start, b"")

        composition += 1
        data += clear(end, window)
    path.write_bytes(bytes(data))


def audio_source(index: int, channels: int, duration: int) -> str:
    """A distinct tone per track and channel, louder for 100 ms at each full second."""
    expressions = "|".join(
        f"sin(2*PI*{220 * (index + 1) + 55 * c}*t)*(0.08+0.4*lt(mod(t\\,1)\\,0.1))" for c in range(channels)
    )
    layout = "5.1(side)" if channels == 6 else "stereo"
    return f"aevalsrc=exprs='{expressions}':channel_layout='{layout}':sample_rate=48000:duration={duration}"


def make_video(
    path: Path,
    video: list[str],
    tracks: list[tuple[str, int, str, str]],
    subtitles: list[tuple[Path, str, str, str, str]] | None = None,
    size: str = "1920x1080",
    duration: int = SDR_SECONDS,
    video_filter: str | None = None,
    extra: list[str] | None = None,
) -> None:
    """tracks: (AUDIO key, channels, language, title). subtitles: (file, codec, language, title, disposition)."""
    subtitles = subtitles or []
    args = ["-f", "lavfi", "-i", f"testsrc2=size={size}:rate={FPS}:duration={duration}"]
    for i, (_, channels, _, _) in enumerate(tracks):
        args += ["-f", "lavfi", "-i", audio_source(i, channels, duration)]
    for source, codec, *_ in subtitles:
        # Image subtitles have no end time of their own; take it from the following clear event.
        if source.suffix == ".sup" and codec != "copy":
            args += ["-fix_sub_duration"]
        args += ["-i", str(source)]
    for i in range(1 + len(tracks) + len(subtitles)):
        args += ["-map", str(i)]
    if video_filter:
        args += ["-vf", video_filter]
    args += video
    for i, (key, _, language, title) in enumerate(tracks):
        encoder, *options = AUDIO[key]
        args += [f"-c:a:{i}", encoder]
        args += [f"{o}:{i}" if o == "-b:a" else o for o in options]
        args += [f"-metadata:s:a:{i}", f"language={language}", f"-metadata:s:a:{i}", f"title={title}"]
        args += [f"-disposition:a:{i}", "default" if i == 0 else "0"]
    for i, (_, codec, language, title, disposition) in enumerate(subtitles):
        args += [f"-c:s:{i}", codec]
        args += [f"-metadata:s:s:{i}", f"language={language}", f"-metadata:s:s:{i}", f"title={title}"]
        args += [f"-disposition:s:{i}", disposition]
    if subtitles:
        # Never flush early for a sparse subtitle stream: packet order must not depend on timing.
        args += ["-max_interleave_delta", "0"]
    if path.suffix == ".mp4":
        args += ["-movflags", "+faststart"]
    # -copyts keeps cue times: without it a subtitle input would start at 0 instead of its first cue.
    ffmpeg("-copyts", *args, *(extra or []), *BITEXACT, "-t", str(duration), str(path))


def generate(out: Path, work: Path) -> None:
    srt = {}
    for key in ("en", "fr", "en-forced"):
        srt[key] = work / f"{key}.srt"
        write_srt(srt[key], key)
    ass = work / "de.ass"
    write_ass(ass, "de")
    pgs = work / "image.sup"
    write_pgs(pgs, SDR_SECONDS)

    aac = [("aac2", 2, "eng", "AAC stereo")]

    def sample(name: str, *args, **kwargs) -> None:
        print(name, flush=True)
        make_video(out / name, *args, **kwargs)

    sample("01-h264-aac.mp4", H264, aac)
    sample("02-hevc-aac.mp4", HEVC, aac, extra=["-tag:v", "hvc1"])
    sample("03-h264-ac3.mkv", H264, [("ac3", 6, "eng", "AC-3 5.1")])
    sample("04-h264-dts.mkv", H264, [("dts", 6, "eng", "DTS 5.1")])
    sample("05-hevc-eac3.mkv", HEVC, [("eac3", 6, "eng", "E-AC-3 5.1")])
    sample("06-h264-multiaudio.mkv", H264, [
        ("aac2", 2, "eng", "AAC stereo"),
        ("ac3", 6, "fre", "AC-3 5.1"),
        ("dts", 6, "ger", "DTS 5.1"),
        ("aac6", 6, "ara", "AAC 5.1"),
    ])
    sample("07-h264-multiaudio.mp4", H264, [
        ("aac2", 2, "eng", "AAC stereo"),
        ("ac3", 6, "fre", "AC-3 5.1"),
    ])
    sample("08-h264-subs-text.mkv", H264, aac, [
        (srt["en"], "subrip", "eng", "English SRT", "default"),
        (ass, "ass", "ger", "German ASS", "0"),
        (srt["en-forced"], "subrip", "eng", "English forced", "forced"),
        (srt["fr"], "webvtt", "fre", "French WebVTT", "0"),
    ])
    sample("09-h264-subs-movtext.mp4", H264, aac, [
        (srt["en"], "mov_text", "eng", "English", "default"),
        (srt["fr"], "mov_text", "fre", "French", "0"),
    ])
    sample("10-h264-subs-image.mkv", H264, aac, [
        (pgs, "copy", "eng", "PGS", "0"),
        (pgs, "dvdsub", "fre", "VobSub (DVD)", "0"),
        (pgs, "dvbsub", "ger", "DVB", "0"),
    ])
    sample("11-hevc-main10-hdr10-4k.mp4", HDR10, [("eac3", 6, "eng", "E-AC-3 5.1")],
           size="3840x2160", duration=HDR_SECONDS, video_filter=HDR_FILTER, extra=["-tag:v", "hvc1"])

    # External subtitles, named after their video (docs/STREAMING.md §7).
    print("external subtitles", flush=True)
    subs = out / "Subs"
    subs.mkdir()
    write_srt(out / "01-h264-aac.en.srt", "en")
    write_srt(out / "01-h264-aac.en.sdh.srt", "en-sdh")
    write_srt(out / "01-h264-aac.en.forced.srt", "en-forced")
    write_srt(out / "01-h264-aac.ar.srt", "ar")
    write_srt(out / "01-h264-aac.fr.srt", "fr", "cp1252")
    write_srt(out / "01-h264-aac.srt", "mixed", "utf-8-sig")
    write_ass(subs / "01-h264-aac.de.ass", "de")
    write_srt(out / "03-h264-ac3.en.srt", "en")
    write_pgs(out / "04-h264-dts.en.sup", SDR_SECONDS)


EXPECTED = {
    "01-h264-aac.mp4": ["h264", "aac"],
    "02-hevc-aac.mp4": ["hevc", "aac"],
    "03-h264-ac3.mkv": ["h264", "ac3"],
    "04-h264-dts.mkv": ["h264", "dts"],
    "05-hevc-eac3.mkv": ["hevc", "eac3"],
    "06-h264-multiaudio.mkv": ["h264", "aac", "ac3", "dts", "aac"],
    "07-h264-multiaudio.mp4": ["h264", "aac", "ac3"],
    "08-h264-subs-text.mkv": ["h264", "aac", "subrip", "ass", "subrip", "webvtt"],
    "09-h264-subs-movtext.mp4": ["h264", "aac", "mov_text", "mov_text"],
    "10-h264-subs-image.mkv": ["h264", "aac", "hdmv_pgs_subtitle", "dvd_subtitle", "dvb_subtitle"],
    "11-hevc-main10-hdr10-4k.mp4": ["hevc", "eac3"],
}


def describe(stream: dict) -> str:
    kind = stream["codec_type"]
    parts = [stream.get("codec_name", "?")]
    if kind == "video":
        parts += [
            stream.get("profile", ""),
            f"L{stream.get('level', 0) / (30 if stream['codec_name'] == 'hevc' else 10):g}",
            f"{stream['width']}x{stream['height']}",
            stream.get("pix_fmt", ""),
            f"{stream.get('r_frame_rate', '')} fps",
        ]
        if stream.get("color_transfer") == "smpte2084":
            parts.append("/".join(stream.get(k, "?") for k in ("color_primaries", "color_transfer", "color_space")))
    elif kind == "audio":
        parts += [stream.get("profile", ""), f"{stream.get('channels')} ch", stream.get("channel_layout", "")]
    tags = stream.get("tags", {})
    parts.append(tags.get("language", ""))
    parts += [name for name in ("default", "forced") if kind != "video" and stream["disposition"].get(name)]
    if kind == "video":
        # Only the HDR10 metadata is of interest; x265 also adds an informational SEI.
        parts += [
            side["side_data_type"] for side in stream.get("side_data_list", [])
            if side.get("side_data_type") in ("Mastering display metadata", "Content light level metadata")
        ]
    return f"{kind}: " + ", ".join(p for p in parts if p)


def probe(path: Path) -> dict:
    return json.loads(run(["ffprobe", "-v", "error", "-show_format", "-show_streams", "-of", "json", str(path)]))


def first_frame_side_data(path: Path) -> list[dict]:
    """HDR10 mastering and light level data are carried in the video frames."""
    frames = json.loads(run([
        "ffprobe", "-v", "error", "-select_streams", "v:0", "-read_intervals", "%+#1",
        "-show_frames", "-of", "json", str(path),
    ]))["frames"]
    return frames[0].get("side_data_list", [])


def check_subtitle_timing(path: Path, name: str) -> None:
    """Every subtitle stream must have a cue at 1 s and no runaway durations."""
    data = json.loads(run([
        "ffprobe", "-v", "error", "-select_streams", "s", "-show_packets",
        "-show_entries", "packet=stream_index,pts_time,duration_time", "-of", "json", str(path),
    ]))
    streams: dict[int, list[dict]] = {}
    for packet in data["packets"]:
        streams.setdefault(packet["stream_index"], []).append(packet)
    for index, packets in streams.items():
        if not any(abs(float(p["pts_time"]) - 1) < 0.01 for p in packets):
            sys.exit(f"{name} stream {index}: no cue at 1 s")
        if any(float(p.get("duration_time", 0)) > SDR_SECONDS for p in packets):
            sys.exit(f"{name} stream {index}: subtitle duration longer than the sample")


def report(out: Path) -> None:
    """Write ffprobe.json and report.md into the output directory and check the codecs."""
    results = {}
    lines = [run(["ffmpeg", "-version"]).splitlines()[0], ""]
    lines += ["| File | Size (bytes) | Duration (s) | Streams (FFprobe) |", "|---|---|---|---|"]
    files = sorted(p for p in out.rglob("*") if p.is_file())
    for path in files:
        name = path.relative_to(out).as_posix()
        data = probe(path)
        data["format"]["filename"] = name
        for stream in data["streams"]:
            if stream.get("color_transfer") == "smpte2084":
                stream["side_data_list"] = first_frame_side_data(path)
        if any(s["codec_type"] == "subtitle" for s in data["streams"]):
            check_subtitle_timing(path, name)
        results[name] = data
        streams = "<br>".join(describe(s).replace("|", "\\|") for s in data["streams"])
        duration = data["format"].get("duration")
        if duration and float(duration) > SDR_SECONDS + 1:
            sys.exit(f"{name}: implausible duration {duration}")
        duration = f"{float(duration):.2f}" if duration else "—"
        lines.append(f"| `{name}` | {path.stat().st_size} | {duration} | {streams} |")
    for name, codecs in EXPECTED.items():
        found = [s.get("codec_name") for s in results[name]["streams"]]
        if found != codecs:
            sys.exit(f"{name}: expected {codecs}, got {found}")
    sums = [f"{hashlib.sha256(p.read_bytes()).hexdigest()}  {p.relative_to(out).as_posix()}" for p in files]
    (out / "SHA256SUMS").write_text("\n".join(sums) + "\n", encoding="utf-8", newline="\n")
    (out / "ffprobe.json").write_text(json.dumps(results, indent=2) + "\n", encoding="utf-8", newline="\n")
    (out / "report.md").write_text("\n".join(lines) + "\n", encoding="utf-8", newline="\n")


def main() -> None:
    if len(sys.argv) != 2:
        sys.exit("usage: make_test_media.py OUTPUT_DIR")
    out = Path(sys.argv[1])
    out.mkdir(parents=True, exist_ok=True)
    if any(out.iterdir()):
        sys.exit(f"{out} is not empty; use a new directory or volume")
    with tempfile.TemporaryDirectory() as work:
        generate(out, Path(work))
    report(out)
    print(f"done: {out}")


if __name__ == "__main__":
    main()
